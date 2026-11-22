{{-- Derived from Postfix Admin templates/login-mfa.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pTOTP_confirm'] }}</h1>
        <div class="card-body">
            @if (session("pfa.{$portal}_mfa_failed"))
                <p class="alert alert-danger" role="alert">{{ $labels['pTotp_failed'] }}</p>
            @endif
            <form method="post" action="{{ route("postfixadmin.$portal.mfa") }}">
                @csrf
                <div class="mb-3">
                    <label for="fTOTP_code">{{ $labels['pTOTP_code_only'] }}</label>
                    <input id="fTOTP_code" name="fTOTP_code" class="form-control" inputmode="numeric"
                           autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus>
                </div>
                <button type="submit" class="btn btn-primary">{{ $labels['MFA_submit'] }}</button>
            </form>
            <form method="post" action="{{ route("postfixadmin.$portal.logout") }}" class="mt-3">
                @csrf
                <button type="submit" class="btn btn-secondary">{{ $labels['exit'] }}</button>
            </form>
        </div>
    </div>
@endsection
