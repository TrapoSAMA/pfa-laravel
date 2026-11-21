{{-- Derived from Postfix Admin templates/list-virtual.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <section class="card card-body mb-3">
        <h1 class="h4">{{ $search === '' ? $labels['pOverview_welcome'].$domain : $labels['pSearch_welcome'].' '.$search }}</h1>
        <form method="get" action="{{ route('postfixadmin.admin.virtual') }}" class="d-flex flex-wrap align-items-center gap-2">
            <label for="domain">{{ $labels['domain'] }}</label>
            <select id="domain" name="domain" class="form-select w-auto">
                @foreach ($domains as $option)
                    <option value="{{ $option }}" @selected($option === $domain)>{{ $option }}</option>
                @endforeach
            </select>
            <label for="search">{{ $labels['pMain_search_button'] }}</label>
            <input id="search" name="search[_]" value="{{ $search }}" class="form-control w-auto">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="hidden" name="alias_active" value="{{ $active }}">
            <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
        </form>
        @if ($dns)
            <form method="post" action="{{ route('postfixadmin.admin.dns') }}" class="mt-2">
                @csrf
                <input type="hidden" name="domain" value="{{ $domain }}">
                <button class="btn btn-sm btn-secondary" type="submit">{{ $labels['dns_refresh'] }}</button>
            </form>
            <p class="mt-2 mb-0">
                {{ $labels['dns_last_check'] }} {{ $dns['dns_checked'] ?: $labels['dns_not_checked'] }}
                @if ($dns['dns_active'] === 0)<span class="text-danger">{{ $labels['dns_inactive'] }}</span>@endif
            </p>
        @endif
        @if ($search === '' && $properties)
            <ul class="mt-2 mb-0">
                <li>{{ $labels['aliases'] }} {{ $properties['alias_count'] }} / {{ $properties['aliases'] ?: $labels['pOverview_unlimited'] }}</li>
                <li>{{ $labels['mailboxes'] }} {{ $properties['mailbox_count'] }} / {{ $properties['mailboxes'] ?: $labels['pOverview_unlimited'] }}</li>
            </ul>
        @endif
        <nav class="nav mt-2" aria-label="{{ $labels['show'] }}">
            @foreach (['all' => 'all', 'mailbox' => 'pOverview_mailbox_title', 'alias' => 'pOverview_alias_title', 'alias_domain' => 'pOverview_alias_domain_title'] as $key => $label)
                @if ($key !== 'alias_domain' || $domainAliases !== null)
                    <a class="nav-link @if ($tab === $key) active @endif" @if ($tab === $key) aria-current="page" @endif
                       href="{{ route('postfixadmin.admin.virtual', array_replace($params, ['tab' => $key])) }}">{{ $labels[$label] }}</a>
                @endif
            @endforeach
        </nav>
    </section>

    @if (($tab === 'all' || $tab === 'alias_domain') && $domainAliases !== null)
        <section class="card card-body mb-3">
            <h2 class="h5">{{ $labels['pOverview_alias_domain_title'] }}</h2>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ $labels['alias_domain'] ?? $labels['domain'] }}</th><th scope="col">{{ $labels['target_domain'] ?? $labels['domain'] }}</th><th scope="col">{{ $labels['active'] }}</th></tr></thead>
                    <tbody>
                        @foreach ($domainAliases as $row)
                            <tr>
                                <td>{{ $row['alias_domain'] }}
                                    @if (!empty($row['_can_delete']))
                                        @include('postfixadmin.delete-item', ['table' => 'aliasdomain', 'id' => $row['alias_domain']])
                                    @endif
                                </td>
                                <td>
                                    @if (in_array($row['target_domain'], $domains, true))
                                        <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $row['target_domain']]) }}">{{ $row['target_domain'] }}</a>
                                    @else
                                        {{ $row['target_domain'] }}
                                    @endif
                                </td>
                                <td>
                                    @if (!empty($row['_can_edit']))
                                        @include('postfixadmin.active-status', ['table' => 'aliasdomain', 'id' => $row['alias_domain'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active']])
                                    @else
                                        {{ $row['_active'] }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($tab === 'all' || $tab === 'alias')
        <section id="aliases" class="card card-body mb-3">
            <h2 class="h5">{{ $labels['pOverview_alias_title'] }}</h2>
            <form method="get" action="{{ route('postfixadmin.admin.virtual') }}" class="d-flex flex-wrap gap-2">
                <input type="hidden" name="domain" value="{{ $domain }}">
                <input type="hidden" name="search[_]" value="{{ $search }}">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <label for="alias_active">{{ $labels['active'] }}</label>
                <select id="alias_active" name="alias_active" class="form-select w-auto">
                    @foreach (['all' => 'all', 'active' => 'YES', 'inactive' => 'NO'] as $key => $label)
                        <option value="{{ $key }}" @selected($active === $key)>{{ $labels[$label] }}</option>
                    @endforeach
                </select>
                <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
            </form>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ $labels['aliases'] }}</th><th scope="col">{{ $labels['goto'] ?? $labels['domain'] }}</th><th scope="col">{{ $labels['active'] }}</th></tr></thead>
                    <tbody>
                        @foreach ($aliases as $row)
                            <tr>
                                <td>
                                    @if (!empty($row['_can_edit']))
                                        <a href="{{ route('postfixadmin.admin.edit', ['table' => 'alias', 'edit' => $row['address']]) }}">{{ $row['address'] }}</a>
                                    @else
                                        {{ $row['address'] }}
                                    @endif
                                    @if (!empty($row['_can_delete']))
                                        @include('postfixadmin.delete-item', ['table' => 'alias', 'id' => $row['address']])
                                    @endif
                                </td>
                                <td>{{ is_array($row['goto']) ? implode(', ', $row['goto']) : $row['goto'] }}</td>
                                <td>
                                    @if (!empty($row['_can_edit']))
                                        @include('postfixadmin.active-status', ['table' => 'alias', 'id' => $row['address'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active']])
                                    @else
                                        {{ $row['_active'] }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('postfixadmin.list-pagination', ['pagination' => $aliasPagination, 'heading' => $labels['pOverview_alias_title']])
            @if ($active === 'inactive' && $search === '' && $aliases)
                <details>
                    <summary class="btn btn-outline-danger">{{ $labels['delete_inactive_button'] }}</summary>
                    <form method="post" action="{{ route('postfixadmin.admin.delete_inactive') }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="fDomain" value="{{ $domain }}">
                        <p>{{ $labels['delete_inactive_confirm'] }} {{ $domain }}</p>
                        <button type="submit" class="btn btn-danger">{{ $labels['delete_inactive_button'] }}</button>
                    </form>
                </details>
            @endif
        </section>
    @endif

    @if ($tab === 'all' || $tab === 'mailbox')
        <section id="mailboxes" class="card card-body">
            <h2 class="h5">{{ $labels['pOverview_mailbox_title'] }}</h2>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">{{ $labels['mailboxes'] }}</th><th scope="col">{{ $labels['name'] }}</th>
                            @if ($showAliases)<th scope="col">{{ $labels['aliases'] }}</th>@endif
                            @if ($quota)<th scope="col">{{ $labels['pEdit_mailbox_quota'] }}</th>@endif
                            @if ($expiry)<th scope="col">{{ $labels['password_expiration'] }}</th>@endif
                            @if ($showVacation)<th scope="col">{{ $labels['pUsersMenu_vacation'] }}</th>@endif
                            @if ($showMfa)<th scope="col">{{ $labels['mfa'] }}</th>@endif
                            @if ($showSmtp)<th scope="col">{{ $labels['smtp_active'] }}</th>@endif
                            <th scope="col">{{ $labels['active'] }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($mailboxes as $row)
                            <tr>
                                <td>
                                    <a href="{{ route('postfixadmin.admin.edit', ['table' => 'mailbox', 'edit' => $row['username']]) }}">{{ $row['username'] }}</a>
                                    @include('postfixadmin.delete-item', ['table' => 'mailbox', 'id' => $row['username']])
                                </td>
                                <td>{{ $row['name'] }}</td>
                                @if ($showAliases)<td>{{ $row['goto'] ?? '' }}</td>@endif
                                @if ($quota)
                                    <td>
                                        @if ($showUsage && isset($row['used_quota'])) {{ divide_quota($row['used_quota']) }} / @endif
                                        {{ $row['quota'] ? divide_quota($row['quota']) : $labels['pOverview_unlimited'] }}
                                    </td>
                                @endif
                                @if ($expiry)
                                    <td>{{ mailbox_password_expiration_is_never($row['password_expiry'], $row['domain_expiry']) ? ($labels['never'] ?? 'Never') : $row['password_expiry'] }}</td>
                                @endif
                                @if ($showVacation)
                                    <td><a href="{{ route('postfixadmin.admin.vacation', ['username' => $row['username']]) }}">{{ $labels[in_array($row['vacation_active'], [1, '1', true, 't'], true) ? 'YES' : 'NO'] }}</a></td>
                                @endif
                                @if ($showMfa)<td>{{ $labels[$row['mfa'] ? 'YES' : 'NO'] }}</td>@endif
                                @if ($showSmtp)
                                    <td>@include('postfixadmin.active-status', ['table' => 'mailbox', 'id' => $row['username'], 'field' => 'smtp_active', 'status' => $row['smtp_active'], 'caption' => $labels['smtp_active']])</td>
                                @endif
                                <td>@include('postfixadmin.active-status', ['table' => 'mailbox', 'id' => $row['username'], 'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active']])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('postfixadmin.list-pagination', ['pagination' => $mailPagination, 'heading' => $labels['pOverview_mailbox_title']])
        </section>
    @endif
@endsection
