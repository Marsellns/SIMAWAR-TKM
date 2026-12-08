<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#143c34">
    <title>Sign In — SIMAWAR</title>
    <link href="{{ asset('css/auth.css') }}" rel="stylesheet">
</head>
<body class="simawar-auth-page">
    <main class="simawar-auth-shell">
        @include('auth.partials.login-hero')

        <section class="simawar-auth-form-side" aria-labelledby="login-title">
            <div class="simawar-auth-form-wrap">
                <div class="simawar-auth-index"><span>SYSTEM ACCESS</span><span>SIMAWAR / 01</span></div>
                <div class="simawar-auth-intro">
                    <p class="simawar-auth-kicker">INTERNAL PORTAL</p>
                    <h1 id="login-title">Welcome back.</h1>
                    <p>Sign in with a registered account to continue your work.</p>
                </div>

                @if ($errors->any())
                    <div class="simawar-auth-alert simawar-auth-alert-error" role="alert">{{ $errors->first() }}</div>
                @endif
                @if (session('status'))
                    <div class="simawar-auth-alert simawar-auth-alert-success" role="status">{{ session('status') }}</div>
                @endif

                <form method="POST" action="{{ route('login') }}" class="simawar-auth-form">
                    @csrf
                    <div class="simawar-auth-field">
                        <label for="email">Account email</label>
                        <input type="email" id="email" name="email" value="{{ old('email') }}"
                               autocomplete="username" inputmode="email" placeholder="name@email.com"
                               required>
                    </div>
                    <div class="simawar-auth-field">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password"
                               autocomplete="current-password" placeholder="Enter your password" required>
                    </div>
                    <button type="submit" class="simawar-auth-submit">
                        <span>Sign in to SIMAWAR</span><span aria-hidden="true">↗</span>
                    </button>
                </form>

                <p class="simawar-auth-register">Don't have an account? <a href="{{ route('register') }}">Request access</a></p>
                <p class="simawar-auth-note">System access is only for approved users.</p>
            </div>
        </section>
    </main>
</body>
</html>
