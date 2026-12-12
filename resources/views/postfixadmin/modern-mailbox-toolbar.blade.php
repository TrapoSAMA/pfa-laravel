<div class="card-header d-block p-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 id="mailbox-list-heading" class="h3 mb-0">{{ $labels['modern_mailboxes_title'] }}</h1>
        @if ($allDomains || ($properties && ($properties['mailboxes'] == 0 || $properties['mailbox_count'] < $properties['mailboxes'])))
            <a class="btn btn-primary" href="{{ route('postfixadmin.admin.edit', ['table' => 'mailbox', 'domain' => $allDomains ? null : $domain]) }}">
                <i class="ti ti-plus" aria-hidden="true"></i> {{ $labels['add_mailbox'] }}
            </a>
        @endif
    </div>
    <div class="d-flex flex-column flex-xl-row align-items-xl-center gap-3">
        <form method="get" action="{{ route('postfixadmin.admin.virtual') }}" class="row g-2 align-items-end flex-grow-1">
            <input type="hidden" name="tab" value="mailbox">
            <div class="col-12 col-md">
                <label for="mailbox-search" class="visually-hidden">{{ $labels['modern_mailboxes_search'] }}</label>
                <input id="mailbox-search" class="form-control" type="search" name="search[_]" value="{{ $search }}"
                       placeholder="{{ $labels['modern_mailboxes_search'] }}">
            </div>
            <div class="col-12 col-md">
                <label for="mailbox-domain" class="visually-hidden">{{ $labels['domain'] }}</label>
                <select id="mailbox-domain" name="domain" class="form-select">
                    <option value="*" @selected($allDomains)>{{ $labels['pViewlog_all_domains'] }}</option>
                    @foreach ($domains as $option)
                        <option value="{{ $option }}" @selected($option === $domain)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12 col-md">
                <label for="mailbox-status" class="visually-hidden">{{ $labels['modern_mailboxes_status'] }}</label>
                <select id="mailbox-status" name="mailbox_status" class="form-select">
                    <option value="">{{ $labels['modern_mailboxes_all_statuses'] }}</option>
                    @foreach (['active', 'inactive'] as $status)
                        <option value="{{ $status }}" @selected($status === $mailboxStatus)>{{ $labels['modern_mailboxes_'.$status] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-outline-secondary" title="{{ $labels['pMain_search_button'] }}"
                        aria-label="{{ $labels['pMain_search_button'] }}">
                    <i class="ti ti-search" aria-hidden="true"></i>
                </button>
            </div>
        </form>
        <nav class="d-flex flex-wrap gap-3" aria-label="{{ $labels['show'] }}">
            <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $domain, 'tab' => 'all']) }}">{{ $labels['all'] }}</a>
            <strong aria-current="page">{{ $labels['modern_mailboxes_title'] }}</strong>
            <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $domain, 'tab' => 'alias']) }}">{{ $labels['pOverview_alias_title'] }}</a>
            @if ($domainAliases !== null)
                <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $domain, 'tab' => 'alias_domain']) }}">{{ $labels['pOverview_alias_domain_title'] }}</a>
            @endif
        </nav>
    </div>
</div>
