<?php

namespace Tests\Feature\Presales;

use App\Models\DocumentApproval;
use App\Models\DocumentCirculation;
use App\Services\PresalesDocumentNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class PresalesApprovalReminderTest extends TestCase
{
    use CreatesUsersWithRoles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'notifications.timezone' => 'Asia/Jakarta',
            'notifications.presales_reminder_days' => 2,
            'notifications.presales_escalation_days' => 5,
        ]);
    }

    public function test_business_days_skip_weekends(): void
    {
        $friday = CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Jakarta');

        $this->assertSame(0, PresalesDocumentNotificationService::businessDaysBetween($friday, $friday->setTime(18, 0)));
        $this->assertSame(0, PresalesDocumentNotificationService::businessDaysBetween($friday, $friday->addDays(2)));
        $this->assertSame(1, PresalesDocumentNotificationService::businessDaysBetween($friday, $friday->addDays(3)));
        $this->assertSame(2, PresalesDocumentNotificationService::businessDaysBetween($friday, $friday->addDays(4)));
    }

    public function test_waiting_documents_remind_step_managers_and_escalate_to_admins_once_per_day(): void
    {
        $admin = $this->userWithRole('admin');
        $nop = $this->userWithRole('manager_nop');
        $sq = $this->userWithRole('manager_sq');
        $nos = $this->userWithRole('manager_nos');
        $viewer = $this->userWithRole('viewer');

        // Monday 7 December 2026, 08:00 WIB.
        $now = CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Jakarta');

        // Uploaded last Friday: one business day, below the reminder SLA.
        $fresh = $this->document('Baru diunggah', 'Pending', 2);
        $this->approval($fresh, 1, 'uploaded', '2026-12-04 10:00');

        // Forwarded to Manager SQ last Wednesday: three business days.
        $waiting = $this->document('Menunggu SQ', 'In Progress', 3);
        $this->approval($waiting, 1, 'uploaded', '2026-11-20 09:00');
        $this->approval($waiting, 2, 'approved', '2026-12-02 10:00');

        // No approval rows at all: falls back to created_at (six business days).
        $stale = $this->document('Tertahan di NOS', 'In Progress', 4);
        DB::table('document_circulations')->where('id', $stale->id)
            ->update(['created_at' => $this->appTime('2026-11-27 09:00')]);

        // Finished documents never trigger reminders.
        foreach (['Completed' => 5, 'Rejected' => 2] as $status => $step) {
            $done = $this->document('Dokumen '.$status, $status, $step);
            $this->approval($done, 1, 'uploaded', '2026-11-01 09:00');
        }

        $service = app(PresalesDocumentNotificationService::class);
        $this->assertSame(['reminded' => 1, 'escalated' => 1], $service->sendApprovalReminders($now));

        $this->assertSame(0, $nop->fresh()->notifications()->count());
        $this->assertSame(0, $viewer->fresh()->notifications()->count());

        $reminder = $sq->fresh()->notifications()->sole();
        $this->assertSame('presales_approval_reminder', $reminder->data['type']);
        $this->assertSame('Pengingat approval Presales', $reminder->data['title']);
        $this->assertSame($waiting->id, $reminder->data['document_id']);
        $this->assertSame(3, $reminder->data['waiting_business_days']);
        $this->assertSame(route('presales.show', $waiting), $reminder->data['url']);

        foreach ([$nos, $admin] as $recipient) {
            $escalation = $recipient->fresh()->notifications()->sole();
            $this->assertSame('presales_approval_escalation', $escalation->data['type']);
            $this->assertSame($stale->id, $escalation->data['document_id']);
            $this->assertSame(6, $escalation->data['waiting_business_days']);
        }

        // A second run on the same day must not duplicate notifications.
        $this->assertSame(['reminded' => 0, 'escalated' => 0], $service->sendApprovalReminders($now->setTime(17, 0)));
        $this->assertSame(1, $sq->fresh()->notifications()->count());
        $this->assertSame(1, $admin->fresh()->notifications()->count());

        // On Tuesday the SQ document is reminded again, the NOS document is
        // escalated again, and the Friday upload now reaches two business
        // days (Monday, Tuesday), so Manager NOP is reminded for the first time.
        $this->assertSame(['reminded' => 2, 'escalated' => 1], $service->sendApprovalReminders($now->addDay()));
        $this->assertSame(2, $sq->fresh()->notifications()->count());
        $this->assertSame(2, $nos->fresh()->notifications()->count());
        $nopReminder = $nop->fresh()->notifications()->sole();
        $this->assertSame($fresh->id, $nopReminder->data['document_id']);
        $this->assertSame(2, $nopReminder->data['waiting_business_days']);
    }

    public function test_reminders_are_scheduled_on_weekday_mornings_only(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(
            fn ($event) => str_contains($event->command ?? '', 'presales:send-approval-reminders')
        );

        foreach ([
            '2026-12-07 08:00:00' => true,  // Monday morning
            '2026-12-07 17:00:00' => false, // Monday evening
            '2026-12-05 08:00:00' => false, // Saturday morning
        ] as $time => $due) {
            CarbonImmutable::setTestNow($time.' Asia/Jakarta');
            $this->assertSame($due, $event->isDue(app()), $time);
        }
        CarbonImmutable::setTestNow();
    }

    public function test_command_reports_the_reminder_summary(): void
    {
        $this->userWithRole('manager_nop');
        $document = $this->document('Menunggu NOP', 'Pending', 2);
        $this->approval($document, 1, 'uploaded', '2026-12-01 09:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Jakarta'));

        $this->artisan('presales:send-approval-reminders')
            ->expectsOutput('Pengingat Presales: 1 dokumen diingatkan, 0 dokumen dieskalasi.')
            ->assertSuccessful();
    }

    private function document(string $title, string $status, int $step): DocumentCirculation
    {
        return DocumentCirculation::create([
            'document_title' => $title,
            'file_name' => 'presales.pdf',
            'file_path' => 'document-circulation/presales.pdf',
            'status' => $status,
            'current_step' => $step,
        ]);
    }

    private function approval(DocumentCirculation $document, int $step, string $action, string $wib): void
    {
        DocumentApproval::create([
            'document_id' => $document->id,
            'step' => $step,
            'approver_name' => 'Penguji',
            'action' => $action,
            'acted_at' => $this->appTime($wib),
        ]);
    }

    /** A WIB wall-clock time expressed in the application's storage time zone. */
    private function appTime(string $wib): CarbonImmutable
    {
        return CarbonImmutable::parse($wib, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
    }
}
