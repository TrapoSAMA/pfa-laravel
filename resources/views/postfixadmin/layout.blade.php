<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Postfix Admin</title>
    <link rel="icon" href="{{ asset('images/favicon.ico') }}">
    @vite('resources/css/postfixadmin.css')
</head>
<body>
    <header class="navbar bg-body-secondary">
        <div class="container-xl">
            <img id="login_header_logo" src="{{ asset('images/postbox.png') }}" alt="Postfix Admin">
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
</body>
</html>
