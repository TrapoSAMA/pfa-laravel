{{-- Derived from Postfix Admin templates/update-check.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body mb-3">
        <h1 class="h4">{{ $labels['pUpdate_title'] }}</h1>
        <p><strong>{{ $labels['pUpdate_current_version'] }}</strong> {{ $currentVersion }}</p>
        @if ($releases === null)
            <p class="alert alert-warning">{{ $labels['pUpdate_network_error'] }}</p>
            <a href="{{ $releasesUrl }}">{{ $labels['pUpdate_check_releases'] }}</a>
        @elseif ($releases === [])
            <p class="alert alert-success">{{ $labels['pUpdate_up_to_date'] }}</p>
        @else
            <p class="alert alert-info">{{ $labels['pUpdate_available'] }} <strong>{{ $releases[0]['version'] }}</strong></p>
            <a href="{{ $releases[0]['url'] }}">{{ $labels['pUpdate_view_release'] }}</a>
        @endif
    </div>

    @if ($releases)
        <section class="card card-body">
            <h2 class="h5">{{ $labels['pUpdate_changelog'] }}</h2>
            @foreach ($releases as $release)
                <article class="border-top pt-3">
                    <h3 class="h6">
                        <a href="{{ $release['url'] }}">{{ $release['version'] }}</a>
                        <small>{{ $release['date'] }}</small>
                    </h3>
                    @if ($release['body'] !== '')
                        <p class="text-break font-monospace">{!! nl2br(e($release['body'])) !!}</p>
                    @endif
                </article>
            @endforeach
        </section>
    @endif
@endsection
