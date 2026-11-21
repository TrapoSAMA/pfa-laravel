{{-- Derived from Postfix Admin templates/totp.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card card-body">
        <h1 class="h4">{{ $labels['pTOTP_welcome'] }}</h1>
        <p>{{ $labels['pLogin_username'] }} {{ $username }}</p>
        @if ($enabled)<p>{{ $labels['pTOTP_enabled'] }}</p>@endif
        @foreach ($errors as $error)
            <p class="alert alert-danger" role="alert">{{ $error }}</p>
        @endforeach

        <details @if (!$enabled || $errors) open @endif>
            <summary>{{ $enabled ? $labels['pTOTP_restart'] : $labels['change_TOTP'] }}</summary>
            <form method="post" action="{{ $actionUrl }}" class="mt-3">
                @csrf
                <input type="hidden" name="enrollment" value="{{ $challenge }}">
                <label for="fPassword_current">{{ $labels['pPassword_password_current'] }}</label>
                <input class="form-control mb-3" id="fPassword_current" type="password" name="fPassword_current" autocomplete="current-password" required>
                <div class="mb-3">
                    <p>{{ $labels['pTOTP_secret'] }}</p>
                    <img src="data:image/png;base64,{{ $qr }}" alt="">
                    <code>{{ $secret }}</code>
                </div>
                <label for="fTOTP_code">{{ $labels['pTOTP_code'] }}</label>
                <input class="form-control" id="fTOTP_code" name="fTOTP_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}">
                <p class="form-text">{{ $labels['pTOTP_code_text'] }}</p>
                <button class="btn btn-primary" type="submit" name="action" value="enable">{{ $labels['change_TOTP'] }}</button>
                @if ($enabled)
                    <button class="btn btn-outline-danger" type="submit" name="action" value="disable">{{ $labels['disable'] ?? 'Disable MFA' }}</button>
                @endif
            </form>
        </details>
        <a class="btn btn-secondary align-self-start mt-3" href="{{ $backUrl }}">{{ $labels['exit'] }}</a>
    </section>
@endsection
