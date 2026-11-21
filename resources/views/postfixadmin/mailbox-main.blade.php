{{-- Derived from Postfix Admin templates/users_main.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card card-body">
        @if (session('pfa.mailbox_notice'))
            <p class="alert alert-success" role="status">{{ session('pfa.mailbox_notice') }}</p>
        @endif
        <ul class="list-group">
            @foreach ($actions as [$target, $title, $description])
                <li class="list-group-item">
                    <a href="{{ $target }}">{{ $labels[$title] }}</a>
                    <span class="d-block">{{ $labels[$description] }}</span>
                </li>
            @endforeach
        </ul>
        <form class="mt-3" method="post" action="{{ route('postfixadmin.mailbox.logout') }}">
            @csrf
            <button class="btn btn-secondary" type="submit">{{ $labels['pMenu_logout'] }}</button>
        </form>
    </div>
@endsection
