{{-- Derived from Postfix Admin templates/backupwarning.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card card-body">
        <h1 class="h4">{{ $labels['pAdminMenu_backup'] }}</h1>
        @if ($supported)
            <p class="alert alert-warning">The Postfix Admin backup module may omit database tables. Verify a restore before relying on a backup.</p>
            <p>The native MySQL or MariaDB backup tool can back up the full database.</p>
            <form method="post" action="{{ route('postfixadmin.admin.backup') }}">
                @csrf
                <button class="btn btn-primary" type="submit">Download database dump</button>
            </form>
        @else
            <p class="alert alert-warning">Backup is unavailable for this database engine.</p>
        @endif
    </section>
@endsection
