{{-- Derived from Postfix Admin templates/sendmail.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card">
        <h1 class="card-header h4 mb-0">{{ $labels['pSendmail_welcome'] }}</h1>
        <div class="card-body">
            <p>{{ $labels['from'] }}: <em>{{ $from }}</em></p>
            @foreach ($errors as $error)
                <p class="alert alert-danger" role="alert">{{ html_entity_decode($error) }}</p>
            @endforeach
            <form id="sendmail-form" method="post" action="{{ route('postfixadmin.admin.sendmail') }}">
                @csrf
                <div class="mb-3">
                    <label for="fTo">{{ $labels['pSendmail_to'] }}</label>
                    <input class="form-control" id="fTo" name="fTo" type="email" value="{{ $to }}" required>
                </div>
                <div class="mb-3">
                    <label for="fSubject">{{ $labels['subject'] }}</label>
                    <input class="form-control" id="fSubject" name="fSubject" value="{{ $subject }}">
                </div>
                <div class="mb-3">
                    <label for="fBody">{{ $labels['pSendmail_body'] }}</label>
                    <textarea class="form-control" id="fBody" name="fBody" rows="10">{{ $body }}</textarea>
                </div>
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
            <button form="sendmail-form" type="submit" class="btn btn-primary"><i class="ti ti-send" aria-hidden="true"></i> {{ $labels['pSendmail_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.main') }}">{{ $labels['cancel'] }}</a>
        </div>
    </div>
@endsection
