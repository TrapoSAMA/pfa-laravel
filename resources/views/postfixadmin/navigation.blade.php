<button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#pfa-navigation"
        aria-controls="pfa-navigation" aria-expanded="false" aria-label="{{ $labels['pMenu_main'] }}">
    <span class="navbar-toggler-icon"></span>
</button>
<nav id="pfa-navigation" class="collapse navbar-collapse" aria-label="{{ $labels['pMenu_main'] }}">
    <ul class="navbar-nav me-auto mb-2 mb-xl-0">
        @foreach ($navigation['items'] as $item)
            @php($title = $item['title'])
            @if (isset($item['items']))
                <li class="nav-item dropdown">
                    <button class="nav-link dropdown-toggle" type="button" data-bs-toggle="dropdown"
                            aria-expanded="false" aria-controls="nav-{{ $title }}">
                        @if ($icon = \App\Support\PortalNavigation::icon($title))
                            <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                        @endif
                        {{ $labels[$title] }}
                    </button>
                    <ul id="nav-{{ $title }}" class="dropdown-menu">
                        @foreach ($item['items'] as $link)
                            <li>
                                <a class="dropdown-item pfa-nav-link" href="{{ $link['url'] }}"
                                   @if (request()->fullUrl() === $link['url']) aria-current="page" @endif>
                                    <i class="bi bi-{{ \App\Support\PortalNavigation::icon($link['title']) }}" aria-hidden="true"></i>
                                    {{ $labels[$link['title']] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </li>
            @else
                <li class="nav-item">
                    <a class="nav-link" href="{{ $item['url'] }}"
                       @if (request()->fullUrl() === $item['url']) aria-current="page" @endif>
                        <i class="bi bi-{{ \App\Support\PortalNavigation::icon($title) }}" aria-hidden="true"></i>
                        {{ $labels[$title] }}
                    </a>
                </li>
            @endif
        @endforeach
        <li class="nav-item">
            <form method="post" action="{{ route('postfixadmin.'.$navigation['portal'].'.logout') }}">
                @csrf
                <button class="nav-link" type="submit">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i> {{ $labels['pMenu_logout'] }}
                </button>
            </form>
        </li>
    </ul>
</nav>
