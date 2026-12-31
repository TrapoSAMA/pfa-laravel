@extends('postfixadmin.layout')

@section('content')
    <form class="card mx-auto" method="post" action="{{ route('postfixadmin.admin.delete') }}" data-mailbox-removal data-keep="{{ $labels['route_keep'] }}">
        @csrf
        <input type="hidden" name="table" value="mailbox">
        <input type="hidden" name="delete" value="{{ $id }}">
        <input type="hidden" name="revision" value="{{ $preview['revision'] }}">
        <div class="card-header">
            <h1 class="card-title text-break">{{ \Illuminate\Support\Str::ucfirst($labels['del']) }} · {{ $id }}</h1>
        </div>
        @if ($preview['routes'])
            <div class="list-group list-group-flush">
                <label class="list-group-item d-flex align-items-center gap-2">
                    <input class="form-check-input m-0" type="checkbox" checked data-select-routes>
                    {{ $labels['all'] }}
                </label>
                @foreach ($preview['routes'] as $source => $route)
                    <label class="list-group-item d-flex flex-wrap align-items-center gap-2">
                        <input class="form-check-input m-0" type="checkbox" name="selected[]" value="{{ $source }}"
                               @checked($route['permitted']) @disabled(!$route['permitted'])>
                        <span class="text-break">{{ $source }}</span>
                        @if ($route['forwarding'])
                            <span class="badge text-bg-secondary">{{ $labels[$route['local_copy'] ? 'pEdit_alias_forward_and_store' : 'To_Forward_Only'] }}</span>
                        @endif
                        @unless ($route['active']) <span class="badge text-bg-secondary">{{ $labels['inactive'] }}</span> @endunless
                        @if ($route['vacation']) <span class="badge text-bg-info">{{ $labels['pUsersMenu_vacation'] }}</span> @endif
                        <span class="ms-auto" data-route-action>{{ \Illuminate\Support\Str::ucfirst(\App\Support\Pfa\RouteIntegrity::actionLabel($route['action'])) }}</span>
                    </label>
                @endforeach
            </div>
        @endif
        <div class="card-footer d-flex justify-content-end gap-2">
            <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.virtual', ['domain' => session('pfa.virtual.domain')]) }}">{{ $labels['cancel'] }}</a>
            <button class="btn btn-danger" type="submit" name="confirmed" value="1"
                    data-delete-confirm="{{ sprintf($labels['confirm_delete_mailbox'], $id) }}">{{ \Illuminate\Support\Str::ucfirst($labels['del']) }}</button>
        </div>
    </form>
    <script src="{{ asset('js/mailbox-removal.js') }}" defer></script>
@endsection
