{{-- Derived from Postfix Admin templates/broadcast-status.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['broadcast_status_title'] }} #{{ $job['id'] }}</h1>
        <div class="card-body">
            <p class="text-body-secondary">
                {{ $labels['broadcast_worker_note_1'] }}<br>
                {{ $labels['broadcast_worker_note_2'] }}<br>
                {{ $labels['broadcast_worker_note_3'] }}
            </p>
            <dl class="row">
                <dt class="col-sm-3">{{ $labels['subject'] }}</dt>
                <dd class="col-sm-9">{{ $job['subject'] }}</dd>
                <dt class="col-sm-3">{{ $labels['broadcast_job_status'] }}</dt>
                <dd class="col-sm-9">{{ $job['status_label'] }}</dd>
                <dt class="col-sm-3">{{ $labels['broadcast_domains'] }}</dt>
                <dd class="col-sm-9">{{ implode(', ', $domains) }}</dd>
                <dt class="col-sm-3">{{ $labels['broadcast_progress'] }}</dt>
                <dd class="col-sm-9">
                    @foreach (['sent', 'failed', 'cancelled', 'unknown', 'total'] as $count)
                        {{ $labels['broadcast_'.$count] }}: <span id="broadcast-{{ $count }}">{{ $count === 'unknown' ? $unknown : $job[$count.'_count'] }}</span>@unless($loop->last) / @endunless
                    @endforeach
                </dd>
            </dl>
            @if ($unknown)
                <p class="alert alert-warning">{{ $labels['broadcast_unknown_note'] }}</p>
            @endif
        </div>
        <div class="card-footer d-flex flex-wrap gap-2 justify-content-end">
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.broadcast') }}">{{ $labels['broadcast_back'] }}</a>
            @if ($job['status'] !== 'cancelling' && in_array($job['status'], $activeStatuses, true))
                <form method="post" action="{{ route('postfixadmin.admin.broadcast.status') }}">
                    @csrf
                    <input type="hidden" name="job_id" value="{{ $job['id'] }}">
                    <button class="btn btn-warning" type="submit" name="action" value="cancel">{{ $labels['cancel'] }}</button>
                </form>
            @elseif (!$unknown && !in_array($job['status'], $activeStatuses, true))
                <form method="post" action="{{ route('postfixadmin.admin.broadcast.status') }}">
                    @csrf
                    <input type="hidden" name="job_id" value="{{ $job['id'] }}">
                    <button class="btn btn-outline-danger" type="submit" name="action" value="reset" data-delete-confirm="{{ $labels['confirm'] }}">{{ $labels['broadcast_reset'] }}</button>
                </form>
            @endif
        </div>
    </section>

    @if (in_array($job['status'], $activeStatuses, true))
        <p id="broadcast-process-error" class="alert alert-danger d-none mt-3" role="alert">{{ $labels['broadcast_process_error'] }}</p>
        <form id="broadcast-process-form" method="post" action="{{ route('postfixadmin.admin.broadcast.status') }}" class="mt-3">
            @csrf
            <input type="hidden" name="action" value="process">
            <input type="hidden" name="job_id" value="{{ $job['id'] }}">
            <button class="btn btn-primary" type="submit">{{ $labels['broadcast_continue'] }}</button>
        </form>
        <script src="{{ asset('js/broadcast-status.js') }}" defer></script>
    @endif

    @if ($unknownRecipients)
        <section class="card card-body mt-3">
            <h2 class="h5">{{ $labels['broadcast_unknown'] }}</h2>
            <p class="alert alert-warning">{{ $labels['broadcast_unknown_warning'] }}</p>
            <table class="table">
                <tbody>
                    @foreach ($unknownRecipients as $recipient)
                        <tr>
                            <td>{{ $recipient['recipient'] }}</td>
                            <td>{{ $recipient['smtp_response'] }}</td>
                            <td>
                                <form method="post" action="{{ route('postfixadmin.admin.broadcast.status') }}">
                                    @csrf
                                    <input type="hidden" name="job_id" value="{{ $job['id'] }}">
                                    <input type="hidden" name="recipient_id" value="{{ $recipient['id'] }}">
                                    <button class="btn btn-outline-warning" type="submit" name="action" value="retry">{{ $labels['broadcast_retry'] }}</button>
                                    <button class="btn btn-outline-danger" type="submit" name="action" value="discard" data-delete-confirm="{{ $labels['confirm'] }}">{{ $labels['broadcast_discard'] }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <section class="card mt-4">
        <h2 class="card-header h4 mb-0">{{ $labels['broadcast_report'] }}</h2>
        <div class="card-body">
            <div class="table-responsive">
            <table class="table">
                <thead><tr><th scope="col">{{ $labels['pSendmail_to'] }}</th><th scope="col">{{ $labels['broadcast_job_status'] }}</th><th scope="col">{{ $labels['broadcast_response'] }}</th></tr></thead>
                <tbody>
                    @foreach ($recipients as $recipient)
                        <tr>
                            <td>{{ $recipient['recipient'] }}</td>
                            <td>{{ $recipient['status_label'] }}</td>
                            <td>{{ $recipient['error'] ?: $recipient['smtp_response'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
                </div>
        @if (count($pages) > 1)
            <nav aria-label="{{ $labels['pViewlog_pagination'] }}">
                <ul class="pagination flex-wrap">
                    @foreach ($pages as $number)
                        <li class="page-item @if ($page === $number) active @endif">
                            @if ($number === null)
                                <span class="page-link">&hellip;</span>
                            @elseif ($number === $page)
                                <span class="page-link" aria-current="page">{{ $number }}</span>
                            @else
                                <a class="page-link" href="{{ route('postfixadmin.admin.broadcast.status', ['id' => $job['id'], 'page' => $number]) }}">{{ $number }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endif
        </div>
    </section>
@endsection
