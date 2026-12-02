@php
    $isCurrent = static function (string $url) use ($modernNavigation): bool {
        if (! $modernNavigation) {
            return request()->fullUrl() === $url;
        }
        if (parse_url($url, PHP_URL_PATH) !== parse_url(request()->url(), PHP_URL_PATH)) {
            return false;
        }

        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $params);

        return request()->query('table') === ($params['table'] ?? null)
            && request()->query('edit') === ($params['edit'] ?? null);
    };
@endphp
<button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#pfa-navigation"
        aria-controls="pfa-navigation" aria-expanded="false" aria-label="{{ $labels['pMenu_main'] }}">
    <span class="navbar-toggler-icon"></span>
</button>
<nav id="pfa-navigation" class="collapse navbar-collapse" aria-label="{{ $labels['pMenu_main'] }}">
    <ul @class(['navbar-nav mb-2 mb-xl-0', 'w-100' => $navigation['portal'] === 'admin', 'me-auto' => $navigation['portal'] === 'mailbox'])>
        @foreach ($navigation['items'] as $item)
            @php($title = $item['title'])
            @if (isset($item['items']) || isset($item['sections']))
                @php($sections = $item['sections'] ?? [['items' => $item['items']]])
                <li class="nav-item dropdown">
                    @php($groupCurrent = $modernNavigation && collect($sections)->pluck('items')->collapse()->contains(fn ($link) => $isCurrent($link['url'])))
                    <button @class(['nav-link dropdown-toggle', 'pfa-nav-current' => $groupCurrent]) type="button" data-bs-toggle="dropdown"
                            @isset($item['sections']) data-bs-auto-close="outside" @endisset
                            aria-expanded="false" aria-controls="nav-{{ $title }}">
                        @if ($icon = \App\Support\PortalNavigation::icon($title))
                            <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                        @endif
                        {{ $labels[$title] }}
                    </button>
                    <ul id="nav-{{ $title }}" @class(['dropdown-menu', 'dropdown-menu-end' => $modernNavigation && $loop->iteration > $loop->count / 2])>
                        @foreach ($sections as $section)
                            @isset($section['title'])
                                <li>
                                    <details name="nav-{{ $title }}-sections">
                                        <summary class="dropdown-item d-flex align-items-center gap-2">
                                            <i class="bi bi-{{ \App\Support\PortalNavigation::icon($section['title']) }}" aria-hidden="true"></i>
                                            {{ $labels[$section['title']] }}
                                            <span class="ms-auto" aria-hidden="true">&gt;</span>
                                        </summary>
                                        <ul class="pfa-nav-submenu list-unstyled mb-0">
                            @endisset
                            @foreach ($section['items'] as $link)
                                <li>
                                    <a class="dropdown-item pfa-nav-link" href="{{ $link['url'] }}"
                                       @if ($isCurrent($link['url'])) aria-current="page" @endif>
                                        <i class="bi bi-{{ \App\Support\PortalNavigation::icon($link['title']) }}" aria-hidden="true"></i>
                                        <span>{{ $labels[$link['title']] }}</span>
                                    </a>
                                </li>
                            @endforeach
                            @isset($section['title'])
                                        </ul>
                                    </details>
                                </li>
                            @endisset
                        @endforeach
                    </ul>
                </li>
            @else
                <li class="nav-item">
                    <a class="nav-link" href="{{ $item['url'] }}"
                       @if ($isCurrent($item['url'])) aria-current="page" @endif>
                        <i class="bi bi-{{ \App\Support\PortalNavigation::icon($title) }}" aria-hidden="true"></i>
                        {{ $labels[$title] }}
                    </a>
                </li>
            @endif
        @endforeach
        <li @class(['nav-item', 'ms-xl-auto' => $navigation['portal'] === 'admin'])>
            <form method="post" action="{{ route('postfixadmin.'.$navigation['portal'].'.logout') }}">
                @csrf
                <button class="nav-link" type="submit">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i> {{ $labels['pMenu_logout'] }}
                </button>
            </form>
        </li>
    </ul>
</nav>
