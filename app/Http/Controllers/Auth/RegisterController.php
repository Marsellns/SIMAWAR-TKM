<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DashboardViewerRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function showRegistrationForm(): View
    {
        return view('auth.register', [
            'roles' => self::requestableRoles(),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()->symbols()],
            'requested_role' => ['required', Rule::in(array_keys(self::requestableRoles()))],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'account_status' => 'pending',
            'requested_role' => $validated['requested_role'],
        ]);

        return redirect()->route('login')->with('status', 'Your access request has been sent and is awaiting admin approval.');
    }

    /**
     * Roles a public visitor may request. Admin is deliberately absent:
     * administrator access is only granted by an existing admin from
     * Kelola Pengguna, never through self-registration plus one approval.
     *
     * @return array<string, string>
     */
    public static function requestableRoles(): array
    {
        return [
            'viewer' => 'Viewer (requires approval)',
            'manager_nop' => 'Manager NOP (Presales approval)',
            'manager_sq' => 'Manager SQ (Presales approval)',
            'manager_nos' => 'Manager NOS (Presales approval)',
            'manager_nbae' => 'Manager NBAE (Presales approval)',
            ...DashboardViewerRole::options(),
        ];
    }
}
