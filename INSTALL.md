# Install and upgrade PFA Laravel

## Install from a release ZIP

Extract the ZIP into a separate directory on the target server. It includes
the compiled assets, `composer.json` and `composer.lock`. Install PHP 8.3,
8.4 or 8.5, Composer, and the PDO driver for your PostfixAdmin backend.

From the installation directory, install the production dependencies:

~~~sh
composer install --no-dev --no-interaction
~~~

For a new installation, copy `.env.example` to `.env`, configure `APP_URL`,
set `APP_DEBUG=false` and run `php artisan key:generate`. Keep the existing
application key on upgrades.

Follow the database configuration and web server steps below. Point the web
server at `public/` and give the application account write access to `storage/`
and `bootstrap/cache/`. Review the existing PostfixAdmin schema before running
an upgrade.

When updating by extracting the ZIP over an existing installation, clear
Laravel's compiled Blade views after replacing the files. Run this from the
application root as the PHP-FPM pool user. For a Rocky Linux pool running as
`apache`, use:

```sh
runuser -u apache -- php artisan view:clear
```

This prevents an older compiled view from hiding interface changes, such as
the modern Mailboxes and Domains layouts.

## Run the installer

After configuring the installation and completing any required schema setup,
run the installer from the application root. Run it as an account that can
write to the project's dependency directory and Laravel runtime directories.
For a Rocky Linux PHP-FPM pool running as `apache` with those permissions:

~~~sh
runuser -u apache -- bash ./install.sh
~~~

The installer runs Composer with `--no-dev` by default. It uses Composer from
`PATH`, then a local `composer.phar`. If neither exists, it downloads the
pinned Composer PHAR into the application directory using curl or wget and
verifies its SHA-256 digest before use.
That fallback needs HTTPS access to getcomposer.org and write access to the
application directory. Use `PFA_PHP_BIN` to select the PHP executable for
the checks, Artisan, and the PHAR.

The script creates missing Laravel runtime directories, displays dependency
funding links, and clears compiled configuration, routes, and Blade views.
It also checks file access, the application key, compiled assets, and the
PostfixAdmin schema. It leaves Redis, sessions, and database records untouched.

## Install from source

Use PHP 8.3, 8.4, or 8.5 with the PDO driver for the selected PostfixAdmin
backend. Follow the same initial configuration steps as for a ZIP. Before
running the installer, place the prebuilt `public/build/` directory for the
checkout revision in `public/`. For a release tag, use that tag's release ZIP
as the source of these assets. For a development checkout, include Composer
development dependencies:

~~~sh
./install.sh --dev
~~~

Set APP_URL to the deployment URL. Create pfa-config/config.local.php to
override the defaults in pfa-config/config.inc.php. Configure the existing
PostfixAdmin database there with the database_type, database_host,
database_user, database_password, database_name and, when needed,
database_port, database_prefix and database_tables settings. Use database_type
mysqli for the local MySQL deployment. Keep the file private and readable by
the web and CLI service accounts. Set the PostfixAdmin configured flag in pfa-config/config.local.php and
PFA_CONFIGURED in .env once configuration is in place.

For a fresh SQLite install, create the file specified by `database_name`
before running setup. Give the application account write access to the
file and its containing directory.

The official version is defined in `pfa-config/config.inc.php`.
To override the displayed version, set `$CONF['version']` in
`pfa-config/config.local.php`. If it is missing or blank, PostfixAdmin displays
the packaged version. The release notes describe the installed package.

## Optional modern interface

Set the global option `$CONF['modern_ui'] = true;` in
`pfa-config/config.local.php`. It applies to the main dashboards, top navigation, Mailboxes, Domains,
Aliases, Domain aliases, and administrative creation forms.
The virtual account list opens the Mailboxes preview by default. Select All
to open the combined view. The domain picker lists the domains
available to the signed-in administrator. Search and status filters apply to the selected domain. Choose All domains
to search across the domains the administrator can manage.

Set the value to `false` or remove the setting to restore the classic view.
The setting does not require database changes or an asset rebuild.

## Configure .env

Copy .env.example to .env next to artisan. This example uses HTTPS with
file-backed sessions and cache.

```dotenv
APP_NAME="PFA Laravel"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://mail.example.com/postfixadmin
APP_LOCALE=en

PFA_CONFIGURED=false
PFA_ALLOW_LOCAL_BACKUP=false

SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_COOKIE=pfa_laravel_session
SESSION_SECURE_COOKIE=true
CACHE_STORE=file
QUEUE_CONNECTION=sync

# Optional Redis settings
# REDIS_CLIENT=phpredis
# REDIS_HOST=127.0.0.1
# REDIS_PORT=6379
# REDIS_USERNAME=null
# REDIS_PASSWORD=null
# REDIS_DB=6
# REDIS_CACHE_DB=7
# REDIS_PREFIX=pfa-laravel:
```

- Set APP_URL to the public URL, including the subdirectory if applicable.
  Use APP_ENV=production and APP_DEBUG=false for a deployed site.
- Run php artisan key:generate on a new installation to populate APP_KEY.
  Preserve that key on updates so Laravel can read its encrypted values.
- APP_LOCALE sets Laravel's locale. PostfixAdmin loads its own language
  catalogs and uses its language selector.
- Set PFA_CONFIGURED=true once pfa-config/config.local.php is ready and its
  configured flag is true. Keep the PostfixAdmin database settings in that PHP
  file. Keep PFA_ALLOW_LOCAL_BACKUP=false on deployed sites.
