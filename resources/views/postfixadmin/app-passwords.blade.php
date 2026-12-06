{{-- Derived from Postfix Admin templates/app-passwords.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pApp_passwords_welcome'] }}</h1>
        <div class="card-body">
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ $error }}</p>
            @endforeach
            <form id="app-passwords-form" method="post" action="{{ route($route) }}">
                @csrf
                <div class="mb-3">
                    <label for="fPassword_current">{{ $labels['pPassword_password_current'] }}</label>
                    <input class="form-control" id="fPassword_current" name="fPassword_current" type="password" autocomplete="current-password" required>
                </div>
                <div class="mb-3">
                    <label for="fAppDesc">{{ $labels['pTotp_exceptions_description'] }}</label>
                    <input class="form-control" id="fAppDesc" name="fAppDesc" required>
                </div>
                <div class="mb-3">
                    <label for="fAppPass">{{ $labels['password'] }}</label>
                    <input class="form-control" id="fAppPass" name="fAppPass" autocomplete="new-password" required>
                    <button class="btn btn-sm btn-outline-secondary mt-2" id="app-password-generate" type="button" hidden>{{ $labels['generate'] }}</button>
                    <button class="btn btn-sm btn-outline-secondary mt-2" id="app-password-copy" type="button" hidden>{{ $labels['copy'] }}</button>
                </div>
            </form>
            <script src="{{ asset('js/app-password.js') }}" defer></script>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.main") }}">{{ $labels['exit'] }}</a>
            <button form="app-passwords-form" class="btn btn-primary" type="submit" name="action" value="add">{{ $labels['pApp_passwords_add'] }}</button>
        </div>
    </section>

    <section class="card mt-3">
        <h2 class="card-header h5 mb-0">{{ $labels['pApp_passwords_list'] }}</h2>
        <div class="card-body table-responsive">
            <table class="table">
                <thead><tr>
                    <th scope="col">{{ $labels['pOverview_mailbox_username'] }}</th>
                    <th scope="col">{{ $labels['pTotp_exceptions_description'] }}</th>
                    <th scope="col">{{ $labels['pTotp_exceptions_revoke'] }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($passwords as $password)
                        <tr>
                            <td>{{ $password['username'] }}</td>
                            <td>{{ $password['description'] }}</td>
                            <td>
                                @if ($password['username'] === $username)
                                    <form method="post" action="{{ route($route) }}">
                                        @csrf
                                        <input type="hidden" name="fAppId" value="{{ $password['id'] }}">
                                        <button class="btn btn-outline-danger" type="submit" name="action" value="revoke" data-delete-confirm="{{ $labels['confirm'] }}">{{ $labels['pTotp_exceptions_revoke'] }}</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
