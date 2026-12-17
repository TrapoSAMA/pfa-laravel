<form method="get" action="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list') }}" @class(['d-flex flex-wrap gap-2 mw-100', 'p-3' => $table !== 'domain'])>
    <input type="hidden" name="table" value="{{ $table }}">
    @isset($params['username'])<input type="hidden" name="username" value="{{ $params['username'] }}">@endisset
    @if ($table === 'domain' && (string) ($params['search']['dns_active'] ?? '') === '0')
        <input type="hidden" name="search[dns_active]" value="0">
    @endif
    <label class="visually-hidden" for="list-search">{{ $labels[$table === 'domain' ? 'search_domains' : 'pMain_search_button'] }}</label>
    <input id="list-search" class="form-control w-auto mw-100" @if ($table === 'domain') type="search" placeholder="{{ $labels['search_domains'] }}" @endif name="search[_]" value="{{ $params['search']['_'] ?? '' }}">
    <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
    @if ($params['search'])
        <a class="btn btn-outline-secondary" href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'list', ['table' => $table, 'username' => $params['username'] ?? null, 'reset_search' => 1]) }}">{{ $labels['cancel'] }}</a>
    @endif
</form>