- SESSION_LIFETIME is in minutes. Use a distinct SESSION_COOKIE for parallel
  deployments on the same hostname. SESSION_SECURE_COOKIE=true requires
  HTTPS. File-backed sessions and cache require write access to storage/.
  With QUEUE_CONNECTION=sync, Laravel jobs run without a separate worker.
- To use Redis for sessions and cache, uncomment the Redis settings in the
  same file and set SESSION_DRIVER=redis, SESSION_CONNECTION=default and
  CACHE_STORE=redis. Enable the PHP redis extension when using phpredis.
  Use free indices for REDIS_DB (sessions) and REDIS_CACHE_DB (cache). The
  example indices are placeholders. Set credentials if Redis requires them.
- If Laravel configuration is cached, run php artisan config:clear after
  changing .env.

## Rocky Linux and Apache httpd

These paths assume Laravel is installed at /var/www/html/postfixadmin.
For a parallel trial, use a separate directory and URL and adjust the
Alias, Directory, and APP_URL together.

Set the public URL in .env:

    APP_URL=https://mail.example.com/postfixadmin

Keep .env next to artisan. If the deployment user and PHP-FPM account
differ, use mode 640 and set the group to the one that lets the PHP-FPM
account read the file. Apply the same permissions to
pfa-config/config.local.php. When PHP-FPM runs as the file owner, mode 600
is sufficient. PHP-FPM also needs write access to storage/ and bootstrap/cache/.

In the HTTPS virtual host, retain the existing Alias and add the Directory
block for Laravel:

    Alias /postfixadmin /var/www/html/postfixadmin/public

    <Directory "/var/www/html/postfixadmin/public">
        Require all granted
        AllowOverride All
        DirectoryIndex index.php
    </Directory>

Ensure public/.htaccess exists and httpd loads rewrite_module. Check the
configuration and reload Apache:

    sudo httpd -M | grep rewrite_module
    sudo httpd -t && sudo systemctl reload httpd

Open /postfixadmin/login.php after reloading. Apache should route this URL
to public/index.php through the rewrite rules. If index.php itself returns
File not found, verify the Alias target and the path passed to PHP-FPM.
If index.php responds but login.php returns 404, check mod_rewrite and
whether Apache reads public/.htaccess.

To return to master in the same physical directory, restore the previous
application files and remove only the Laravel-specific Directory block.
Keep the original Alias, then run sudo httpd -t and reload httpd. Handle any
database changes separately according to the schema and backup plan.

## Work with an existing PostfixAdmin database

PFA Laravel reuses the existing PostfixAdmin database. It can replace the
PostfixAdmin web application after the database and integrations are checked.
Install PFA Laravel in a separate directory and point it at a backup or clone
first. Copy the applicable database, table-prefix and hook settings to
`pfa-config/config.local.php`.

PFA Laravel 4.1.0-rc.2 and the current branch target schema revision **1860**.
Open `/setup.php` to read the installed revision. The upgrade starts only when
you submit **Update schema** with the setup password or run the CLI worker.

| Starting database | Required action |
| --- | --- |
| PostfixAdmin [master at `ac6a4db`](https://github.com/postfixadmin/postfixadmin/blob/ac6a4db22fe770dfe06678a527881b6d7a6d399d/public/upgrade.php), revision 1859 | Apply revision 1860. It adds `fetchmail.validation_state`. |
| PostfixAdmin [4.0 branch at `99784a9`](https://github.com/postfixadmin/postfixadmin/blob/99784a9b0d7ddb5e19a415dfa75b79a3c8c0ac80/public/upgrade.php), revision 1852 or earlier | Upgrade directly with PFA Laravel. The worker applies the pending revisions through 1860 for the configured database engine. |
| Database already upgraded to 1860 | Skip the schema upgrade. |

Revision 1859 decodes HTML entities once in existing app-password and
TOTP-exception descriptions. It is skipped when the database already records
that revision. On MySQL and MariaDB it requires transactional tables.

Back up the database before upgrading it. Run schema maintenance from one
installation at a time and verify that other consumers support the upgraded
schema before sharing it. Test the login, mailbox list, and enabled integrations
on the clone before switching the web URL. Reverting the application files does
not undo database changes. Restore the database backup if a database rollback
is required.

For an explicitly planned CLI upgrade, run `php scripts/pfa-upgrade.php` from
the project root. The setup screen and CLI worker use the bundled PostfixAdmin
schema revisions.

## Integrations and maintenance

- [Domain DNS status](DOCUMENTS/DOMAIN-DNS-STATUS.md)
- [Additional scripts and hooks](ADDITIONS/README.md)
- [Vacation PHP transport](ADDITIONS/VIRTUAL_VACATION/PHP_README.md)
- [Translations](DOCUMENTS/Translations.md)
- [RSPAMD and DKIM hooks](DOCUMENTS/RSPAMD-DKIM-HOOKS.md)

The Vacation form reads the INI specified by `$CONF['vacation_config']`
(default `/etc/postfixadmin/vacation.ini`) to load reply intervals. If the
file exists, the PHP-FPM pool user needs read access. On Rocky Linux, for a
pool running as `apache`, check access and grant it only if needed:

```sh
runuser -u apache -- test -r /etc/postfixadmin/vacation.ini
setfacl -m u:apache:r-- /etc/postfixadmin/vacation.ini
runuser -u apache -- test -r /etc/postfixadmin/vacation.ini
```

Use the configured path and the actual pool user. The grant covers the
entire file, including any credentials it contains.

Run php artisan pfa:vacation-expire --dry-run to count expired autoresponses.
Remove --dry-run only when those entries should be deactivated. Configure any
cron jobs, Postfix transports, and external hooks separately.
