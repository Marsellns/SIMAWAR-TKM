<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function showLoginForm(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::attempt($credentials)) {
            $user = Auth::user();
            if ($user->account_status !== 'approved') {
                Auth::logout();

                return back()->withErrors([
                    'email' => $user->account_status === 'pending'
                        ? 'The account is still awaiting admin approval.'
                        : 'The account cannot be used.',
                ])->onlyInput('email');
            }

            $request->session()->regenerate();

            return redirect()->route($user->dashboardRoute());
        }

        return back()
            ->withErrors(['email' => 'Incorrect email or password.'])
            ->onlyInput('email');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
