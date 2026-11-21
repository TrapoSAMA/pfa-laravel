{{-- Derived from Postfix Admin templates/list.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section id="main_div" class="card card-body">
        @if ($heading !== '')
            <h1 class="h4">{{ html_entity_decode($heading) }}</h1>
        @endif
        @if ($admins !== [] || $simpleSearch)
            <form method="get" action="{{ route('postfixadmin.admin.list') }}" class="d-flex flex-wrap gap-2 mb-3">
                <input type="hidden" name="table" value="{{ $table }}">
                @if ($admins !== [])
                    <label for="username">{{ $labels['admin'] }}</label>
                    <select id="username" name="username" class="form-select w-auto">
                        @foreach ($admins as $admin)
                            <option value="{{ $admin }}" @selected($selected === $admin)>{{ $admin }}</option>
                        @endforeach
                    </select>
                @endif
                @if ($simpleSearch)
                    <label for="list-search">{{ $labels['pMain_search_button'] }}</label>
                    <input id="list-search" class="form-control w-auto" name="search[_]" value="{{ $params['search']['_'] ?? '' }}">
                @endif
                <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
            </form>
        @endif
        @if ($params['search'])
            <a href="{{ route('postfixadmin.admin.list', ['table' => $table, 'username' => $params['username'] ?? null, 'reset_search' => 1]) }}">{{ $labels['cancel'] }}</a>
        @endif
        @if ($dnsEnabled)
            <form method="post" action="{{ route('postfixadmin.admin.dns') }}" class="mb-2">
                @csrf
                <input type="hidden" name="username" value="{{ $selected }}">
                @if (isset($params['search']['dns_active']) && (string) $params['search']['dns_active'] === '0')
                    <input type="hidden" name="search_dns_active" value="0">
                @endif
                <button class="btn btn-sm btn-secondary" type="submit">{{ $labels['dns_refresh'] }}</button>
            </form>
            <p>{{ $labels['dns_oldest_check'] }} {{ $dnsOldest ?: $labels['dns_not_checked'] }}
                @if ($dnsCount > 0)
                    <a href="{{ route('postfixadmin.admin.list', ['table' => 'domain', 'username' => $params['username'] ?? null, 'search' => ['dns_active' => 0]]) }}">DNS ({{ $dnsCount }})</a>
                @endif
            </p>
        @endif
        <div class="table-responsive">
            <table id="admin_table" class="table table-hover table-sm">
                <thead>
                    <tr>
                        @foreach ($fields as $field)
                            <th scope="col">{{ html_entity_decode($field['label']) }}</th>
                        @endforeach
                        <th scope="col"><span class="visually-hidden">{{ $labels['edit'] }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($fields as $key => $field)
                                @php($value = $field['type'] === 'bool' ? ($row['_'.$key] ?? '') : ($row[$key] ?? ''))
                                <td class="list-col-{{ $key }}">
                                    @if (is_array($value))
                                        @foreach ($value as $item)
                                            <div>{{ $item }}</div>
                                        @endforeach
                                    @elseif ($table === 'domain' && $key === 'domain')
                                        <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $value]) }}">{{ $value }}</a>
                                        @if (!empty($row['mfa'])) <span class="badge text-bg-success">{{ $labels['mfa'] }}</span> @endif
                                        @if (!empty($row['full_mailbox_count'])) <span class="text-danger">({{ $row['full_mailbox_count'] }})</span> @endif
                                        @if ($dnsEnabled && isset($row['dns_active']) && !$row['dns_active']) <span class="text-danger">{{ $labels['dns_inactive'] }}</span> @endif
                                    @elseif ($key === 'active' && !empty($row['_can_edit']) && isset($row[$idField]))
                                        <form method="post" action="{{ route('postfixadmin.admin.active') }}">
                                            @csrf
                                            <input type="hidden" name="table" value="{{ $table }}">
                                            <input type="hidden" name="id" value="{{ $row[$idField] }}">
                                            <input type="hidden" name="active" value="{{ $row['active'] ? 0 : 1 }}">
                                            <button class="btn btn-sm btn-outline-secondary" type="submit">{{ $value }}</button>
                                        </form>
                                    @else
                                        {{ $value }}
                                    @endif
                                </td>
                            @endforeach
                            <td>
                                @if (!empty($row['_can_edit']) && isset($row[$idField]))
                                    <a href="{{ route('postfixadmin.admin.edit', ['table' => $table, 'edit' => $row[$idField]]) }}">{{ $labels['edit'] }}</a>
                                @endif
                                @if (!empty($row['_can_delete']) && isset($row[$idField]))
                                    @include('postfixadmin.delete-item', ['id' => $row[$idField]])
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (count($pagination) > 3)
            <nav aria-label="{{ $heading ?: $labels['pViewlog_pagination'] }}">
                <ul class="pagination flex-wrap">
                    @foreach ($pagination as $item)
                        <li class="page-item @if (!empty($item['active'])) active @endif">
                            @if (!empty($item['disabled']) || !empty($item['active']))
                                <span class="page-link" @if (!empty($item['active'])) aria-current="page" @endif>{{ html_entity_decode($item['label']) }}</span>
                            @else
                                <a class="page-link" href="{{ html_entity_decode($item['url']) }}">{{ html_entity_decode($item['label']) }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </section>
@endsection
