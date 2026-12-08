<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#143c34">
    <title>Create Account — SIMAWAR</title>
    <link href="{{ asset('css/auth.css') }}" rel="stylesheet">
</head>
<body class="simawar-auth-page">
    <main class="simawar-auth-shell">
        @include('auth.partials.login-hero')

        <section class="simawar-auth-form-side" aria-labelledby="register-title">
            <div class="simawar-auth-form-wrap">
                <div class="simawar-auth-index"><span>SYSTEM ACCESS</span><span>SIMAWAR / 02</span></div>
                <div class="simawar-auth-intro simawar-auth-intro-register">
                    <p class="simawar-auth-kicker">ACCOUNT REGISTRATION</p>
                    <h1 id="register-title">Start here.</h1>
                    <p>Fill in your details to request access to SIMAWAR. Your request will be reviewed by an admin.</p>
                </div>

                @if ($errors->any())
                    <div class="simawar-auth-alert simawar-auth-alert-error" role="alert">{{ $errors->first() }}</div>
                @endif

                <form method="POST" action="{{ route('register') }}" class="simawar-auth-form">
                    @csrf
                    <div class="simawar-auth-field">
                        <label for="name">Full name</label>
                        <input type="text" id="name" name="name" value="{{ old('name') }}"
                               autocomplete="name" placeholder="Enter your full name"
                               maxlength="255" @if ($errors->has('name')) aria-invalid="true" @endif required autofocus>
                    </div>
                    <div class="simawar-auth-field">
                        <label for="email">Account email</label>
                        <input type="email" id="email" name="email" value="{{ old('email') }}"
                               autocomplete="email" inputmode="email" placeholder="name@email.com"
                               maxlength="255" @if ($errors->has('email')) aria-invalid="true" @endif required>
                    </div>
                    <div class="simawar-auth-field">
                        <label for="requested_role">Requested role</label>
                        <select id="requested_role" name="requested_role" @if ($errors->has('requested_role')) aria-invalid="true" @endif required>
                            @foreach ($roles as $role => $label)
                                <option value="{{ $role }}" @selected(old('requested_role', 'viewer') === $role)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="simawar-auth-field">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password"
                               autocomplete="new-password" placeholder="Create a password"
                               minlength="12" aria-describedby="password-hint"
                               @if ($errors->has('password')) aria-invalid="true" @endif required>
                        <p class="simawar-auth-field-hint" id="password-hint">At least 12 characters, including an uppercase letter, a number, and a symbol.</p>
                    </div>
                    <div class="simawar-auth-field">
                        <label for="password_confirmation">Confirm password</label>
                        <input type="password" id="password_confirmation" name="password_confirmation"
                               autocomplete="new-password" placeholder="Repeat the password" minlength="12" required>
                    </div>
                    <button type="submit" class="simawar-auth-submit">
                        <span>Request SIMAWAR access</span><span aria-hidden="true">↗</span>
                    </button>
                </form>

                <p class="simawar-auth-register">Already have an account? <a href="{{ route('login') }}">Back to sign in</a></p>
                <p class="simawar-auth-note">The account can be used after the access request is approved by an admin.</p>
            </div>
        </section>
    </main>
</body>
</html>
