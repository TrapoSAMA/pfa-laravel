{{-- Derived from Postfix Admin templates/password.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        <h1 class="h4">{{ $labels['pPassword_welcome'] }}</h1>
        <p>{{ $labels['pLogin_username'] }} {{ $username }}</p>
        @if ($messages !== [])
            <ul class="alert alert-danger" role="alert">
                @foreach ($messages as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        <form method="post" action="{{ route('postfixadmin.mailbox.password') }}">
            @csrf
            @foreach ([
                ['fPassword_current', 'pPassword_password_current', 'current-password'],
                ['fPassword', 'pPassword_password', 'new-password'],
                ['fPassword2', 'pPassword_password2', 'new-password'],
            ] as [$field, $label, $autocomplete])
                <div class="mb-3">
                    <label for="{{ $field }}">{{ $labels[$label] }}</label>
                    <input class="form-control" type="password" id="{{ $field }}" name="{{ $field }}"
                           autocomplete="{{ $autocomplete }}" required>
                </div>
            @endforeach
            <a class="btn btn-secondary" href="{{ route('postfixadmin.mailbox.main') }}">{{ $labels['exit'] }}</a>
            <button class="btn btn-primary" type="submit">{{ $labels['change_password'] }}</button>
        </form>
    </div>
@endsection
