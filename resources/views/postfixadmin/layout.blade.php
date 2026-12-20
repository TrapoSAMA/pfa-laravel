@php
    $theme = \App\Support\Pfa\Config::getInstance()->getAll();
    $favicon = ($theme['theme_favicon'] ?? '') ?: 'images/favicon.ico';
    $isLogin = request()->routeIs('postfixadmin.admin.login', 'postfixadmin.mailbox.login');
    $modernNavigation = $navigation && \App\Support\Pfa\Config::bool('modern_ui');
@endphp
<!doctype html>
<html lang="{{ $language }}" data-tblr-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Postfix Admin</title>
    <link rel="icon" href="{{ asset($favicon) }}">
    @include('postfixadmin.theme-styles')
    <script src="{{ asset('assets/tabler/tabler.min.js') }}?v=1.8.4" defer></script>
    @if ($modernNavigation)
        <link rel="stylesheet" href="{{ asset('css/modern-navigation.css') }}?v=5">
    @endif
    @stack('styles')
    @vite('resources/js/postfixadmin-theme.js')
    @if ($navigation)
        @vite('resources/js/postfixadmin-navigation.js')
    @endif
</head>
<body>
    @php
        $logo = ($theme['theme_logo'] ?? '') ?: 'images/pfa-laravel.png';
        if (in_array($logo, ['images/logo-default.png', 'images/postbox.png', 'images/postfixadmin.png', 'images/postfixadmin2.png'], true)) {
            $logo = 'images/pfa-laravel.png';
        }
        $footerUrl = $theme['footer_link'] ?? '';
        $showFooterLink = ($theme['show_footer_text'] ?? null) === 'YES'
            && in_array(parse_url($footerUrl, PHP_URL_SCHEME), ['http', 'https'], true);
    @endphp
    <header @class(['navbar navbar-expand-xl bg-body-secondary', 'pfa-navbar-modern' => $modernNavigation])>
        <div class="container-fluid">
            @php
                $portalName = $navigation['portal'] ?? (request()->routeIs('postfixadmin.mailbox.*') ? 'mailbox' : 'admin');
            @endphp
            <a class="navbar-brand" href="{{ route('postfixadmin.'.$portalName.'.main') }}">
                @if ($logo === 'images/pfa-laravel.png')
                    <img id="login_header_logo" src="{{ asset($logo) }}" width="165" alt="PFA Laravel">
                @else
                    <img id="login_header_logo" src="{{ asset($logo) }}" alt="Postfix Admin">
                @endif
            </a>
            @if ($navigation)
                @include('postfixadmin.navigation')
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
            <a @class(['d-block mb-2' => $isLogin]) href="{{ config('postfixadmin.repository_url') }}" target="_blank" rel="noopener">PFA Laravel{{ $isLogin ? ' (NEW PostfixAdmin)' : '' }}{{ $navigation ? ' '.config('postfixadmin.version') : '' }}</a>
            @if ($navigation)
                @if (!empty($navigation['global']))
                    <span class="mx-2">|</span>
                    <a href="{{ route('postfixadmin.admin.update') }}">{{ $labels['check_update'] }}</a>
                @endif
                <span class="mx-2">|</span>
                <span>{{ sprintf($labels['pFooter_logged_as'], session('pfa.'.$navigation['portal'].'.username')) }}</span>
            @endif
            @if ($showFooterLink)
                @unless ($isLogin)
                    <span class="mx-2">|</span>
                @endunless
                <a href="{{ $footerUrl }}" rel="noopener">{{ $theme['footer_text'] }}</a>
            @endif
            <div class="form-check form-switch float-end">
                <input class="form-check-input" type="checkbox" id="pfa-dark-mode" checked>
                <label class="form-check-label" for="pfa-dark-mode">Dark Mode</label>
            </div>
        </div>
    </footer>
    @if ($navigation)
        <dialog id="pfa-delete-confirmation" class="bg-body text-body border rounded shadow p-4"
            aria-labelledby="pfa-delete-message" style="max-width: min(28rem, calc(100% - 2rem));">
            <p id="pfa-delete-message" class="text-break" style="white-space: pre-line;"></p>
            <form method="dialog" class="d-flex flex-wrap justify-content-end gap-2">
                <button class="btn btn-secondary" value="cancel" autofocus>{{ $labels['cancel'] }}</button>
                <button class="btn btn-danger" value="confirm">{{ ucfirst($labels['del']) }}</button>
            </form>
        </dialog>
        <script src="{{ asset('js/delete-confirmation.js') }}?v=2" defer></script>
    @endif
</body>
</html>
