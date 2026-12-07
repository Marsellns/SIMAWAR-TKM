<?php

namespace Tests\Feature;

use App\Filament\Pages\ActivityLog;
use App\Models\DocumentCirculation;
use App\Models\PoVarcost;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class ActivityLogPageTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    public function test_only_admin_can_open_the_activity_log(): void
    {
        $this->actingAs($this->userWithRole('viewer'))
            ->get('/report/activity-log')
            ->assertForbidden();

        $this->actingAs($this->userWithRole('admin'))
            ->get('/report/activity-log')
            ->assertOk()
            ->assertSee('Activity Log');
    }

    public function test_po_varcost_changes_are_audited_without_timestamp_noise(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $po = PoVarcost::create([
            'po_number' => 'PO-AUDIT-1', 'expense_type' => 'Opex',
            'description' => 'Sewa genset', 'po_year' => 2026, 'update_by' => $admin->name,
        ]);
        $po->update(['gr_status' => 'GR Done', 'update_by' => 'Someone else']);
        // Touching only the excluded bookkeeping columns must not create a log.
        $po->update(['update_by' => 'Third person', 'update_at' => now()->addMinute()]);

        $activities = Activity::query()->forSubject($po)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $activities->pluck('event')->all());
        $this->assertTrue($activities[1]->causer->is($admin));
        $this->assertSame(['gr_status: (empty) → GR Done'], ActivityLog::summarize($activities[1]));
        $this->assertArrayNotHasKey('update_by', $activities[0]->changes->get('attributes'));

        Filament::setCurrentPanel(Filament::getPanel('report'));
        Livewire::test(ActivityLog::class)
            ->assertSee('PO Varcost')
            ->assertSee('gr_status: (empty) → GR Done');
    }

    public function test_presales_status_and_user_accounts_are_audited_but_passwords_are_not(): void
    {
        $user = $this->userWithRole('viewer');
        $user->update(['password' => 'a-new-secret-password', 'account_status' => 'rejected']);

        $userChange = Activity::query()->forSubject($user)->where('event', 'updated')->sole();
        $this->assertSame(['account_status' => 'rejected'], $userChange->changes->get('attributes'));
        $this->assertSame(0, Activity::query()->forSubject($user)
            ->where(fn ($query) => $query->where('attribute_changes', 'like', '%password%')
                ->orWhere('properties', 'like', '%password%'))
            ->count());

        $document = DocumentCirculation::create([
            'document_title' => 'Audit Presales', 'file_name' => 'a.pdf', 'file_path' => 'document-circulation/a.pdf',
            'status' => 'Pending', 'current_step' => 2,
        ]);
        $document->update(['status' => 'In Progress', 'current_step' => 3]);

        $change = Activity::query()->forSubject($document)->where('event', 'updated')->sole();
        $this->assertSame(['status: Pending → In Progress', 'current_step: 2 → 3'], ActivityLog::summarize($change));
    }
}
