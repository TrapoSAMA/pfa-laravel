{{-- Derived from Postfix Admin templates/update-check.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card mb-3">
        <h1 class="card-header h4 mb-0"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> {{ $labels['pUpdate_title'] }}</h1>
        <div class="card-body">
        <p><strong>{{ $labels['pUpdate_current_version'] }}</strong> {{ $currentVersion }}</p>
        @if ($releases === null)
            <p class="alert alert-warning">{{ $labels['pUpdate_network_error'] }}</p>
            <a class="btn btn-secondary align-self-start" href="{{ $releasesUrl }}"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['pUpdate_check_releases'] }}</a>
        @elseif ($releases === [])
            <p class="alert alert-success"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ $labels['pUpdate_up_to_date'] }}</p>
        @else
            <p class="alert alert-info"><i class="bi bi-info-circle" aria-hidden="true"></i> {{ $labels['pUpdate_available'] }} <strong>{{ $releases[0]['version'] }}</strong></p>
            <a class="btn btn-primary align-self-start" href="{{ $releases[0]['url'] }}"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['pUpdate_view_release'] }}</a>
        @endif
        </div>
    </div>

    @if ($releases)
        <section class="card">
            <h2 class="card-header h5 mb-0"><i class="bi bi-journal-text" aria-hidden="true"></i> {{ $labels['pUpdate_changelog'] }}</h2>
            <div class="card-body">
            @foreach ($releases as $release)
                <article class="border-top pt-3">
                    <h3 class="h6">
                        <a href="{{ $release['url'] }}">{{ $release['version'] }}</a>
                        <small>{{ $release['date'] }}</small>
                    </h3>
                    @if ($release['body'] !== '')
                        <pre class="text-wrap text-break ps-3 border-start">{{ $release['body'] }}</pre>
                    @endif
                </article>
            @endforeach
            </div>
        </section>
    @endif
@endsection
