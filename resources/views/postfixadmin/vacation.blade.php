{{-- Derived from Postfix Admin templates/vacation.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/vacation.css') }}">
@endpush

@section('content')
    <div class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pUsersVacation_welcome'] }}</h1>
        <div class="card-body">
            @if (!$mailboxPortal)<p>{{ $labels['pLogin_username'] }}: <em>{{ $target }}</em></p>@endif
            @if ($notice)<p class="alert alert-info">{{ $notice }}</p>@endif
            @foreach ($messages as $message)
                <p class="alert alert-danger" role="alert">{{ $message }}</p>
            @endforeach
            <form id="vacation-form" method="post" action="{{ $actionUrl }}">
                @csrf
                @foreach ([
                    ['fActiveFrom', 'pUsersVacation_activefrom', $from],
                    ['fActiveUntil', 'pUsersVacation_activeuntil', $until],
                ] as [$field, $label, $date])
                    <div class="mb-3">
                        <label for="{{ $field }}">{{ $labels[$label] }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" type="datetime-local" value="{{ $date->format('Y-m-d\TH:i') }}" class="form-control" required>
                    </div>
                @endforeach
                <div class="mb-3">
                    <label for="fInterval_Time">{{ $labels['pVacation_reply_type'] }}</label>
                    <select id="fInterval_Time" name="fInterval_Time" class="form-select">
                        @foreach ($form['options'] as $value => $label)
                            <option value="{{ $value }}" @selected($form['selection'] === (string) $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <div class="vacation-custom mt-2">
                        <label for="fIntervalAmount">{{ $labels['pVacation_reply_delay_time'] }}</label>
                        <div class="input-group">
                            <input class="form-control" type="text" inputmode="numeric" id="fIntervalAmount" name="fIntervalAmount" value="{{ $form['amount'] }}">
                            <select class="form-select" name="fIntervalUnit" aria-label="{{ $labels['pVacation_reply_delay_time'] }}">
                                <option value="hours" @selected($form['unit'] === 'hours')>{{ $labels['reply_hours'] }}</option>
                                <option value="days" @selected($form['unit'] === 'days')>{{ $labels['reply_days'] }}</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="fSubject">{{ $labels['subject'] }}</label>
                    <input id="fSubject" name="fSubject" value="{{ $subject }}" class="form-control">
                </div>
                <div class="mb-3">
                    <label for="fBody">{{ $labels['message'] }}</label>
                    <textarea id="fBody" name="fBody" rows="10" class="form-control">{{ $body }}</textarea>
                </div>
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <a class="btn btn-secondary" href="{{ $returnUrl }}">{{ $labels['exit'] }}</a>
            <button form="vacation-form" class="btn btn-danger" type="submit" name="action" value="fBack" formnovalidate data-delete-confirm="{{ $labels['confirm'] }}">{{ $labels['pEdit_vacation_remove'] }}</button>
            <button form="vacation-form" class="btn btn-primary" type="submit" name="action" value="fChange">{{ $labels['pEdit_vacation_set'] }}</button>
        </div>
    </div>
@endsection
