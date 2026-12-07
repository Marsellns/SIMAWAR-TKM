<?php

namespace Tests\Feature;

use App\Models\DocumentCirculation;
use App\Models\ImportRun;
use App\Models\Read\AnomaliTagihanInbuilding;
use App\Models\Read\AnomaliTagihanPln;
use App\Services\ExecutiveReportService;
use App\Support\OperationalDatasets;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class ExecutiveReportTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    private CarbonImmutable $monday;

    protected function setUp(): void
    {
        parent::setUp();
        config(['notifications.timezone' => 'Asia/Jakarta']);
        $this->monday = CarbonImmutable::parse('2026-12-07 07:00', 'Asia/Jakarta');
    }

    public function test_report_windows_cover_last_week_and_previous_month(): void
    {
        [$start, $end] = ExecutiveReportService::window('weekly', $this->monday);
        $this->assertSame('2026-11-30 00:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 23:59:59', $end->format('Y-m-d H:i:s'));
        $this->assertSame('30 November 2026 – 6 Desember 2026', ExecutiveReportService::windowLabel('weekly', $start, $end));

        [$start, $end] = ExecutiveReportService::window('monthly', CarbonImmutable::parse('2026-12-01 07:00', 'Asia/Jakarta'));
        $this->assertSame('2026-11-01', $start->toDateString());
        $this->assertSame('2026-11-30', $end->toDateString());
        $this->assertSame('November 2026', ExecutiveReportService::windowLabel('monthly', $start, $end));
    }

    public function test_report_collects_kpis_from_every_module(): void
    {
        $this->seedOperationalData();

        $report = app(ExecutiveReportService::class)->build('weekly', $this->monday);

        $this->assertSame('Mingguan', $report['period_label']);
        $this->assertSame('November 2026', $report['pnl']['period_label']);
        $this->assertSame(1, $report['pnl']['summary']['profit']);
        $this->assertSame(1, $report['pnl']['summary']['loss']);
        $this->assertSame('LOSS-1', $report['pnl']['top_loss'][0]['site_id']);
        $this->assertSame(-400.0, $report['pnl']['top_loss'][0]['profit_loss']);
        $this->assertCount(1, $report['pnl']['top_loss']);

        $this->assertSame(
            AnomaliTagihanPln::query()->where('kenaikan_persen', '>', 50)->count(),
            $report['electricity']['centralized_count']
        );
        $this->assertSame(
            AnomaliTagihanInbuilding::query()->where('kenaikan_persen', '>', 50)->count(),
            $report['electricity']['inbuilding_count']
        );

        $this->assertSame(['sewa_lahan', 'site_tp', 'site_telkomsel', 'combat'], array_keys($report['infrastructure']));
        $this->assertSame(1, $report['po']['hq_by_status']['Draft']);
        $this->assertSame(1, $report['po']['hq_by_status']['Approved']);
        $this->assertSame(2, $report['po']['hq_total']);
        $this->assertSame(
            ['Manager NOP' => 1, 'Manager SQ' => 1, 'Manager NOS' => 0, 'Manager NBAE' => 0],
            $report['presales']['waiting_by_step']
        );
        $this->assertSame(1, $report['presales']['completed_total']);
        $this->assertSame(['success' => 1, 'failed' => 1], $report['imports']);
    }

    public function test_command_stores_the_pdf_and_emails_valid_recipients(): void
    {
        $this->seedOperationalData();
        Storage::fake('private');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'simawar@example.test');
        config()->set('mail.executive_report_to', 'boss@example.test; not-an-email, ops@example.test');
        app('mail.manager')->purge();
        $this->travelTo($this->monday);

        $this->artisan('reports:send-executive', ['period' => 'weekly'])->assertSuccessful();

        $files = Storage::disk('private')->files('reports/executive');
        $this->assertSame(['reports/executive/laporan-eksekutif-weekly-20261207.pdf'], $files);
        $this->assertStringStartsWith('%PDF', Storage::disk('private')->get($files[0]));

        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $email = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame(['boss@example.test', 'ops@example.test'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertStringContainsString('Laporan Eksekutif SIMAWAR — Mingguan', $email->getSubject());
        $attachment = $email->getAttachments()[0];
        $this->assertSame('laporan-eksekutif-weekly-20261207.pdf', $attachment->getFilename());
        $this->assertStringStartsWith('%PDF', $attachment->getBody());
    }

    public function test_command_without_recipients_only_stores_the_pdf(): void
    {
        Storage::fake('private');
        config()->set('mail.default', 'array');
        config()->set('mail.executive_report_to', '');
        app('mail.manager')->purge();

        $this->artisan('reports:send-executive', ['period' => 'monthly'])->assertSuccessful();

        $this->assertCount(1, Storage::disk('private')->files('reports/executive'));
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->artisan('reports:send-executive', ['period' => 'daily'])->assertFailed();
    }

    public function test_only_admin_can_download_the_report(): void
    {
        $this->actingAs($this->userWithRole('viewer'))->get(route('reports.executive', 'weekly'))->assertForbidden();

        $response = $this->actingAs($this->userWithRole('admin'))->get(route('reports.executive', 'monthly'));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('laporan-eksekutif-monthly-', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_reports_are_scheduled_monday_and_first_of_month_mornings(): void
    {
        $events = collect(app(Schedule::class)->events());
        $weekly = $events->sole(fn ($event) => str_contains($event->command ?? '', 'reports:send-executive') && str_contains($event->command, 'weekly'));
        $monthly = $events->sole(fn ($event) => str_contains($event->command ?? '', 'reports:send-executive') && str_contains($event->command, 'monthly'));

        foreach ([
            ['2026-12-07 07:00:00', true, false], // Monday 7 December
            ['2026-12-08 07:00:00', false, false], // Tuesday
            ['2026-12-01 07:00:00', false, true], // Tuesday 1 December
            ['2026-12-07 08:00:00', false, false],
        ] as [$time, $weeklyDue, $monthlyDue]) {
            CarbonImmutable::setTestNow($time.' Asia/Jakarta');
            $this->assertSame($weeklyDue, $weekly->isDue(app()), 'weekly '.$time);
            $this->assertSame($monthlyDue, $monthly->isDue(app()), 'monthly '.$time);
        }
        CarbonImmutable::setTestNow();
    }

    private function seedOperationalData(): void
    {
        $profit = DB::table('sites')->insertGetId(['site_id' => 'PROFIT-1', 'site_name' => 'Site Profit']);
        $loss = DB::table('sites')->insertGetId(['site_id' => 'LOSS-1', 'site_name' => 'Site Loss']);
        DB::table('site_monthly_metrics')->insert([
            ['site_id' => $profit, 'bulan' => 11, 'tahun' => 2026, 'revenue' => 900, 'cost' => 100, 'profit_loss' => 800, 'is_anomaly' => false],
            ['site_id' => $loss, 'bulan' => 11, 'tahun' => 2026, 'revenue' => 100, 'cost' => 500, 'profit_loss' => -400, 'is_anomaly' => false],
            ['site_id' => $loss, 'bulan' => 10, 'tahun' => 2026, 'revenue' => 100, 'cost' => 900, 'profit_loss' => -800, 'is_anomaly' => false],
        ]);

        OperationalDatasets::save('po-hq', ['po_number' => 'HQ-1', 'vendor_name' => 'Vendor', 'status' => 'Draft', 'expense_type' => 'Capex'], true, 'Tester');
        OperationalDatasets::save('po-hq', ['po_number' => 'HQ-2', 'vendor_name' => 'Vendor', 'status' => 'Approved', 'expense_type' => 'Opex'], true, 'Tester');

        foreach ([['Pending', 2], ['In Progress', 3], ['Completed', 5]] as [$status, $step]) {
            DocumentCirculation::create([
                'document_title' => 'Dokumen '.$status, 'file_name' => 'a.pdf', 'file_path' => 'document-circulation/a.pdf',
                'status' => $status, 'current_step' => $step,
            ]);
        }

        // Two uploads during last week, one before it.
        foreach ([
            [ImportRun::STATUS_SUCCESS, '2026-12-01 10:00'],
            [ImportRun::STATUS_FAILED, '2026-12-06 22:00'],
            [ImportRun::STATUS_SUCCESS, '2026-11-29 10:00'],
        ] as [$status, $wib]) {
            ImportRun::create([
                'module' => 'Site Owner', 'file_name' => 'x.xlsx', 'status' => $status,
                'started_at' => CarbonImmutable::parse($wib, 'Asia/Jakarta')->setTimezone(config('app.timezone')),
            ]);
        }
    }
}
