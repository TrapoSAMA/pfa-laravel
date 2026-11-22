{{-- Derived from Postfix Admin templates/update-check.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card mb-3">
        <h1 class="card-header h4 mb-0"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> {{ $labels['pUpdate_title'] }}</h1>
        <div class="card-body">
            <p><strong>{{ $labels['pUpdate_current_version'] }}</strong> {{ $currentVersion }}</p>
            <a class="btn btn-secondary" href="{{ $releasesUrl }}">
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['pUpdate_check_releases'] }}
            </a>
        </div>
    </div>
@endsection
