{{-- Derived from Postfix Admin templates/backupwarning.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card card-body">
        <h1 class="h4">{{ $labels['pAdminMenu_backup'] }}</h1>
        <p class="alert alert-warning">This export includes PostfixAdmin tables and the broadcast queue. Review pending jobs before resuming delivery after a restore. Custom tables are excluded.</p>
        <p>Use the native database tools for a full backup. PostgreSQL exports require pg_dump on the web server.</p>
        <form method="post" action="{{ route('postfixadmin.admin.backup') }}">
            @csrf
            <button class="btn btn-primary" type="submit">Download database dump</button>
        </form>
    </section>
@endsection
