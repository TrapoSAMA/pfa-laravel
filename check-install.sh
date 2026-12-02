#!/usr/bin/env bash
# Usage: ./check-install.sh [--prod]
# --prod installs production dependencies from composer.lock.
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
php_bin="${PFA_PHP_BIN:-php}"

fail() {
    printf 'Error: %s\n' "$*" >&2
    exit 1
}

production=false
case "$#" in
    0) ;;
    1)
        [[ "$1" == --prod ]] || fail 'Usage: ./check-install.sh [--prod]'
        production=true
        ;;
    *) fail 'Usage: ./check-install.sh [--prod]' ;;
esac

command -v "$php_bin" >/dev/null || fail "PHP executable not found: $php_bin"
"$php_bin" -r 'exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80600 ? 0 : 1);' ||
    fail 'Use PHP 8.3, 8.4, or 8.5.'

for path in bootstrap/cache storage/logs storage/framework/views; do
    if "$production" && [[ ! -d "$path" ]]; then
        mkdir -p -- "$path" || fail "Cannot create directory: $path"
    fi
    [[ -d "$path" && -w "$path" ]] || fail "Directory is missing or not writable: $path"
done

unreadable=$(find app config routes resources/views public -type f ! -readable -print -quit)
[[ -z "$unreadable" ]] || fail "Application file is unreadable: $unreadable"

if "$production"; then
    command -v composer >/dev/null || fail 'Composer is required for --prod.'
    composer install --no-dev --no-interaction
fi

for path in .env pfa-config/config.local.php vendor/autoload.php public/build/manifest.json CHANGELOG.md; do
    [[ -f "$path" && -r "$path" ]] || fail "Required file is missing or unreadable: $path"
done

if command -v composer >/dev/null; then
    composer fund --no-interaction
fi

for cache in config route view; do
    "$php_bin" artisan "${cache}:clear" --no-interaction
done

"$php_bin" <<'PHP'
<?php
declare(strict_types=1);

$step = 'Composer autoload';
try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $step = 'application encryption key';
    $app->make('encrypter');

    $step = 'compiled assets';
    $manifest = json_decode(file_get_contents('public/build/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['resources/css/postfixadmin.css', 'resources/js/postfixadmin-navigation.js', 'resources/js/postfixadmin-theme.js'] as $entry) {
        if (!isset($manifest[$entry]['file'])) {
            throw new RuntimeException('Missing manifest entry.');
        }
    }
    foreach ($manifest as $asset) {
        if (!isset($asset['file']) || !is_readable('public/build/'.$asset['file'])) {
            throw new RuntimeException('Missing compiled asset.');
        }
    }

    $step = 'PostfixAdmin configuration and database schema';
    if (! config('postfixadmin.configured') || ! $app->make(\App\Support\PostfixAdmin::class)->hasSupportedSchema()) {
        throw new RuntimeException('PostfixAdmin is not configured or the schema needs setup.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Check failed: $step (".get_class($error)."). Check configuration and application logs.\n");
    exit(1);
}

printf("PFA Laravel %s passed the installation checks on PHP %s.\n", config('postfixadmin.version'), PHP_VERSION);
PHP
