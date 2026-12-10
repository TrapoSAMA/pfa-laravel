# PFA Laravel

This application ports PostfixAdmin to Laravel and uses the existing PostfixAdmin database schema. See the [changelog](CHANGELOG.md), [installation and upgrades](INSTALL.md), [integration tools](ADDITIONS/README.md), and [Virtual Vacation](VIRTUAL_VACATION/PHP_README.md). Blade views live in `resources/views/postfixadmin` and translations in `lang/postfixadmin`.

## Screenshots

[Browse the Setup, administration, and mailbox portal screenshots](DOCUMENTS/screenshots/README.md).

![PFA Laravel administration dashboard](DOCUMENTS/screenshots/admin-welcome.png)

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Laravel framework reference

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

PFA Laravel includes code derived from PostfixAdmin and components with their
own licenses. See [Licensing and third-party notices](LICENSE.md) for the
inherited GPL notices, third-party licenses, and release requirements.

## Postfix Admin local demo

Set `PFA_CONFIGURED=true` and set `APP_URL` to the canonical URL of this Laravel app. Recovery links use that URL.

Laravel uses the Postfix Admin connection and schema through its existing handlers and database helpers. Use the file drivers for Laravel sessions and cache. Open /setup.php to check the runtime, generate a setup password hash, check database integrity, or create a global administrator. Schema updates require an explicit POST with the Postfix Admin setup password. Laravel invokes its bundled PFA migration engine in a separate PHP CLI process. Perform maintenance from one installation at a time when both use the same database. Never run the skeleton's Laravel migrations against the Postfix Admin database.

The /xmlrpc.php endpoint honors the PFA xmlrpc_enabled setting. Send POST requests with Content-Type text/xml or application/xml and retain Laravel's session cookie after calling login.login. Existing clients must authenticate again when switching to Laravel. Accounts that require TOTP cannot authenticate through XML-RPC.

## Postfix Admin styles

Vite bundles Bootstrap 5.3.8, Bootstrap Icons 1.13.1 and the application stylesheet
at resources/css/postfixadmin.css. Use npm ci and npm run build to generate
public/build before serving the application. For local frontend development, use
npm run dev. See INSTALL.md for the build requirements.

## Postfix Admin scripts

Run the scripts with the demo's PHP runtime from the Laravel checkout.

- php8.4 scripts/postfixadmin-cli.php help uses the migrated CLI modules and the Postfix Admin database configured in pfa-config/config.local.php. The executable scripts/postfixadmin-cli launcher remains available for installations where php on PATH uses the correct version.
- php8.4 artisan pfa:domain-dns-check --dry-run counts domains without DNS lookups. The original scripts/domain-dns-check.php path invokes the same command. Without the flag, exit status 2 indicates inactive domains.
- php8.4 artisan pfa:vacation-expire --dry-run counts expired replies without updating them. ADDITIONS/vacation-cron.php invokes the same command.
- ADDITIONS/HOOKS/sync-roundcubemail-totp.php remains an optional external hook. It uses the original arguments, stdin and Roundcube configuration. See [the hook examples](ADDITIONS/HOOKS/README.md) for the available scripts.

## Postfix Admin translations

The catalogs in lang/postfixadmin come from the configured local master tree at 5cc29721 plus its installed broadcast changes. They retain the PFA .lang format and rely on the existing configuration and language hooks. Laravel loads English first, overlays the requested catalog, applies the configured hook, and gives the result to Blade and the PFA handlers.

## Postfix Admin model migration

Thirty classes from the local Postfix Admin model directory are ported under app/Support/Pfa. Four classes are covered by Laravel: CsrfToken and CsrfInvalidException by the CSRF middleware and localized HTTP 419 response, and PFASmarty and TemplateEscape by Blade and contextual escaping in the migrated views. Only the XML-RPC route is exempt from form CSRF middleware so existing clients can authenticate using the XML-RPC protocol.

The shared procedural helpers and schema upgrade revisions are bundled with Laravel, and Composer owns all runtime dependencies.

## Postfix Admin configuration

The Laravel checkout loads pfa-config/config.inc.php and then pfa-config/config.local.php. Keep local database credentials, setup hashes, and other installation overrides in the ignored config.local.php with mode 0600, readable by the Laravel service user. The Laravel web, CLI, and schema upgrade process use these files. Postfix Admin on its original port continues to manage its own configuration files.

## Postfix Admin runtime

Install Laravel dependencies from composer.lock. Laravel uses pfa-config/config.local.php to connect to the existing Postfix Admin database. Its maintenance screen runs the bundled PFA schema revisions. For a new installation, configure the PFA database and run those revisions via /setup.php. Composer does not run the Laravel skeleton migrations during setup.

Configure the application database only in pfa-config/config.local.php. Laravel’s pfa_mysql connection and the Postfix Admin helpers use the same settings and TLS policy. The .env file contains no database settings. Configure per-table overrides through the Postfix Admin table mapping. Sessions and cache remain file-backed, and the queue uses the sync driver. The test suite uses in-memory SQLite.

## Operational regression test

Use the [admin and mailbox operational test](DOCUMENTS/OPERATIONAL_TEST.md) to
repeat the browser checks and verify both UI modes on a disposable fixture.
