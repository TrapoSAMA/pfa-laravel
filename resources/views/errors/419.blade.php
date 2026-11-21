<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @vite('resources/css/postfixadmin.css')
</head>
<body>
    <main class="container-xl mt-3">
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
        <a class="btn btn-primary" href="{{ $continueUrl }}">{{ $button }}</a>
    </main>
</body>
</html>
