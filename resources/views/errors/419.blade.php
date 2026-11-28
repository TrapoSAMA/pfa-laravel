<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @vite('resources/css/postfixadmin.css')
</head>
<body class="bg-body-tertiary m-0">
    <main class="container min-vh-100 d-flex align-items-center justify-content-center py-4">
        <section class="card shadow-sm col-12 col-md-10 col-lg-8 col-xl-7" aria-labelledby="session-expired">
            <div class="card-body p-4 p-md-5">
                <p class="text-body-secondary mb-3">PostfixAdmin</p>
                <h1 id="session-expired" class="h2 d-flex align-items-start gap-3 mb-3">
                    <i class="bi bi-exclamation-triangle text-warning-emphasis" aria-hidden="true"></i>
                    <span>{{ $title }}</span>
                </h1>
                <p class="mb-4">{{ $message }}</p>
                <a class="btn btn-primary" href="{{ $continueUrl }}">{{ $button }}</a>
            </div>
        </section>
    </main>
</body>
</html>
