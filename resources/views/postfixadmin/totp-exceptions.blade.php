{{-- Derived from Postfix Admin templates/totp-exceptions.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pTotp_exceptions_welcome'] }}</h1>
        <div class="card-body">
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ $error }}</p>
            @endforeach
            <form id="totp-exceptions-form" method="post" action="{{ route($route) }}">
                @csrf
                @foreach ([
                    'fPassword_current' => 'pPassword_password_current',
                    'fUser' => 'pTotp_exceptions_user',
                    'fIp' => 'pTotp_exceptions_address',
                    'fDesc' => 'pTotp_exceptions_description',
                ] as $field => $label)
                    @continue($portal === 'mailbox' && $field === 'fUser')
                    <div class="mb-3">
                        <label for="{{ $field }}">{{ $labels[$label] }}</label>
                        <input class="form-control" id="{{ $field }}" name="{{ $field }}"
                               @if ($field === 'fPassword_current') type="password" autocomplete="current-password" @endif
                               @if ($field !== 'fUser') required @endif>
                    </div>
                @endforeach
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <a class="btn btn-secondary" href="{{ route("postfixadmin.$portal.main") }}">{{ $labels['exit'] }}</a>
            <button form="totp-exceptions-form" class="btn btn-primary" type="submit" name="action" value="add">{{ $labels['pTotp_exceptions_add'] }}</button>
        </div>
    </section>
    <section class="card mt-3">
        <h2 class="card-header h5 mb-0">{{ $labels['pTotp_exceptions_list'] }}</h2>
        <div class="card-body table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        @foreach (['pOverview_mailbox_username', 'pTotp_exceptions_address', 'pTotp_exceptions_description', 'pTotp_exceptions_revoke'] as $label)
                            <th scope="col">{{ $labels[$label] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($exceptions as $exception)
                        <tr>
                            <td>{{ $exception['username'] }}</td>
                            <td>{{ $exception['ip'] }}</td>
                            <td>{{ $exception['description'] }}</td>
                            <td>
                                @if ($exception['can_revoke'])
                                    <form method="post" action="{{ route($route) }}">
                                        @csrf
                                        <input type="hidden" name="fId" value="{{ $exception['id'] }}">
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
