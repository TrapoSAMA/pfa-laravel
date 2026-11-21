{{-- Derived from Postfix Admin templates/main.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        <h1 class="h2">{{ $labels['pMain_global_search'] }}</h1>
        <form method="get" action="{{ route('postfixadmin.admin.main') }}">
            <label for="q" class="visually-hidden">{{ $labels['pMain_global_search'] }}</label>
            <div class="input-group">
                <input id="q" name="q" class="form-control" value="{{ $query }}"
                       placeholder="{{ $labels['pMain_global_search_placeholder'] }}" autofocus required>
                <button class="btn btn-secondary" type="submit">{{ $labels['pMain_search_button'] }}</button>
            </div>
        </form>

        @foreach ($results as $group => $rows)
            @if ($rows !== [])
                <h2 class="h4 mt-3">{{ $labels[$group] }}</h2>
                <ul>
                    @foreach ($rows as $row)
                        <li>
                            @php
                                $target = match ($group) {
                                    'domain' => route('postfixadmin.admin.virtual', ['domain' => $row['label']]),
                                    'mailboxes' => route('postfixadmin.admin.edit', ['table' => 'mailbox', 'edit' => $row['label']]),
                                    'aliases' => route('postfixadmin.admin.edit', ['table' => 'alias', 'edit' => $row['label']]),
                                };
                            @endphp
                            <a href="{{ $target }}">{{ $row['label'] }}</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endforeach

        <section class="mt-3" aria-labelledby="dashboard-heading">
            <h2 id="dashboard-heading" class="h4">{{ $labels['pMain_dashboard'] }}</h2>
            <ul class="list-group">
                @foreach ($actions as [$target, $title, $description])
                    <li class="list-group-item">
                        <a href="{{ $target }}">{{ $labels[$title] }}</a>
                        @if ($description !== null)
                            <span class="d-block">{{ $labels[$description] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        <form class="mt-3" method="post" action="{{ route('postfixadmin.admin.logout') }}">
            @csrf
            <button class="btn btn-secondary" type="submit">{{ $labels['pMenu_logout'] }}</button>
        </form>
    </div>
@endsection
