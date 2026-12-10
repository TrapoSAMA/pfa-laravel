{{-- Derived from Postfix Admin templates/password-recover.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card col-12 col-sm-9 col-md-7 col-lg-5 col-xl-4 mx-auto">
        <h1 class="card-header h4 mb-0">{{ $labels['pPassword_recovery_title'] }}</h1>
        <div class="card-body">
            <form id="password-recovery-form" method="post" action="{{ route("postfixadmin.$portal.password_recover") }}">
                @csrf
                <label for="fUsername" class="form-label">{{ $labels['pLogin_username'] }}</label>
                <input class="form-control" id="fUsername" name="fUsername" type="email" autocomplete="username" required autofocus>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button class="btn btn-primary" type="submit">{{ $labels['pPassword_recovery_button'] }}</button>
                    <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.login") }}">{{ $labels['cancel'] }}</a>
                </div>
            </form>
        </div>
    </div>
@endsection
