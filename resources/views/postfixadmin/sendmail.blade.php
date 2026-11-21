{{-- Derived from Postfix Admin templates/sendmail.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        <h1 class="h4">{{ $labels['pSendmail_welcome'] }}</h1>
        <p>{{ $labels['from'] }} {{ $from }}</p>
        @foreach ($errors as $error)
            <p class="alert alert-danger" role="alert">{{ html_entity_decode($error) }}</p>
        @endforeach
        <form method="post" action="{{ route('postfixadmin.admin.sendmail') }}">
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
            <button type="submit" class="btn btn-primary">{{ $labels['pSendmail_button'] }}</button>
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.main') }}">{{ $labels['cancel'] }}</a>
        </form>
    </div>
@endsection
