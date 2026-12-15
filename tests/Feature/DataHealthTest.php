<?php

namespace Tests\Feature;

use App\Filament\Pages\DataHealth;
use App\Services\DataHealthService;
use App\Services\OperationalDigestService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class DataHealthTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-15 07:30', 'Asia/Jakarta');
        $this->travelTo($this->now);
    }

    public function test_an_empty_database_has_nothing_late_and_no_findings(): void
    {
        $service = app(DataHealthService::class);
        $report = $service->report();

        $this->assertSame('2026-12', $report['current_period']);
        $this->assertSame(['empty'], array_values(array_unique(array_column($report['periodic'], 'status'))));
        $this->assertSame([0], array_values(array_unique(array_column($report['quality'], 'count'))));
        $this->assertSame(['data_late' => 0, 'data_quality' => 0], $service->counts());
        $this->artisan('simaster:data-health')->assertSuccessful();
    }

    public function test_a_monthly_dataset_is_late_only_past_the_limit_and_future_months_do_not_hide_it(): void
    {
        // December: October is two months behind (OK), September three (late).
        DB::table('payment_ibc')->insert(['site_id' => 'IBC-1', 'bulan' => 10, 'tahun' => 2026, 'jumlah_tagihan' => 1]);
        DB::table('payment_pln')->insert([
            ['id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'bulan' => 9, 'tahun' => 2026, 'harga' => 1],
            // A mistyped future month must not make Payment PLN look current.
            ['id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'bulan' => 1, 'tahun' => 2027, 'harga' => 1],
        ]);
        DB::table('listrik_pln')->insert(['id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'nop' => 'BEKASI']);
        DB::table('listrik_inbuilding')->insert(['site_id' => 'IBC-1']);

        $report = app(DataHealthService::class)->report();
        $periodic = collect($report['periodic'])->keyBy('key');

        $this->assertSame(['2026-09', 3, 'late'], [$periodic['payment_pln']['latest'], $periodic['payment_pln']['lag_months'], $periodic['payment_pln']['status']]);
        $this->assertSame(['2026-10', 2, 'ok'], [$periodic['payment_ibc']['latest'], $periodic['payment_ibc']['lag_months'], $periodic['payment_ibc']['status']]);
        $this->assertSame('empty', $periodic['pnl']['status']);

        $invalid = collect($report['quality'])->firstWhere('key', 'invalid_period');
        $this->assertSame(1, $invalid['count']);
        $this->assertSame(['payment_pln', 'S1', 1, 2027], [
            $invalid['sample'][0]['source_table'], $invalid['sample'][0]['site_id'],
            (int) $invalid['sample'][0]['bulan'], (int) $invalid['sample'][0]['tahun'],
        ]);
    }

    public function test_quality_checks_find_unmatched_missing_and_duplicate_rows_only(): void
    {
        DB::table('listrik_pln')->insert([
            ['id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'nop' => 'BEKASI', 'status_aktif_site' => 'Aktif'],
            ['id_pelanggan' => 'ACC-2', 'site_id' => 'S2', 'nop' => ' ', 'status_aktif_site' => 'Aktif'],
            ['id_pelanggan' => 'ACC-3', 'site_id' => 'S3', 'nop' => null, 'status_aktif_site' => 'Tidak Aktif'],
        ]);
        DB::table('payment_pln')->insert([
            // Matches ACC-1 after trimming and upper-casing.
            ['id_pelanggan' => ' acc-1 ', 'site_id' => 'S1', 'bulan' => 11, 'tahun' => 2026, 'harga' => 100],
            ['id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'bulan' => 11, 'tahun' => 2026, 'harga' => 100],
            ['id_pelanggan' => 'ACC-X', 'site_id' => 'SX', 'bulan' => 10, 'tahun' => 2026, 'harga' => 50],
            ['id_pelanggan' => 'ACC-X', 'site_id' => 'SX', 'bulan' => 11, 'tahun' => 2026, 'harga' => 50],
        ]);
        DB::table('listrik_inbuilding')->insert(['site_id' => 'IBC-1']);
        DB::table('payment_ibc')->insert([
            ['site_id' => 'IBC-1', 'bulan' => 11, 'tahun' => 2026, 'invoice' => 'INV-1', 'jumlah_tagihan' => 10],
            ['site_id' => 'IBC-1', 'bulan' => 11, 'tahun' => 2026, 'invoice' => 'inv-1', 'jumlah_tagihan' => 10],
            ['site_id' => 'IBC-1', 'bulan' => 11, 'tahun' => 2026, 'invoice' => 'INV-2', 'jumlah_tagihan' => 10],
            // Period totals without an invoice are summed by design.
            ['site_id' => 'IBC-1', 'bulan' => 10, 'tahun' => 2026, 'invoice' => null, 'jumlah_tagihan' => 10],
            ['site_id' => 'IBC-1', 'bulan' => 10, 'tahun' => 2026, 'invoice' => null, 'jumlah_tagihan' => 10],
            ['site_id' => 'IBC-9', 'bulan' => 11, 'tahun' => 2026, 'invoice' => 'INV-9', 'jumlah_tagihan' => 10],
        ]);
        $withNop = DB::table('sites')->insertGetId(['site_id' => 'P1']);
        $withoutNop = DB::table('sites')->insertGetId(['site_id' => 'P2']);
        DB::table('site_owners')->insert([['site_code' => 'p1', 'nop' => 'BEKASI'], ['site_code' => 'P2', 'nop' => null]]);
        DB::table('site_monthly_metrics')->insert([
            ['site_id' => $withNop, 'bulan' => 11, 'tahun' => 2026],
            ['site_id' => $withoutNop, 'bulan' => 11, 'tahun' => 2026],
            // Not the latest period: not checked.
            ['site_id' => $withoutNop, 'bulan' => 10, 'tahun' => 2026],
        ]);

        $quality = collect(app(DataHealthService::class)->report()['quality'])->keyBy('key');

        $this->assertSame(1, $quality['payment_pln_unknown_account']['count']);
        $this->assertSame(['ACC-X', 2, 202610, 202611], [
            $quality['payment_pln_unknown_account']['sample'][0]['id_pelanggan'],
            (int) $quality['payment_pln_unknown_account']['sample'][0]['payment_rows'],
            (int) $quality['payment_pln_unknown_account']['sample'][0]['first_period'],
            (int) $quality['payment_pln_unknown_account']['sample'][0]['last_period'],
        ]);
        $this->assertSame(1, $quality['payment_ibc_unknown_site']['count']);
        $this->assertSame('IBC-9', $quality['payment_ibc_unknown_site']['sample'][0]['site_id']);
        // The inactive account without NOP is not reported.
        $this->assertSame(1, $quality['listrik_pln_missing_nop']['count']);
        $this->assertSame('ACC-2', $quality['listrik_pln_missing_nop']['sample'][0]['id_pelanggan']);
        $this->assertSame(1, $quality['pnl_site_missing_nop']['count']);
        $this->assertSame('P2', $quality['pnl_site_missing_nop']['sample'][0]['site_id']);
        $this->assertSame(1, $quality['duplicate_payment_pln']['count']);
        $this->assertSame(2, (int) $quality['duplicate_payment_pln']['sample'][0]['copies']);
        $this->assertSame(1, $quality['duplicate_payment_ibc']['count']);
        $this->assertSame('INV-1', $quality['duplicate_payment_ibc']['sample'][0]['invoice']);
        $this->assertSame(0, $quality['invalid_period']['count']);

        $this->assertSame(['data_late' => 0, 'data_quality' => 6], app(DataHealthService::class)->counts());
        $this->artisan('simaster:data-health')->assertFailed();
    }

    public function test_results_are_recomputed_after_an_upload_changes_the_report_version(): void
    {
        $service = app(DataHealthService::class);
        $this->assertSame(0, collect($service->report()['quality'])->sum('count'));

        DB::table('payment_ibc')->insert(['site_id' => 'IBC-9', 'bulan' => 11, 'tahun' => 2026]);
        // Cached until the data version changes, as after any upload or edit.
        $this->assertSame(0, collect($service->report()['quality'])->sum('count'));
        \App\Support\ReportDataVersion::changed();
        $this->assertSame(1, collect($service->report()['quality'])->sum('count'));
    }

    public function test_the_digest_lists_late_data_and_findings_in_indonesian(): void
    {
        DB::table('payment_pln')->insert(['id_pelanggan' => 'ACC-X', 'site_id' => 'SX', 'bulan' => 9, 'tahun' => 2026, 'harga' => 1]);

        $digest = app(OperationalDigestService::class);
        $counts = $digest->counts();
        $this->assertSame(1, $counts['data_late']);
        $this->assertSame(1, $counts['data_quality']);

        $message = $digest->telegramMessage('Ringkasan pagi');
        $this->assertNotNull($message);
        $this->assertStringContainsString('<b>Data Health</b>', $message);
        $this->assertStringContainsString('• Data terlambat: Payment PLN (Centralized) (terakhir September 2026)', $message);
        $this->assertStringContainsString('• Rekening Payment PLN tidak ada di master Listrik PLN: 1 rekening', $message);
    }

    public function test_only_admin_opens_the_page_and_downloads_every_row_of_a_check(): void
    {
        DB::table('payment_ibc')->insert([
            ['site_id' => 'IBC-8', 'bulan' => 11, 'tahun' => 2026],
            ['site_id' => 'IBC-9', 'bulan' => 11, 'tahun' => 2026],
        ]);
        config(['data_health.sample_rows' => 1]);

        $this->actingAs($this->userWithRole('viewer'))->get('/report/data-health')->assertForbidden();

        $this->actingAs($this->userWithRole('admin'))->get('/report/data-health')->assertOk()
            ->assertSee('Data Health')
            ->assertSee('Payment IBC sites missing from the Listrik Inbuilding master')
            ->assertSee('Show 1 of 2');

        $this->assertCount(2, app(DataHealthService::class)->rows('payment_ibc_unknown_site'));
        Filament::setCurrentPanel(Filament::getPanel('report'));
        Livewire::test(DataHealth::class)->call('download', 'payment_ibc_unknown_site')->assertFileDownloaded();
    }
}
