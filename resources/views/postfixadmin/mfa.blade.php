{{-- Derived from Postfix Admin templates/login-mfa.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card col-12 col-sm-9 col-md-7 col-lg-5 col-xl-4 mx-auto">
        <h1 class="card-header h4 mb-0">{{ $labels['pTOTP_confirm'] }}</h1>
        <div class="card-body">
            @if (session("pfa.{$portal}_mfa_failed"))
                <p class="alert alert-danger" role="alert">{{ $labels['pTotp_failed'] }}</p>
            @endif
            <label for="fTOTP_code" class="form-label">{{ $labels['pTOTP_code_only'] }}</label>
            <div class="d-flex flex-wrap align-items-end gap-2">
                <form method="post" action="{{ route("postfixadmin.$portal.mfa") }}" class="d-grid gap-2 mw-100">
                    @csrf
                    <input id="fTOTP_code" name="fTOTP_code" class="form-control" size="10"
                           inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus>
                    <button type="submit" class="btn btn-primary">{{ $labels['MFA_submit'] }}</button>
                </form>
                <form method="post" action="{{ route("postfixadmin.$portal.logout") }}">
                    @csrf
                    <button type="submit" class="btn btn-secondary">{{ $labels['exit'] }}</button>
                </form>
            </div>
        </div>
    </div>
@endsection
