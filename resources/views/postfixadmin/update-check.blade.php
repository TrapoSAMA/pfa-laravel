{{-- Derived from Postfix Admin templates/update-check.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card mb-3">
        <h1 class="card-header h4 mb-0"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> {{ $labels['pUpdate_title'] }}</h1>
        <div class="card-body">
            <p><strong>{{ $labels['pUpdate_current_version'] }}</strong> {{ $currentVersion }}</p>
        </div>
    </div>
    <section class="card">
        <h2 class="card-header h5 mb-0"><i class="bi bi-journal-text" aria-hidden="true"></i> {{ $labels['pUpdate_changelog'] }}</h2>
        <div class="card-body">
            @if ($changes !== null)
                {!! $changes !!}
            @else
                <p class="mb-0">{{ $labels['pUpdate_changelog_unavailable'] }}</p>
            @endif
        </div>
    </section>
@endsection
