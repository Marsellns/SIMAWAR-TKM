<?php

namespace Tests\Feature;

use App\Filament\Pages\UserManagement;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class AccountRoleSecurityTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'viewer', 'manager_nop'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_public_registration_cannot_request_admin(): void
    {
        $this->get(route('register'))->assertOk()
            ->assertDontSee('value="admin"', false);

        $this->post(route('register'), [
            'name' => 'Outsider',
            'email' => 'outsider@example.test',
            'password' => 'Security!Pass123',
            'password_confirmation' => 'Security!Pass123',
            'requested_role' => 'admin',
        ])->assertSessionHasErrors('requested_role');

        $this->assertDatabaseMissing('users', ['email' => 'outsider@example.test']);
    }

    public function test_approval_never_grants_admin_and_logs_the_role_change(): void
    {
        $admin = $this->userWithRole('admin');
        $legacy = User::factory()->create(['account_status' => 'pending', 'requested_role' => 'admin']);
        $manager = User::factory()->create(['account_status' => 'pending', 'requested_role' => 'manager_nop']);

        $this->actingAs($admin)->post(route('admin.user-approvals.approve', $legacy))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.user-approvals.approve', $manager))->assertRedirect();

        $this->assertSame(['viewer'], $legacy->fresh()->getRoleNames()->all());
        $this->assertSame(['manager_nop'], $manager->fresh()->getRoleNames()->all());

        $change = $this->roleChange($legacy);
        $this->assertSame('(none)', $change->changes->get('old')['roles']);
        $this->assertSame('viewer', $change->changes->get('attributes')['roles']);
        $this->assertTrue($change->causer->is($admin));
    }

    public function test_admin_access_is_granted_only_by_retyping_the_email(): void
    {
        $admin = $this->userWithRole('admin');
        $target = $this->userWithRole('viewer');
        $otherAdmin = $this->userWithRole('admin');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('report'));

        Livewire::test(UserManagement::class)
            ->assertActionHidden(TestAction::make('makeAdmin')->table($admin))
            ->assertActionHidden(TestAction::make('makeAdmin')->table($otherAdmin))
            ->callAction(TestAction::make('makeAdmin')->table($target), data: ['confirm_email' => 'someone-else@example.test'])
            ->assertHasActionErrors(['confirm_email' => 'in']);
        $this->assertSame(['viewer'], $target->fresh()->getRoleNames()->all());

        Livewire::test(UserManagement::class)
            ->callAction(TestAction::make('makeAdmin')->table($target), data: ['confirm_email' => $target->email])
            ->assertHasNoActionErrors();

        $this->assertSame(['admin'], $target->fresh()->getRoleNames()->all());
        $change = $this->roleChange($target);
        $this->assertSame('viewer', $change->changes->get('old')['roles']);
        $this->assertSame('admin', $change->changes->get('attributes')['roles']);
        $this->assertSame('granted administrator access', $change->properties->get('reason'));
    }

    public function test_dashboard_access_changes_are_logged(): void
    {
        $admin = $this->userWithRole('admin');
        $target = $this->userWithRole('manager_nop');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('report'));

        Livewire::test(UserManagement::class)
            ->callAction(TestAction::make('changeDashboardAccess')->table($target), data: ['role' => 'viewer'])
            ->assertHasNoActionErrors();

        $change = $this->roleChange($target);
        $this->assertSame('manager_nop', $change->changes->get('old')['roles']);
        $this->assertSame('viewer', $change->changes->get('attributes')['roles']);
    }

    private function roleChange(User $user): Activity
    {
        return Activity::query()->forSubject($user)->latest('id')->get()
            ->first(fn (Activity $activity): bool => isset($activity->changes->get('attributes')['roles']));
    }
}
