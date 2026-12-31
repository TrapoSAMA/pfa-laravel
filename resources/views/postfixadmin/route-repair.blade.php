@extends('postfixadmin.layout')

@section('content')
    <form class="card" method="post" action="{{ route('postfixadmin.admin.route_repair') }}">
        @csrf
        <div class="card-header gap-2 flex-wrap">
            <h1 class="card-title">{{ $labels['route_repair'] }}</h1>
            <span class="ms-auto">{{ $labels['route_missing_local'] }}
                <span class="badge {{ $routes ? 'text-bg-warning' : 'text-bg-success' }}">{{ array_sum(array_map('count', array_column($routes, 'targets'))) }}</span>
            </span>
        </div>
        @if ($routes)
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">{{ $labels['from'] }}</th>
                            <th scope="col">{{ $labels['to'] }}</th>
                            <th scope="col">{{ $labels['pViewlog_action'] }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($index = 0)
                        @foreach ($routes as $source => $item)
                            @php($plan = $item['plan'])
                            <tr>
                                <th scope="row" class="text-break">
                                    {{ $source }}
                                    @if ($plan['forwarding']) <span class="badge text-bg-secondary">{{ $labels['mailbox_forwarding'] }}</span> @endif
                                    @unless ($plan['active']) <span class="badge text-bg-secondary">{{ $labels['inactive'] }}</span> @endunless
                                    @if ($plan['vacation']) <span class="badge text-bg-info">{{ $labels['pUsersMenu_vacation'] }}</span> @endif
                                </th>
                                <td>
                                    @foreach ($item['targets'] as $target)
                                        <label class="d-flex align-items-center gap-2 text-break py-1">
                                            @if ($confirmation === null)
                                                <input class="form-check-input m-0" type="checkbox" name="selected[]" value="{{ $index++ }}" @disabled(!$plan['permitted'])>
                                            @endif
                                            {{ $target }}
                                        </label>
                                    @endforeach
                                </td>
                                <td>
                                    @if ($confirmation !== null || !$plan['permitted'])
                                        {{ \Illuminate\Support\Str::ucfirst(\App\Support\Pfa\RouteIntegrity::actionLabel($plan['action'])) }}
                                    @else
                                        <span class="ti ti-alert-triangle text-warning" role="img" aria-label="{{ $labels['route_missing_local'] }}"></span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($confirmation !== null || in_array(true, array_column(array_column($routes, 'plan'), 'permitted'), true))
            <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
                @if ($confirmation === null)
                    <input type="hidden" name="revision" value="{{ $revision }}">
                    <button class="btn btn-outline-primary" name="operation" value="all">{{ $labels['route_preview'] }} · {{ $labels['all'] }}</button>
                    <button class="btn btn-primary" name="operation" value="preview">{{ $labels['route_preview'] }}</button>
                @else
                    <input type="hidden" name="confirmation" value="{{ $confirmation }}">
                    <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.route_repair') }}">{{ $labels['cancel'] }}</a>
                    <button class="btn btn-danger" name="operation" value="apply">{{ $labels['save'] }}</button>
                @endif
            </div>
            @endif
        @endif
    </form>
@endsection
