{{-- Derived from Postfix Admin templates/password-recover.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        <h1 class="h4">{{ $labels['pPassword_recovery_title'] }}</h1>
        <form method="post" action="{{ route("postfixadmin.$portal.password_recover") }}">
            @csrf
            <div class="mb-3">
                <label for="fUsername">{{ $labels['pLogin_username'] }}</label>
                <input class="form-control" id="fUsername" name="fUsername" type="email" autocomplete="username" required autofocus>
            </div>
            <button class="btn btn-primary" type="submit">{{ $labels['pPassword_recovery_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.login") }}">{{ $labels['cancel'] }}</a>
        </form>
    </div>
@endsection
