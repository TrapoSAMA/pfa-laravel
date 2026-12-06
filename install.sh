#!/usr/bin/env bash
# Usage: ./install.sh [--dev]
# Install locked production dependencies by default. Use --dev to include development dependencies.
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
php_bin="${PFA_PHP_BIN:-php}"

fail() {
    printf 'Error: %s\n' "$*" >&2
    exit 1
}

dependency_options=(--no-dev)
case "$#" in
    0) ;;
    1)
        [[ "$1" == --dev ]] || fail 'Usage: ./install.sh [--dev]'
        dependency_options=()
        ;;
    *) fail 'Usage: ./install.sh [--dev]' ;;
esac
unset COMPOSER_NO_DEV

command -v "$php_bin" >/dev/null || fail "PHP executable not found: $php_bin"
"$php_bin" -r 'exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80600 ? 0 : 1);' ||
    fail 'Use PHP 8.3, 8.4, or 8.5.'

for path in bootstrap/cache storage/logs storage/framework/views; do
    if [[ ! -d "$path" ]]; then
        mkdir -p -- "$path" || fail "Cannot create directory: $path"
    fi
    [[ -d "$path" && -w "$path" ]] || fail "Directory is missing or not writable: $path"
done

unreadable=$(find app config routes resources/views public -type f ! -readable -print -quit)
[[ -z "$unreadable" ]] || fail "Application file is unreadable: $unreadable"

download_composer() (
    composer_url=https://getcomposer.org/download/latest-stable/composer.phar
    temporary_phar=$(mktemp ./composer.phar.XXXXXX)
    trap 'rm -f -- "$temporary_phar"' EXIT

    printf 'Downloading Composer to composer.phar...\n'
    if command -v curl >/dev/null; then
        curl --fail --silent --show-error --location --output "$temporary_phar" "$composer_url" ||
            fail 'Could not download Composer.'
    elif command -v wget >/dev/null; then
        wget --quiet --output-document="$temporary_phar" "$composer_url" ||
            fail 'Could not download Composer.'
    else
        fail 'Install Composer, provide composer.phar, or install curl or wget.'
    fi

    "$php_bin" "$temporary_phar" --version >/dev/null || fail 'Could not run the downloaded Composer PHAR.'
    mv -f -- "$temporary_phar" ./composer.phar
)

if composer_bin=$(type -P composer); then
    composer_command=("$composer_bin")
else
    [[ -f composer.phar ]] || download_composer
    composer_command=("$php_bin" ./composer.phar)
fi

"${composer_command[@]}" install --no-interaction "${dependency_options[@]}"

for path in .env pfa-config/config.local.php vendor/autoload.php public/build/manifest.json CHANGELOG.md; do
    [[ -f "$path" && -r "$path" ]] || fail "Required file is missing or unreadable: $path"
done

"${composer_command[@]}" fund --no-interaction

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
