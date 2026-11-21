{{-- Derived from Postfix Admin templates/broadcast-message.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        <h1 class="h4">{{ $labels['pBroadcast_title'] }}</h1>
        <p>{{ $labels['from'] }} {{ $sender }}</p>
        @foreach ($errors as $error)
            <p class="alert alert-danger" role="alert">{{ $error }}</p>
        @endforeach
        <form method="post" action="{{ route('postfixadmin.admin.broadcast') }}">
            @csrf
            <input type="hidden" name="action" value="create">
            <div class="mb-3">
                <label for="name">{{ $labels['pBroadcast_name'] }}</label>
                <input class="form-control" id="name" name="name" value="{{ $name }}" required>
            </div>
            <div class="mb-3">
                <label for="subject">{{ $labels['subject'] }}</label>
                <input class="form-control" id="subject" name="subject" value="{{ $subject }}" required>
            </div>
            <div class="mb-3">
                <label for="message">{{ $labels['message'] }}</label>
                <textarea class="form-control" id="message" name="message" rows="6" required>{{ $message }}</textarea>
            </div>
            <label for="mailboxes_only">
                <input type="checkbox" id="mailboxes_only" name="mailboxes_only" value="1">
                {{ $labels['broadcast_mailboxes_only'] }}
            </label>
            <div class="mb-3">
                <label for="domains">{{ $labels['broadcast_to_domains'] }}</label>
                <select id="domains" name="domains[]" class="form-select" multiple required>
                    @foreach ($domains as $domain)
                        <option value="{{ $domain }}" @disabled(in_array($domain, $busy, true)) @selected(in_array($domain, $available, true))>
                            {{ $domain }}@if (in_array($domain, $busy, true)) ({{ $labels['broadcast_domain_busy'] }})@endif
                        </option>
                    @endforeach
                </select>
                @foreach (['broadcast_worker_note_1', 'broadcast_worker_note_2', 'broadcast_worker_note_3'] as $note)
                    <p class="form-text mb-0">{{ $labels[$note] }}</p>
                @endforeach
            </div>
            <button class="btn btn-primary" type="submit" @disabled($available === [])>{{ $labels['broadcast_queue_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.main') }}">{{ $labels['cancel'] }}</a>
        </form>
    </div>
    @if ($jobs)
        <section class="card card-body mt-3">
            <h2 class="h5">{{ $labels['broadcast_jobs'] }}</h2>
            <ul class="list-group">
                @foreach ($jobs as $job)
                    <li class="list-group-item">
                        <a href="{{ route('postfixadmin.admin.broadcast.status', ['id' => $job['id']]) }}">#{{ $job['id'] }} {{ $job['subject'] }}</a>
                        <span>{{ $job['status_label'] }} · {{ $job['sent_count'] }} / {{ $job['total_count'] }}</span>
                        @if (in_array($job['status'], ['pending', 'running'], true))
                            <form class="d-inline" method="post" action="{{ route('postfixadmin.admin.broadcast') }}">
                                @csrf
                                <input type="hidden" name="job_id" value="{{ $job['id'] }}">
                                <button class="btn btn-sm btn-outline-warning" type="submit" name="action" value="cancel">{{ $labels['cancel'] }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <form method="post" action="{{ route('postfixadmin.admin.broadcast') }}" class="mt-2">
                @csrf
                <button class="btn btn-outline-danger" type="submit" name="action" value="reset">{{ $labels['broadcast_reset'] }}</button>
            </form>
        </section>
    @endif
@endsection
