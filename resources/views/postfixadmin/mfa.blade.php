{{-- Derived from Postfix Admin templates/login-mfa.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card col-12 col-sm-9 col-md-7 col-lg-5 col-xl-4 mx-auto">
        <h1 class="card-header h4 mb-0">{{ $labels['pTOTP_confirm'] }}</h1>
        <div class="card-body">
            @if (session("pfa.{$portal}_mfa_failed"))
                <p class="alert alert-danger" role="alert">{{ $labels['pTotp_failed'] }}</p>
            @endif
            <form id="pfa-mfa-confirm" method="post" action="{{ route("postfixadmin.$portal.mfa") }}">
                @csrf
                <label for="fTOTP_code" class="form-label">{{ $labels['pTOTP_code_only'] }}</label>
                <input id="fTOTP_code" name="fTOTP_code" class="form-control w-auto mw-100" size="10"
                       inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus>
            </form>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="submit" form="pfa-mfa-confirm" class="btn btn-primary">{{ $labels['MFA_submit'] }}</button>
                <form method="post" action="{{ route("postfixadmin.$portal.logout") }}">
                    @csrf
                    <button type="submit" class="btn btn-secondary">{{ $labels['exit'] }}</button>
                </form>
            </div>
        </div>
    </div>
@endsection
