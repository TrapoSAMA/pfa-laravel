{{-- Derived from Postfix Admin templates/users_main.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        @if (session('pfa.mailbox_notice'))
            <p class="alert alert-success" role="status">{{ session('pfa.mailbox_notice') }}</p>
        @endif
        @include('postfixadmin.dashboard-actions', ['logoutRoute' => 'postfixadmin.mailbox.logout', 'logoutDescription' => 'pMain_logout'])
    </div>
@endsection
