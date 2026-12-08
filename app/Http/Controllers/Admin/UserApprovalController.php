<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\BackfillOperationalNotifications;
use App\Support\RoleChangeLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class UserApprovalController extends Controller
{
    public function __construct(private readonly BackfillOperationalNotifications $notifications) {}

    public function index(): View
    {
        return view('admin.user-approvals', [
            'pendingUsers' => User::query()
                ->where('account_status', 'pending')
                ->with('roles')
                ->latest()
                ->get(),
        ]);
    }

    public function approve(User $user): RedirectResponse
    {
        abort_unless($user->account_status === 'pending', 422, 'The account is not awaiting approval.');

        DB::transaction(function () use ($user): void {
            $user->update([
                'account_status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);
            // Only self-service roles can be granted by approval. A request for
            // any other role (e.g. a legacy "admin" request) becomes viewer;
            // admin access is granted separately from Kelola Pengguna.
            $role = array_key_exists((string) $user->requested_role, RegisterController::requestableRoles())
                ? $user->requested_role
                : 'viewer';
            RoleChangeLog::sync($user, [$role], 'account approval');
            $this->notifications->forApprovedUser($user);
        });

        return back()->with('status', 'Account ' . $user->email . ' approved successfully.');
    }

    public function reject(User $user): RedirectResponse
    {
        abort_unless($user->account_status === 'pending', 422, 'The account is not awaiting approval.');

        $user->update(['account_status' => 'rejected']);

        return back()->with('status', 'Account request for ' . $user->email . ' rejected.');
    }
}
