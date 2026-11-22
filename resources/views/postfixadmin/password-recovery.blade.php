{{-- Derived from Postfix Admin templates/password-recover.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pPassword_recovery_title'] }}</h1>
        <div class="card-body">
            <form id="password-recovery-form" method="post" action="{{ route("postfixadmin.$portal.password_recover") }}">
                @csrf
                <div class="mb-3">
                    <label for="fUsername">{{ $labels['pLogin_username'] }}</label>
                    <input class="form-control" id="fUsername" name="fUsername" type="email" autocomplete="username" required autofocus>
                </div>
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <button form="password-recovery-form" class="btn btn-primary" type="submit">{{ $labels['pPassword_recovery_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.login") }}">{{ $labels['cancel'] }}</a>
        </div>
    </div>
@endsection
