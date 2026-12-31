<p align="center"><img src="public/images/pfa-laravel.png" width="360" alt="PFA Laravel"></p>

<h1 align="center">PFA Laravel (NEW PostfixAdmin)</h1>

This application ports PostfixAdmin to Laravel and uses the existing PostfixAdmin database schema. See the [changelog](CHANGELOG.md), [installation and upgrades](INSTALL.md), [integration tools](ADDITIONS/README.md), and [Virtual Vacation](DOCUMENTS/VACATION.md). Blade views live in `resources/views/postfixadmin` and translations in `lang/`.

## Screenshots

[Browse the Setup, administration, and mailbox portal screenshots](DOCUMENTS/screenshots/README.md).

![PFA Laravel administration dashboard](DOCUMENTS/screenshots/admin-welcome.png)

## Contributing

Use the [contribution guide](CONTRIBUTING.md) to report bugs, propose changes,
or contribute translations.

## License

PFA Laravel is derived from [PostfixAdmin](https://github.com/postfixadmin/postfixadmin)
and is licensed under the **GNU General Public License v2.0 (or later)**.

- See [GPL-LICENSE.TXT](GPL-LICENSE.TXT) for the full GPLv2 text.
- See [LICENSE.TXT](LICENSE.TXT) for the original
  PostfixAdmin notice, MIT notices for Laravel and Tabler, Composer dependency
  licenses, and release packaging guidelines.

## Install or migrate

For a [new installation](INSTALL.md#install-from-a-release-zip), start with
`bash ./install.sh`. Edit `.env` and adapt the MySQL example in
`pfa-config/config.local.php` to your database and mail server. Open `/setup.php` in your browser to initialize the schema and create the first administrator. Then run
`bash ./install.sh` to verify the installation.

See [migration from PostfixAdmin master or 4.0](INSTALL.md#work-with-an-existing-postfixadmin-database) for the required schema revision before switching installations.

Set `PFA_CONFIGURED=true` and set `APP_URL` to the canonical URL of this Laravel app. Recovery links use that URL.

Laravel uses the Postfix Admin connection and schema through its existing handlers and database helpers. Use the file drivers for Laravel sessions and cache. Open /setup.php to check the runtime, generate a setup password hash, check database integrity, or create a global administrator. Schema updates require an explicit POST with the Postfix Admin setup password. Laravel invokes its bundled PFA migration engine in a separate PHP CLI process. Perform maintenance from one installation at a time when both use the same database.

The [administrative REST API](DOCUMENTS/API.md) is disabled by default. Schema
revision 1862 is required for the token table and optional IP/CIDR restrictions. Version 1 exposes
identity, permissions, domains, administrators, mailboxes, aliases, domain
aliases, Vacation, Fetchmail, quota limits and logs. Open **API tokens**
in the administrator account menu over HTTPS to manage your own keys.
Choose **Swagger UI** to explore the API or download the
[OpenAPI 3.0.3 specification](DOCUMENTS/openapi.json).

XML-RPC has been removed. See the [migration notes](DOCUMENTS/API.md#phase-7) before upgrading existing clients.

## Frontend assets

The application uses Tabler 1.8.4 and Tabler Icons 3.34.1 from
`public/assets/tabler/`. The application CSS and JavaScript are compiled into
`public/build/` for release ZIPs. See the
[installation guide](INSTALL.md#install-from-source) for source checkouts.

## Scheduled maintenance

Use [one cron entry](INSTALL.md#scheduled-maintenance) for Vacation expiration,
Fetchmail polling, domain DNS checks and API token cleanup. Remove separate
jobs before enabling the scheduler. Existing installations can keep individual
jobs for compatibility if they leave the scheduler off. API cleanup on web
requests can coexist with scheduled cleanup. Check enabled tasks with
`php artisan schedule:list`.

## Postfix Admin scripts

Run the scripts with the demo's PHP runtime from the Laravel checkout.

- Run `php artisan pfa:manage help` to list modules and tasks. Use
  `php artisan pfa:manage mailbox update help` for the configured fields.
  Use `php artisan pfa:manage forwarding view user@example.org` to inspect mailbox forwarding.
  Run `php artisan pfa:manage forwarding update user@example.org goto=other@example.org goto_mailbox=1`
  to forward messages and keep a local copy.
  `php artisan pfa:manage mailbox delete user@example.org` reviews incoming
  routes and asks for confirmation, even when the address is supplied.
  For unattended deletion, use `php artisan pfa:manage --no-interaction mailbox delete user@example.org`.
  The wrappers accept `--no-interaction` before the module. All permitted
  actions are selected by default. Append `keep=all` or
  `keep=sales@example.org,team@example.org` to retain references.
  Removing a mailbox's last exclusive forward restores local delivery.
  For example, `php artisan pfa:manage domain view example.org` looks up a domain.
  For writes, supply `field=value` after the ID or omit the ID for interactive
  input. Prefer interactive input for passwords to keep them out of shell history.
  Both `scripts/postfixadmin-cli` and `php scripts/postfixadmin-cli.php` invoke
  the same command and accept the existing `--field value` syntax.
- Superadmins can open Tools > Maintenance > Alias and forwarding repair.
  Select individual missing destinations or preview all eligible changes.
  Check the action for each source before saving. A catch-all does not
  establish an exact address. Leave intentional exceptions unselected.
- php8.4 artisan pfa:domain-dns-check --dry-run counts domains without DNS lookups. The original scripts/domain-dns-check.php path invokes the same command. Without the flag, exit status 2 indicates inactive domains.
- Run `php8.4 scripts/vacation.php --check` to diagnose the [Vacation transport](DOCUMENTS/VACATION.md). Use `php8.4 scripts/vacation.php --expire --dry-run` to count expired replies. See the [complete setup example](DOCUMENTS/VACATION-EXAMPLE.md).
- ADDITIONS/HOOKS/sync-roundcubemail-totp.php remains an optional external hook. It uses the original arguments, stdin and Roundcube configuration. See [the hook examples](ADDITIONS/HOOKS/README.md) for the available scripts.

## Postfix Admin translations

The catalogs in `lang/` derive from PostfixAdmin master at `5cc29721` plus the broadcast changes. They retain the PFA .lang format and rely on the existing configuration and language hooks. Laravel loads English first, overlays the requested catalog, applies the configured hook, and gives the result to Blade and the PFA handlers.

## Postfix Admin model migration

Thirty classes from the local Postfix Admin model directory are ported under app/Support/Pfa. Four classes are covered by Laravel: CsrfToken and CsrfInvalidException by the CSRF middleware and localized HTTP 419 response, and PFASmarty and TemplateEscape by Blade and contextual escaping in the migrated views.

The shared procedural helpers and schema upgrade revisions are bundled with Laravel, and Composer owns all runtime dependencies.

## Postfix Admin configuration

The Laravel checkout loads pfa-config/config.inc.php and then pfa-config/config.local.php. Keep local database credentials, setup hashes, and other installation overrides in the ignored config.local.php with mode 0600, readable by the Laravel service user. The Laravel web, CLI, and schema upgrade process use these files. Postfix Admin on its original port continues to manage its own configuration files.

## Postfix Admin runtime

Install Laravel dependencies from composer.lock. Laravel uses pfa-config/config.local.php to connect to the existing Postfix Admin database. Its maintenance screen runs the bundled PFA schema revisions. For a new installation, configure the PFA database and run those revisions via /setup.php. Composer does not run the Laravel skeleton migrations during setup.

Configure the application database only in pfa-config/config.local.php. Laravel’s pfa_mysql connection and the Postfix Admin helpers use the same settings and TLS policy. The .env file contains no database settings. Configure per-table overrides through the Postfix Admin table mapping. Sessions and cache remain file-backed, and the queue uses the sync driver. The test suite uses in-memory SQLite.

## Operational regression test

Use the [admin and mailbox operational test](DOCUMENTS/OPERATIONAL_TEST.md) to
repeat the browser checks and verify both UI modes on a disposable fixture.
