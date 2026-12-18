{{-- Derived from Postfix Admin templates/list.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@if ($modernDomains)
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/modern-quota.css') }}?v=4">
    @endpush
@endif

@section('content')
    <section id="main_div" class="card">
        @if ($modernDomains)
            <div class="card-header p-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h1 id="domain-list-heading" class="h3 mb-0">{{ $labels['pAdminMenu_list_domain'] }}</h1>
                @if ($createLabel !== null)
                    <a class="btn btn-primary" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'edit', ['table' => $table]) }}">
                        <i class="ti ti-plus" aria-hidden="true"></i> {{ $createLabel }}
                    </a>
                @endif
            </div>
        @endif
        @if (count($admins) > 1 || $dnsEnabled)
            <div class="card-header d-flex align-items-center gap-2 flex-wrap">
                @if (count($admins) > 1)
                    <form method="get" action="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list') }}" class="d-flex gap-2">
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
                            <i class="ti ti-rotate-clockwise" aria-hidden="true"></i> DNS
                        </button>
                    </form>
                    @if ($dnsCount > 0)
                        <a class="btn btn-sm btn-danger" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list', ['table' => 'domain', 'username' => $params['username'] ?? null, 'search' => ['dns_active' => 0]]) }}">
                            <i class="ti ti-alert-triangle" aria-hidden="true"></i> DNS ({{ $dnsCount }})
                        </a>
                    @endif
                    @if ((string) ($params['search']['dns_active'] ?? '') === '0')
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list', ['table' => 'domain', 'username' => $params['username'] ?? null, 'reset_search' => 1]) }}"
                           title="{{ $labels['cancel'] }}" aria-label="{{ $labels['cancel'] }}"><i class="ti ti-x" aria-hidden="true"></i></a>
                    @endif
                    <small class="text-muted">{{ $labels['dns_oldest_check'] }}: {{ $dnsOldest ?: $labels['dns_not_checked'] }}</small>
                @endif
            </div>
        @endif
        @if ($simpleSearch && $table !== 'domain')
            @include('postfixadmin.account-list-search')
        @endif
        @if ($heading !== '' && ! $modernDomains)
            <h1 class="card-header text-center fw-bold fs-6 mb-0">{{ html_entity_decode($heading) }}</h1>
        @endif
        <div class="card-body">
            @if ($table === 'domain' && $simpleSearch)
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    @include('postfixadmin.account-list-search')
                    @include('postfixadmin.list-pagination', ['heading' => $heading ?: $labels['pViewlog_pagination'], 'compact' => true, 'alignEnd' => true])
                </div>
            @elseif (count($pagination) > 4)
                <div class="mb-3">
                    @include('postfixadmin.list-pagination', ['heading' => $heading ?: $labels['pViewlog_pagination'], 'alignEnd' => $table === 'domain'])
                </div>
            @endif
            @if ($table === 'fetchmail')
                @include('postfixadmin.fetchmail-list')
            @else
            <x-postfixadmin.list-table id="admin_table"
                :table-class="\Illuminate\Support\Arr::toCssClasses(['table table-hover table-sm align-middle', 'table-striped' => ! $modernDomains, 'mb-0' => $modernDomains])"
                :labelled-by="$modernDomains ? 'domain-list-heading' : null"
                :class="\Illuminate\Support\Arr::toCssClasses(['domain-list-scroll' => $table === 'domain', 'modern-domain-list' => $modernDomains, 'virtual-list-scroll' => in_array($table, ['alias', 'aliasdomain'], true)])">
                <x-slot:heading>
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
                </x-slot:heading>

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
                                    @include('postfixadmin.status-icon', ['statusKey' => 'mfa', 'status' => $row['mfa'] ?? false, 'statusCaption' => $labels['mfa']])
                                @elseif ($key === 'active' && ($modernDomains || empty($row['_can_edit']) || !isset($row[$idField])))
                                    @include('postfixadmin.status-icon', ['statusKey' => 'active', 'status' => $row['active'] ?? false, 'statusCaption' => $labels['active']])
                                @elseif ($key === 'active' && !empty($row['_can_edit']) && isset($row[$idField]))
                                    @include('postfixadmin.active-status', ['id' => $row[$idField], 'field' => 'active', 'status' => $row['active'], 'caption' => $field['label']])
                                @elseif ($field['type'] === 'bool')
                                    @include('postfixadmin.status-icon', ['statusKey' => $key, 'status' => $row[$key] ?? false, 'statusCaption' => $field['label']])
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
                                   href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'edit', ['table' => $table, 'edit' => $row[$idField]]) }}"
                                   title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}">
                                    <i class="ti ti-pencil" aria-hidden="true"></i>
                                </a>
                            @endif
                            @if ($modernDomains)
                                    @if (isset($fields['active'], $row[$idField]) && !empty($row['_can_edit']))
                                        @include('postfixadmin.active-status', ['id' => $row[$idField], 'field' => 'active', 'status' => $row['active'], 'caption' => $fields['active']['label'], 'toggleStyle' => true])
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
            </x-postfixadmin.list-table>
            @endif
            @if (count($pagination) > 4)
                <div class="mt-3">
                    @include('postfixadmin.list-pagination', ['heading' => $heading ?: $labels['pViewlog_pagination'], 'alignEnd' => $table === 'domain'])
                </div>
            @endif
        </div>
        <div class="card-footer">
            <div class="btn-group">
                @if (! $modernDomains && $createLabel !== null)
                    <a class="btn btn-secondary" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'edit', ['table' => $table]) }}">
                        <i class="ti ti-circle-plus" aria-hidden="true"></i> {{ $createLabel }}
                    </a>
                @endif
                <a class="btn btn-secondary" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list', $params + ['output' => 'csv', 'domain' => '']) }}">
                    <i class="ti ti-external-link" aria-hidden="true"></i> {{ $labels['download_csv'] }}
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
