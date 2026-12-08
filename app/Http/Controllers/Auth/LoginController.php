<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** Failed attempts allowed per e-mail + IP within DECAY_SECONDS. */
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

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

        // Besides the per-IP route throttle, limit guesses per account+IP so
        // one address cannot spend its whole budget on a single account.
        $throttleKey = 'login:'.Str::lower($credentials['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => 'Too many login attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        if (Auth::attempt($credentials)) {
            RateLimiter::clear($throttleKey);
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

        RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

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
