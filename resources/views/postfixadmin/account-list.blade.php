{{-- Derived from Postfix Admin templates/list.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@if ($modernDomains)
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/modern-quota.css') }}?v=2">
    @endpush
@endif

@section('content')
    <section id="main_div" class="card">
        @if ($modernDomains)
            <div class="card-header p-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h1 id="domain-list-heading" class="h3 mb-0">{{ $labels['pAdminMenu_list_domain'] }}</h1>
                @if ($createLabel !== null)
                    <a class="btn btn-primary" href="{{ route('postfixadmin.admin.edit', ['table' => $table]) }}">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i> {{ $createLabel }}
                    </a>
                @endif
            </div>
        @endif
        @if (count($admins) > 1 || $dnsEnabled)
            <div class="card-header d-flex align-items-center gap-2 flex-wrap">
                @if (count($admins) > 1)
                    <form method="get" action="{{ route('postfixadmin.admin.list') }}" class="d-flex gap-2">
                        <input type="hidden" name="table" value="{{ $table }}">
                        <label class="visually-hidden" for="username">{{ $labels['admin'] }}</label>
                        <select id="username" name="username" class="form-select form-select-sm w-auto">
                            @foreach ($admins as $admin)
                                <option value="{{ $admin }}" @selected($selected === $admin)>{{ $admin }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-sm btn-secondary" type="submit">{{ $labels['go'] }}</button>
                    </form>
                @endif
                @if ($dnsEnabled)
                    <form method="post" action="{{ route('postfixadmin.admin.dns') }}">
                        @csrf
                        <input type="hidden" name="username" value="{{ $selected }}">
                        @if ((string) ($params['search']['dns_active'] ?? '') === '0')
                            <input type="hidden" name="search_dns_active" value="0">
                        @endif
                        <button class="btn btn-sm btn-secondary" type="submit" title="{{ $labels['dns_refresh'] }}" aria-label="{{ $labels['dns_refresh'] }}">
                            <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> DNS
                        </button>
                    </form>
                    @if ($dnsCount > 0)
                        <a class="btn btn-sm btn-danger" href="{{ route('postfixadmin.admin.list', ['table' => 'domain', 'username' => $params['username'] ?? null, 'search' => ['dns_active' => 0]]) }}">
                            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> DNS ({{ $dnsCount }})
                        </a>
                    @endif
                    @if ((string) ($params['search']['dns_active'] ?? '') === '0')
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('postfixadmin.admin.list', ['table' => 'domain', 'username' => $params['username'] ?? null, 'reset_search' => 1]) }}"
                           title="{{ $labels['cancel'] }}" aria-label="{{ $labels['cancel'] }}"><i class="bi bi-x-lg" aria-hidden="true"></i></a>
                    @endif
                    <small class="text-muted">{{ $labels['dns_oldest_check'] }}: {{ $dnsOldest ?: $labels['dns_not_checked'] }}</small>
                @endif
            </div>
        @endif
        @if ($simpleSearch)
            <form method="get" action="{{ route('postfixadmin.admin.list') }}" class="d-flex flex-wrap gap-2 p-3">
                <input type="hidden" name="table" value="{{ $table }}">
                @isset($params['username'])<input type="hidden" name="username" value="{{ $params['username'] }}">@endisset
                <label class="visually-hidden" for="list-search">{{ $labels['pMain_search_button'] }}</label>
                <input id="list-search" class="form-control w-auto" @if ($modernDomains) type="search" placeholder="{{ $labels['pMain_search_button'] }}" @endif name="search[_]" value="{{ $params['search']['_'] ?? '' }}">
                <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
                @if ($params['search'])
                    <a class="btn btn-outline-secondary" href="{{ route('postfixadmin.admin.list', ['table' => $table, 'username' => $params['username'] ?? null, 'reset_search' => 1]) }}">{{ $labels['cancel'] }}</a>
                @endif
            </form>
        @endif
        @if ($heading !== '' && ! $modernDomains)
            <h1 class="card-header text-center fw-bold fs-6 mb-0">{{ html_entity_decode($heading) }}</h1>
        @endif
        <div class="card-body">
            @if (count($pagination) > 4)
                <div class="mb-3">
                    @include('postfixadmin.list-pagination', ['heading' => $heading ?: $labels['pViewlog_pagination']])
                </div>
            @endif
            @if ($table === 'fetchmail')
                @include('postfixadmin.fetchmail-list')
            @else
            <div @class(['table-responsive', 'domain-list-scroll' => $table === 'domain', 'modern-domain-list' => $modernDomains, 'virtual-list-scroll' => in_array($table, ['alias', 'aliasdomain'], true)]) @if ($modernDomains) tabindex="0" role="region" aria-labelledby="domain-list-heading" @endif>
                <table id="admin_table" @class(['table table-hover table-sm align-middle', 'table-striped' => ! $modernDomains, 'mb-0' => $modernDomains])>
                    <thead>
                        <tr>
                            @foreach ($fields as $fieldKey => $field)
                                <th scope="col" class="list-col-{{ $fieldKey }}">{{ html_entity_decode($field['label']) }}</th>
                                @if (($showDomainSmtp ?? false) && $fieldKey === 'active')
                                    <th scope="col" class="list-col-smtp-status">{{ $labels['smtp_active'] }}</th>
                                @endif
                            @endforeach
                            @if ($modernDomains)
                                <th scope="col" class="modern-domain-actions text-end">{{ $labels['modern_list_actions'] }}</th>
                            @else
                                <th scope="col" class="list-col-action"><span class="visually-hidden">{{ $labels['edit'] }}</span></th>
                                <th scope="col" class="list-col-action"><span class="visually-hidden">{{ $labels['del'] }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                @foreach ($fields as $key => $field)
                                    @php($value = $field['type'] === 'bool' ? ($row['_'.$key] ?? '') : ($row[$key] ?? ''))
                                    @if ($modernDomains && $key === 'domain')
                                        <th scope="row" class="list-col-domain">
                                    @else
                                        <td class="list-col-{{ $key }}">
                                    @endif
                                        @if (is_array($value))
                                            @foreach ($value as $item)
                                                <div>{{ $item }}</div>
                                            @endforeach
                                        @elseif ($table === 'domain' && $key === 'domain')
                                            @include('postfixadmin.domain-list-link')
                                        @elseif ($table === 'domain' && $field['type'] === 'quot')
                                            @include('postfixadmin.domain-list-quota')
                                        @elseif ($key === 'mfa')
                                            {{ $labels[!empty($row['mfa']) ? 'YES' : 'NO'] }}
                                        @elseif ($modernDomains && $key === 'active')
                                            @php($enabled = in_array($row['active'], [1, '1', true, 't'], true))
                                            <span @class(['badge rounded-pill', 'text-bg-success' => $enabled, 'text-bg-secondary' => ! $enabled])>
                                                {{ $labels[$enabled ? 'active' : 'inactive'] }}
                                            </span>
                                        @elseif ($key === 'active' && !empty($row['_can_edit']) && isset($row[$idField]))
                                            @include('postfixadmin.active-status', ['id' => $row[$idField], 'field' => 'active', 'status' => $row['active'], 'caption' => $field['label'], 'useIcon' => true])
                                        @else
                                            {{ $value }}
                                        @endif
                                    @if ($modernDomains && $key === 'domain')
                                        </th>
                                    @else
                                        </td>
                                    @endif
                                    @if (($showDomainSmtp ?? false) && $key === 'active')
                                        <td class="list-col-smtp-status">
                                            @include('postfixadmin.domain-smtp-status', ['dialogId' => 'domain-smtp-' . $loop->parent->index])
                                        </td>
                                    @endif
                                @endforeach
                                <td @class(['list-col-action' => ! $modernDomains, 'modern-domain-actions text-end' => $modernDomains])>
                                    @if ($modernDomains)
                                        <div class="d-inline-flex flex-nowrap align-items-start gap-1">
                                    @endif
                                    @if (!empty($row['_can_edit']) && isset($row[$idField]))
                                        <a class="btn btn-sm {{ $modernDomains ? 'btn-outline-secondary' : 'btn-primary' }} list-action-icon"
                                           href="{{ route('postfixadmin.admin.edit', ['table' => $table, 'edit' => $row[$idField]]) }}"
                                           title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}">
                                            <i class="bi bi-pencil" aria-hidden="true"></i>
                                        </a>
                                    @endif
                                    @if ($modernDomains)
                                            @if (isset($fields['active'], $row[$idField]) && !empty($row['_can_edit']))
                                                @include('postfixadmin.active-status', ['id' => $row[$idField], 'field' => 'active', 'status' => $row['active'], 'caption' => $fields['active']['label'], 'useIcon' => true, 'toggleStyle' => true])
                                            @endif
                                    @else
                                        </td>
                                        <td class="list-col-action">
                                    @endif
                                    @if (!empty($row['_can_delete']) && isset($row[$idField]))
                                        @include('postfixadmin.delete-item', ['id' => $row[$idField], 'outline' => $modernDomains])
                                    @endif
                                    @if ($modernDomains)
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            @if (count($pagination) > 4)
                <div class="mt-3">
                    @include('postfixadmin.list-pagination', ['heading' => $heading ?: $labels['pViewlog_pagination']])
                </div>
            @endif
        </div>
        <div class="card-footer">
            <div class="btn-group">
                @if (! $modernDomains && $createLabel !== null)
                    <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.edit', ['table' => $table]) }}">
                        <i class="bi bi-plus-circle" aria-hidden="true"></i> {{ $createLabel }}
                    </a>
                @endif
                <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.list', $params + ['output' => 'csv', 'domain' => '']) }}">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['download_csv'] }}
                </a>
            </div>
        </div>
    </section>
@endsection

@if ($showDomainSmtp ?? false)
    @push('styles')
        <script src="{{ asset('js/domain-smtp.js') }}?v=1" defer></script>
    @endpush
@endif
