<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>PFA Laravel · Swagger UI</title>
    <link rel="stylesheet" href="{{ route('postfixadmin.admin.api_asset', ['file' => 'swagger-ui.css']) }}">
    <link rel="stylesheet" href="{{ asset('css/api-docs.css') }}">
    <script src="{{ route('postfixadmin.admin.api_asset', ['file' => 'swagger-ui-bundle.js']) }}" defer></script>
    <script src="{{ asset('js/api-docs.js') }}" defer></script>
</head>
<body>
    <nav>
        <a href="{{ route('postfixadmin.admin.api_tokens') }}">← PFA Laravel</a>
        <a href="{{ route('postfixadmin.admin.api_spec') }}" download="openapi.json">OpenAPI JSON ↓</a>
    </nav>
    <main id="swagger-ui" data-spec="{{ route('postfixadmin.admin.api_spec') }}" data-api="{{ route('api.v1.index') }}"></main>
</body>
</html>
