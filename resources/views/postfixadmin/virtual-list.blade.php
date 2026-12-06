{{-- Derived from Postfix Admin templates/list-virtual.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@if ($modernMailboxes)
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/modern-quota.css') }}?v=3">
    @endpush
@endif

@section('content')
    @unless ($modernMailboxes)
    <section id="overview" class="card mb-4">
        <div class="card-header">
            <div class="row align-items-center gy-2">
                <form method="get" action="{{ route('postfixadmin.admin.virtual') }}" class="{{ $dns ? 'col-md-4' : 'col-md-5' }}">
                    <label for="domain" class="visually-hidden">{{ $labels['domain'] }}</label>
                    <select id="domain" name="domain" class="form-select" data-pfa-domain-picker>
                        <option value="*" @selected($allDomains)>{{ $labels['pViewlog_all_domains'] }}</option>
                        @foreach ($domains as $option)
                            <option value="{{ $option }}" @selected($option === $domain)>{{ $option }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    <noscript><button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button></noscript>
                </form>
                @if ($dns)
                    <form method="post" action="{{ route('postfixadmin.admin.dns') }}" class="col-md-5 d-flex flex-wrap gap-2 align-items-center">
                        @csrf
                        <input type="hidden" name="domain" value="{{ $domain }}">
                        <button class="btn btn-sm btn-secondary" type="submit" title="{{ $labels['dns_refresh'] }}" aria-label="{{ $labels['dns_refresh'] }}">
                            <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> DNS
                        </button>
                        @if ($dns['dns_active'] === 0)
                            <span class="text-danger"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{ $labels['dns_inactive'] }}</span>
                        @endif
                        <small class="text-muted">{{ $labels['dns_last_check'] }}: {{ $dns['dns_checked'] ?: $labels['dns_not_checked'] }}</small>
                    </form>
                @endif
                <form method="get" action="{{ route('postfixadmin.admin.virtual') }}" class="{{ $dns ? 'col-md-3' : 'col-md-5 offset-md-2' }} virtual-search">
                    <input type="hidden" name="domain" value="{{ $domain }}">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    <input type="hidden" name="alias_active" value="{{ $active }}">
                    <label for="search" class="visually-hidden">{{ $labels['pMain_search_button'] }}</label>
                    <div class="input-group">
                        <input id="search" type="search" name="search[_]" value="{{ $search }}" class="form-control"
                               placeholder="{{ $labels['search_mailboxes_aliases'] }}" title="{{ $labels['search_mailboxes_aliases'] }}">
                        <button class="btn btn-secondary" type="submit" title="{{ $labels['pMain_search_button'] }}"
                                aria-label="{{ $labels['pMain_search_button'] }}">
                            <i class="bi bi-search" aria-hidden="true"></i>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <div class="card-body text-center">
            <h1 class="h4">{{ $search === '' ? $labels['pOverview_welcome'].($allDomains ? $labels['pViewlog_all_domains'] : $domain).' :' : $labels['pSearch_welcome'].' '.$search }}</h1>
            @if ($search === '' && $properties)
                <ul class="list-unstyled mb-0">
                    <li>{{ $labels['aliases'] }}: {{ $properties['alias_count'] }} / {{ match (true) { $properties['aliases'] < 0 => $labels['pOverview_disabled'], (int) $properties['aliases'] === 0 => $labels['pOverview_unlimited'], default => $properties['aliases'] } }}</li>
                    <li>{{ $labels['mailboxes'] }}: {{ $properties['mailbox_count'] }} / {{ match (true) { $properties['mailboxes'] < 0 => $labels['pOverview_disabled'], (int) $properties['mailboxes'] === 0 => $labels['pOverview_unlimited'], default => $properties['mailboxes'] } }}</li>
                </ul>
            @endif
            <hr>
                    <nav class="d-flex flex-wrap justify-content-center gap-1" aria-label="{{ $labels['show'] }}">
                @foreach (['all' => 'all', 'mailbox' => 'pOverview_mailbox_title', 'alias' => 'pOverview_alias_title', 'alias_domain' => 'pOverview_alias_domain_title'] as $key => $label)
                    @if ($key !== 'alias_domain' || $domainAliases !== null)
                        @if ($tab === $key)
                        <strong aria-current="page">{{ $labels[$label] }}</strong>
                    @else
                        <a href="{{ route('postfixadmin.admin.virtual', array_replace($params, ['tab' => $key])) }}">{{ $labels[$label] }}</a>
                    @endif
                    @endif
                @endforeach
            </nav>
        </div>
    </section>

    @endunless

    @if (($tab === 'all' || $tab === 'alias_domain') && $domainAliases !== null)
        <section id="alias-domains" class="card overflow-hidden mb-3">
            <h2 id="alias-domains-heading" @class(['card-header fw-bold fs-6 mb-0', 'text-center' => ! $modernUiEnabled])>{{ $labels['pOverview_alias_domain_title'] }}</h2>
            <div class="card-body">
                <div class="table-responsive" @if ($modernUiEnabled) tabindex="0" role="region" aria-labelledby="alias-domains-heading" @endif>
                    <table @class(['table table-hover table-sm align-middle', 'table-striped' => ! $modernUiEnabled, 'mb-0' => $modernUiEnabled])>
                        <thead><tr>
                            @foreach (['pCreate_alias_domain_alias', 'pCreate_alias_domain_target', 'description', 'active'] as $label)
                                <th scope="col">{{ $labels[$label] }}</th>
                            @endforeach
                            @if ($modernUiEnabled)
                                <th scope="col" class="text-end">{{ $labels['modern_list_actions'] }}</th>
                            @else
                                <th scope="col"><span class="visually-hidden">{{ $labels['edit'] }}</span></th>
                                <th scope="col"><span class="visually-hidden">{{ $labels['del'] }}</span></th>
                            @endif
                        </tr></thead>
                        <tbody>
                            @foreach ($domainAliases as $row)
                                <tr>
                                    @if ($modernUiEnabled)
                                        <th scope="row" class="text-nowrap">{{ $row['alias_domain'] }}</th>
                                    @else
                                        <td>{{ $row['alias_domain'] }}</td>
                                    @endif
                                    <td>
                                        @if (in_array($row['target_domain'], $domains, true))
                                            <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $row['target_domain']]) }}">{{ $row['target_domain'] }}</a>
                                        @else
                                            {{ $row['target_domain'] }}
                                        @endif
                                    </td>
                                    <td>{{ $row['description'] ?? '' }}</td>
                                    <td>
                                        @if ($modernUiEnabled)
                                            @php($enabled = in_array($row['active'], [1, '1', true, 't'], true))
                                            <span @class(['badge rounded-pill', 'text-bg-success' => $enabled, 'text-bg-secondary' => ! $enabled])>
                                                {{ $labels[$enabled ? 'active' : 'inactive'] }}
                                            </span>
                                        @elseif (!empty($row['_can_edit']))
                                            @include('postfixadmin.active-status', ['table' => 'aliasdomain', 'id' => $row['alias_domain'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'], 'useIcon' => true])
                                        @else
                                            {{ $row['_active'] }}
                                        @endif
                                    </td>
                                    @include('postfixadmin.list-row-actions', ['table' => 'aliasdomain', 'id' => $row['alias_domain'], 'groupActions' => $modernUiEnabled])
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer">
                <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.virtual', $params + ['export' => 'aliasdomain']) }}">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['download_csv'] }}
                </a>
            </div>
        </section>
    @endif

    @if ($tab === 'all' || $tab === 'alias')
        <div class="text-center mb-2">
            {{ $labels['alias_active_filter'] }}
            @foreach (['all' => 'all', 'active' => 'active', 'inactive' => 'inactive'] as $filter => $label)
                @if ($active === $filter)
                    <strong>{{ $labels[$label] }}</strong>
                @else
                    <a href="{{ route('postfixadmin.admin.virtual', array_replace($params, ['alias_active' => $filter])) }}">{{ $labels[$label] }}</a>
                @endif
            @endforeach
        </div>
        <section id="aliases" class="card overflow-hidden mb-3">
            <h2 id="aliases-heading" @class(['card-header fw-bold fs-6 mb-0', 'text-center' => ! $modernUiEnabled])>{{ $labels['pOverview_alias_title'] }}</h2>
            <div class="card-body">
                <div class="table-responsive" @if ($modernUiEnabled) tabindex="0" role="region" aria-labelledby="aliases-heading" @endif>
                    <table @class(['table table-hover table-sm align-middle', 'table-striped' => ! $modernUiEnabled, 'mb-0' => $modernUiEnabled])>
                        <thead><tr>
                            @if ($showStatus)<th scope="col"><span class="visually-hidden">{{ $labels['active'] }}</span></th>@endif
                            @foreach (['alias', 'domain', 'description', 'to', 'active'] as $label)
                                <th scope="col">{{ $labels[$label] }}</th>
                            @endforeach
                            @if ($modernUiEnabled)
                                <th scope="col" class="text-end">{{ $labels['modern_list_actions'] }}</th>
                            @else
                                <th scope="col"><span class="visually-hidden">{{ $labels['edit'] }}</span></th>
                                <th scope="col"><span class="visually-hidden">{{ $labels['del'] }}</span></th>
                            @endif
                        </tr></thead>
                        <tbody>
                            @foreach ($aliases as $row)
                                <tr>
                                    @if ($showStatus)
                                        <td>@include('postfixadmin.status-indicators', ['indicators' => $row['status_indicators'] ?? []])</td>
                                    @endif
                                    @if ($modernUiEnabled)
                                        <th scope="row" class="text-nowrap">{{ $row['address'] }}</th>
                                    @else
                                        <td>{{ $row['address'] }}</td>
                                    @endif
                                    <td>{{ $row['domain'] }}</td>
                                    <td>{{ $row['description'] }}</td>
                                    <td class="text-break">
                                        @foreach ((array) $row['goto'] as $destination)
                                            <div>{{ $destination }}</div>
                                        @endforeach
                                    </td>
                                    <td>
                                        @if ($modernUiEnabled)
                                            @php($enabled = in_array($row['active'], [1, '1', true, 't'], true))
                                            <span @class(['badge rounded-pill', 'text-bg-success' => $enabled, 'text-bg-secondary' => ! $enabled])>
                                                {{ $labels[$enabled ? 'active' : 'inactive'] }}
                                            </span>
                                        @elseif (!empty($row['_can_edit']))
                                            @include('postfixadmin.active-status', ['table' => 'alias', 'id' => $row['address'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'], 'useIcon' => true])
                                        @else
                                            {{ $row['_active'] }}
                                        @endif
                                    </td>
                                    @include('postfixadmin.list-row-actions', ['table' => 'alias', 'id' => $row['address'], 'groupActions' => $modernUiEnabled])
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('postfixadmin.list-pagination', ['pagination' => $aliasPagination, 'heading' => $labels['pOverview_alias_title']])
                @if (! $allDomains && $active === 'inactive' && $search === '' && $aliases)
                    <details>
                        <summary class="btn btn-outline-danger" data-delete-confirm="{{ $labels['delete_inactive_confirm'] }} {{ $domain }}">{{ $labels['delete_inactive_button'] }}</summary>
                        <form method="post" action="{{ route('postfixadmin.admin.delete_inactive') }}" class="mt-2">
                            @csrf
                            <input type="hidden" name="fDomain" value="{{ $domain }}">
                            <p>{{ $labels['delete_inactive_confirm'] }} {{ $domain }}</p>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-trash" aria-hidden="true"></i> {{ $labels['delete_inactive_button'] }}</button>
                        </form>
                    </details>
                @endif
            </div>
            <div class="card-footer">
                <div class="btn-group">
                    @if ($allDomains || ($properties && ($properties['aliases'] == 0 || $properties['alias_count'] < $properties['aliases'])))
                        <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.edit', ['table' => 'alias', 'domain' => $allDomains ? null : $domain]) }}">
                            <i class="bi bi-plus-circle" aria-hidden="true"></i> {{ $labels['add_alias'] }}
                        </a>
                    @endif
                    <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.virtual', $params + ['export' => 'alias']) }}">
                        <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['download_csv'] }}
                    </a>
                </div>
            </div>
        </section>
    @endif

    @if ($tab === 'all' || $tab === 'mailbox')
        <section id="mailboxes" class="card overflow-hidden">
            @if ($modernMailboxes)
                @include('postfixadmin.modern-mailbox-toolbar')
            @else
                <h2 class="card-header text-center fw-bold fs-6 mb-0">{{ $labels['pOverview_mailbox_title'] }}</h2>
            @endif
            <div class="card-body">
                <div class="table-responsive mailbox-list-scroll" @if ($modernMailboxes) tabindex="0" role="region" aria-labelledby="mailbox-list-heading" @endif>
                    <table id="mailbox_table" @class(['table table-hover align-middle', 'table-sm table-striped' => ! $modernMailboxes, 'mb-0' => $modernMailboxes])>
                        <thead>
                            <tr>
                                @if ($showStatus)<th scope="col"><span class="visually-hidden">{{ $labels['active'] }}</span></th>@endif
                                <th scope="col">{{ $labels['pOverview_mailbox_username'] }}</th>
                                @if ($showAliases)<th scope="col">{{ $labels['to'] }}</th>@endif
                                <th scope="col">{{ $labels['name'] }}</th>
                                @if ($quota)<th scope="col">{{ $labels['pOverview_mailbox_quota'] }}</th>@endif
                                <th scope="col">{{ $labels['last_modified'] }}</th>
                                @if ($expiry)<th scope="col">{{ $labels['password'] }}</th>@endif
                                <th scope="col">{{ $labels[$modernMailboxes ? 'modern_mailboxes_status' : 'active'] }}</th>
                                @if ($showMfa)<th scope="col">{{ $labels['mfa'] }}</th>@endif
                                @if ($showSmtp)<th scope="col">{{ $labels['smtp_active'] }}</th>@endif
                                @if ($showVacation)<th scope="col"><span class="visually-hidden">{{ $labels['pUsersMenu_vacation'] }}</span></th>@endif
                                @if ($editMailboxAlias)<th scope="col"><span class="visually-hidden">{{ $labels['alias'] }}</span></th>@endif
                                @if ($modernMailboxes)
                                    <th scope="col" class="text-end">{{ $labels['modern_list_actions'] }}</th>
                                @else
                                    <th scope="col"><span class="visually-hidden">{{ $labels['edit'] }}</span></th>
                                    <th scope="col"><span class="visually-hidden">{{ $labels['del'] }}</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($mailboxes as $row)
                                <tr>
                                    @if ($showStatus)
                                        <td @class(['text-nowrap' => $modernMailboxes])>
                                            @include('postfixadmin.status-indicators', ['indicators' => $row['status_indicators'], 'reserveDisabled' => $modernMailboxes])
                                        </td>
                                    @endif
                                    @if ($modernMailboxes)
                                        <th scope="row" class="text-break">{{ $row['username'] }}</th>
                                    @else
                                        <td>{{ $row['username'] }}</td>
                                    @endif
                                    @if ($showAliases)
                                        <td>
                                            {{ $labels[$row['goto_mailbox'] ? 'To_Mailbox' : 'To_Forward_Only'] }}
                                            @foreach ($row['goto_other'] as $destination)
                                                <div>{{ $destination }}</div>
                                            @endforeach
                                        </td>
                                    @endif
                                    <td>{{ $row['name'] }}</td>
                                    @if ($quota)
                                        <td>
                                            @if ($modernMailboxes)
                                                @include('postfixadmin.modern-mailbox-quota')
                                            @else
                                                @include('postfixadmin.mailbox-list-quota')
                                            @endif
                                        </td>
                                    @endif
                                    <td>{{ $row['modified'] }}</td>
                                    @if ($expiry)
                                        <td class="text-center">@include('postfixadmin.mailbox-password-expiry')</td>
                                    @endif
                                    <td>
                                        @if ($modernMailboxes)
                                            @php($enabled = in_array($row['active'], [1, '1', true, 't'], true))
                                            <span class="modern-mailbox-status">
                                                <span @class(['badge rounded-pill', 'text-bg-success' => $enabled, 'text-bg-secondary' => ! $enabled])>
                                                    {{ $labels[$enabled ? 'modern_mailboxes_active' : 'modern_mailboxes_inactive'] }}
                                                </span>
                                                <span class="badge rounded-pill invisible" aria-hidden="true">
                                                    {{ $labels[$enabled ? 'modern_mailboxes_inactive' : 'modern_mailboxes_active'] }}
                                                </span>
                                            </span>
                                        @else
                                            @include('postfixadmin.active-status', ['table' => 'mailbox', 'id' => $row['username'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'], 'useIcon' => true])
                                        @endif
                                    </td>
                                    @if ($showMfa)<td>{{ $labels[$row['mfa'] ? 'YES' : 'NO'] }}</td>@endif
                                    @if ($showSmtp)
                                        <td>@include('postfixadmin.active-status', ['table' => 'mailbox', 'id' => $row['username'], 'field' => 'smtp_active', 'status' => $row['smtp_active'], 'caption' => $labels['smtp_active'], 'useIcon' => true])</td>
                                    @endif
                                    @if ($showVacation)
                                        <td>
                                            @php($vacationActive = in_array($row['vacation_active'], [1, '1', true, 't'], true))
                                            @php($vacationLabel = $labels[$vacationActive ? 'pOverview_vacation_edit' : 'pOverview_vacation_option'])
                                            <a class="btn btn-sm list-action-icon {{ $vacationActive ? 'btn-warning' : 'btn-info' }}"
                                               href="{{ route('postfixadmin.admin.vacation', ['username' => $row['username']]) }}"
                                               title="{{ $vacationLabel }}" aria-label="{{ $vacationLabel }}">
                                                <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                                            </a>
                                        </td>
                                    @endif
                                    @if ($editMailboxAlias)
                                        <td>
                                            <a class="btn btn-sm btn-primary list-action-icon"
                                               href="{{ route('postfixadmin.admin.edit', ['table' => 'alias', 'edit' => $row['username']]) }}"
                                               title="{{ $labels['alias'] }}" aria-label="{{ $labels['alias'] }}">
                                                <i class="bi bi-envelope" aria-hidden="true"></i>
                                            </a>
                                        </td>
                                    @endif
                                    <td>
                                        @if ($modernMailboxes)
                                            <div class="d-flex flex-nowrap justify-content-end gap-2">
                                        @endif
                                        <a class="btn btn-sm {{ $modernMailboxes ? 'btn-outline-secondary' : 'btn-primary' }} list-action-icon"
                                           href="{{ route('postfixadmin.admin.edit', ['table' => 'mailbox', 'edit' => $row['username']]) }}"
                                           title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}">
                                            <i class="bi bi-pencil" aria-hidden="true"></i>
                                        </a>
                                        @if ($modernMailboxes)
                                                @include('postfixadmin.active-status', ['table' => 'mailbox', 'id' => $row['username'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'], 'useIcon' => true, 'toggleStyle' => true])
                                                @include('postfixadmin.delete-item', ['table' => 'mailbox', 'id' => $row['username'], 'outline' => true])
                                            </div>
                                        @endif
                                    </td>
                                    @unless ($modernMailboxes)
                                        <td>@include('postfixadmin.delete-item', ['table' => 'mailbox', 'id' => $row['username']])</td>
                                    @endunless
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('postfixadmin.list-pagination', ['pagination' => $mailPagination, 'heading' => $labels['pOverview_mailbox_title']])
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                @if (! $modernMailboxes && ($allDomains || ($properties && ($properties['mailboxes'] == 0 || $properties['mailbox_count'] < $properties['mailboxes']))))
                    <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.edit', ['table' => 'mailbox', 'domain' => $allDomains ? null : $domain]) }}">
                        <i class="bi bi-plus-circle" aria-hidden="true"></i> {{ $labels['add_mailbox'] }}
                    </a>
                @endif
                <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.virtual', $params + ['export' => 'mailbox']) }}">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> {{ $labels['download_csv'] }}
                </a>
            </div>
        </section>
    @endif
    @include('postfixadmin.virtual-status-legend')
@endsection
