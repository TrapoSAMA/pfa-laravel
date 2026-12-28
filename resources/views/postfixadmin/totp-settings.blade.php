{{-- Derived from Postfix Admin templates/totp.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pTOTP_welcome'] }}</h1>
        <div class="card-body">
            <p>{{ $labels['pLogin_username'] }} {{ $username }}</p>
            @if ($enabled)<p class="alert alert-success">{{ $labels['pTOTP_enabled'] }}</p>@endif
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ $error }}</p>
            @endforeach

            @if ($enabled)
                <details @if ($errors) open @endif>
                    <summary class="btn btn-outline-primary">{{ $labels['pTOTP_restart'] }}</summary>
            @endif
                <form id="totp-settings-form" method="post" action="{{ $actionUrl }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="enrollment" value="{{ $challenge }}">
                    <label for="fPassword_current">{{ $labels['pPassword_password_current'] }}</label>
                    <input class="form-control mb-3" id="fPassword_current" type="password" name="fPassword_current" autocomplete="current-password" required>
                    @if ($enabled)
                        <label for="fTOTP_current">{{ $labels['pTOTP_current_code'] }}</label>
                        <input class="form-control mb-3" id="fTOTP_current" name="fTOTP_current" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required>
                    @endif
                    <div class="mb-3">
                        <p>{{ $labels['pTOTP_secret'] }}</p>
                        <img src="data:image/png;base64,{{ $qr }}" alt="">
                        <code>{{ $secret }}</code>
                    </div>
                    <label for="fTOTP_code">{{ $labels['pTOTP_new_code'] }}</label>
                    <input class="form-control" id="fTOTP_code" name="fTOTP_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}">
                    <p class="form-text">{{ $labels['pTOTP_code_text'] }}</p>
                    @if ($enabled)
                        <button class="btn btn-primary" type="submit" name="action" value="enable">{{ $labels['change_TOTP'] }}</button>
                        <button class="btn btn-outline-danger" type="submit" name="action" value="disable">{{ $labels['disable'] ?? 'Disable MFA' }}</button>
                    @endif
                </form>
            @if ($enabled)
                </details>
            @endif
        </div>
        @if (!$enabled || request()->routeIs('postfixadmin.mailbox.totp'))
            <div class="card-footer d-flex justify-content-end gap-2">
                @if (request()->routeIs('postfixadmin.mailbox.totp'))
                    <a class="btn btn-secondary" href="{{ $backUrl }}">{{ $labels['exit'] }}</a>
                @endif
                @unless ($enabled)
                    <button form="totp-settings-form" class="btn btn-primary btn-lg" type="submit" name="action" value="enable">{{ $labels['change_TOTP'] }}</button>
                @endunless
            </div>
        @endif
    </section>
@endsection
