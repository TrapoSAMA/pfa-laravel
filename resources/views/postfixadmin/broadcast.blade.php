{{-- Derived from Postfix Admin templates/broadcast-message.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pBroadcast_title'] }}</h1>
        <div class="card-body">
            <p>{{ $labels['from'] }} {{ $sender }}</p>
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ $error }}</p>
            @endforeach
            <form id="broadcast-compose-form" method="post" action="{{ route('postfixadmin.admin.broadcast') }}">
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
                    @if ($busy !== [])
                        <p class="form-text mb-0">{{ $labels['broadcast_busy_domains'] }}: {{ implode(', ', $busy) }}</p>
                    @endif
                    @foreach (['broadcast_worker_note_1', 'broadcast_worker_note_2', 'broadcast_worker_note_3'] as $note)
                        <p class="form-text mb-0">{{ $labels[$note] }}</p>
                    @endforeach
                </div>
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <button form="broadcast-compose-form" class="btn btn-primary" type="submit" @disabled($available === [])>{{ $labels['broadcast_queue_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.main') }}">{{ $labels['cancel'] }}</a>
        </div>
    </section>
    @if ($jobs)
        <section class="card card-body mt-3">
            <h2 class="h5">{{ $labels['broadcast_jobs'] }}</h2>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr>
                        @foreach (['broadcast_job_id', 'subject', 'broadcast_job_status', 'broadcast_progress', 'broadcast_view'] as $label)
                            <th scope="col">{{ $labels[$label] }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($jobs as $job)
                            <tr>
                                <td>{{ $job['id'] }}</td>
                                <td>{{ $job['subject'] }}</td>
                                <td>{{ $job['status_label'] }}</td>
                                <td>
                                    {{ $labels['broadcast_sent'] }}: {{ $job['sent_count'] }} /
                                    {{ $labels['broadcast_failed'] }}: {{ $job['failed_count'] }} /
                                    {{ $labels['broadcast_cancelled'] }}: {{ $job['cancelled_count'] }} /
                                    {{ $labels['broadcast_total'] }}: {{ $job['total_count'] }}
                                </td>
                                <td>
                                    <a class="btn btn-sm btn-primary" href="{{ route('postfixadmin.admin.broadcast.status', ['id' => $job['id']]) }}">{{ $labels['broadcast_view'] }}</a>
                                    @if (in_array($job['status'], ['pending', 'running'], true))
                                        <form class="d-inline" method="post" action="{{ route('postfixadmin.admin.broadcast') }}">
                                            @csrf
                                            <input type="hidden" name="job_id" value="{{ $job['id'] }}">
                                            <button class="btn btn-sm btn-outline-warning" type="submit" name="action" value="cancel">{{ $labels['cancel'] }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="post" action="{{ route('postfixadmin.admin.broadcast') }}" class="mt-2">
                @csrf
                <button class="btn btn-outline-danger" type="submit" name="action" value="reset" data-delete-confirm="{{ $labels['confirm'] }}">{{ $labels['broadcast_reset'] }}</button>
            </form>
        </section>
    @endif
@endsection
