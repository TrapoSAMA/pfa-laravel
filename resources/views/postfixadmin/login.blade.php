{{-- Derived from Postfix Admin templates/login.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div id="login" class="container">
        <div class="card card-body">
            <h1 class="h2">{{ $labels[$portal === 'admin' ? 'pLogin_welcome' : 'pUsersLogin_welcome'] }}</h1>
            @if (session("pfa.{$portal}_login_failed"))
                <p class="alert alert-danger" role="alert">{{ $labels['pLogin_failed'] }}</p>
            @endif

            <form name="frmLogin" method="post" action="{{ route("postfixadmin.$portal.login") }}" class="form-signin">
                @csrf
                <div class="mb-3">
                    <label for="fUsername">{{ $labels['pLogin_username'] }}:</label>
                    <input class="form-control" type="text" name="fUsername" id="fUsername" autocomplete="username" required autofocus>
                </div>
                <div class="mb-3">
                    <label for="fPassword">{{ $labels['password'] }}:</label>
                    <input class="form-control" type="password" name="fPassword" id="fPassword" autocomplete="current-password" required>
                </div>
                <div class="mb-3">
                    <label for="lang">{{ $labels['pLogin_language'] }}:</label>
                    <select name="lang" id="lang" class="mw-100">
                        @foreach ($languages as $code => $name)
                            <option value="{{ $code }}" @selected($code === $language)>{{ html_entity_decode($name, ENT_QUOTES, 'UTF-8') }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="text-center">
                    <button class="btn btn-primary btn-lg" type="submit"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> {{ $labels['pLogin_button'] }}</button>
                </div>
            </form>

            @if ($recoveryEnabled)
                <a class="btn btn-secondary mt-3 d-block mx-auto w-50" href="{{ route("postfixadmin.$portal.password_recover") }}"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> {{ $labels['pUsersLogin_password_recover'] }}</a>
            @endif

            @if ($portal === 'admin')
                <div class="text-center p-3">
                    <a href="{{ url('/users/') }}">{{ $labels['pLogin_login_users'] }}</a>
                </div>
            @endif
        </div>
    </div>
@endsection
