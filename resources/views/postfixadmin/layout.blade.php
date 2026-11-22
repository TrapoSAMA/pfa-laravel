<!doctype html>
<html lang="{{ $language }}" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Postfix Admin</title>
    <link rel="icon" href="{{ asset('images/favicon.ico') }}">
    @vite('resources/css/postfixadmin.css')
    @vite('resources/js/postfixadmin-theme.js')
    @if ($navigation)
        @vite('resources/js/postfixadmin-navigation.js')
    @endif
</head>
<body>
    @php
        $theme = \App\Support\Pfa\Config::getInstance()->getAll();
        $logo = ($theme['theme_logo'] ?? '') ?: 'images/postbox.png';
        $footerUrl = $theme['footer_link'] ?? '';
        $showFooterLink = ($theme['show_footer_text'] ?? null) === 'YES'
            && in_array(parse_url($footerUrl, PHP_URL_SCHEME), ['http', 'https'], true);
    @endphp
    <header class="navbar navbar-expand-xl bg-body-secondary">
        <div class="container-fluid">
            @if ($navigation)
                <a class="navbar-brand" href="{{ route('postfixadmin.'.$navigation['portal'].'.main') }}">
                    <img id="login_header_logo" src="{{ asset($logo) }}" alt="Postfix Admin">
                </a>
                @include('postfixadmin.navigation')
            @else
                <a class="navbar-brand" href="{{ route(request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.main' : 'postfixadmin.admin.main') }}">
                    <img id="login_header_logo" src="{{ asset($logo) }}" alt="Postfix Admin">
                </a>
            @endif
        </div>
    </header>
    <main class="container-xl mt-3">
        @if (session('pfa.admin_errors'))
            <ul class="alert alert-danger" role="alert">
                @foreach (session('pfa.admin_errors') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        @if (session('pfa.admin_messages'))
            <ul class="alert alert-success" role="status">
                @foreach (session('pfa.admin_messages') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        @yield('content')
    </main>
    <footer class="footer mt-auto py-3">
        <div class="container text-center small">
            <a href="https://github.com/postfixadmin/postfixadmin/" target="_blank" rel="noopener">PostfixAdmin{{ $navigation && isset($theme['version']) ? ' '.$theme['version'] : '' }}</a>
            @if ($navigation)
                <span class="mx-2">|</span>
                <a href="{{ !empty($navigation['global']) ? route('postfixadmin.admin.update') : 'https://github.com/postfixadmin/postfixadmin/releases' }}">
                    {{ $labels['check_update'] }}
                </a>
                <span class="mx-2">|</span>
                <span>{{ sprintf($labels['pFooter_logged_as'], session('pfa.'.$navigation['portal'].'.username')) }}</span>
            @endif
            @if ($showFooterLink)
                <span class="mx-2">|</span>
                <a href="{{ $footerUrl }}" rel="noopener">{{ $theme['footer_text'] }}</a>
            @endif
            <div class="form-check form-switch float-end">
                <input class="form-check-input" type="checkbox" id="pfa-dark-mode" checked>
                <label class="form-check-label" for="pfa-dark-mode">Dark Mode</label>
            </div>
        </div>
    </footer>
</body>
</html>
