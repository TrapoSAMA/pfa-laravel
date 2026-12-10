{{-- Derived from Postfix Admin templates/password-change.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card col-12 col-sm-10 col-md-8 col-lg-6 col-xl-5 mx-auto">
        <h1 class="card-header h4 mb-0">{{ $labels['pPassword_welcome'] }}</h1>
        <div class="card-body">
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ $error }}</p>
            @endforeach
            <form id="password-change-form" method="post" action="{{ route("postfixadmin.$portal.password_change") }}">
                @csrf
                <div class="mb-3">
                    <label for="fUsername">{{ $labels['pLogin_username'] }}</label>
                    <input class="form-control" id="fUsername" name="fUsername" autocomplete="username" value="{{ $username }}" required>
                </div>
                <div class="mb-3">
                    <label for="fCode">{{ $labels['pPassword_password_code'] }}</label>
                    <input class="form-control" id="fCode" name="fCode" value="{{ $code }}" required>
                </div>
                @foreach (['fPassword' => 'pPassword_password', 'fPassword2' => 'pPassword_password2'] as $field => $label)
                    <div class="mb-3">
                        <label for="{{ $field }}">{{ $labels[$label] }}</label>
                        <input class="form-control" id="{{ $field }}" name="{{ $field }}" type="password" autocomplete="new-password" required>
                    </div>
                @endforeach
                @if ($showTotp)
                    <div class="mb-3">
                        <label for="fTOTP_code">{{ $labels['pTOTP_code_only'] }}</label>
                        <input class="form-control" id="fTOTP_code" name="fTOTP_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
                    </div>
                @endif
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <button form="password-change-form" class="btn btn-primary" type="submit">{{ $labels['change_password'] }}</button>
            <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.login") }}">{{ $labels['cancel'] }}</a>
        </div>
    </div>
@endsection
