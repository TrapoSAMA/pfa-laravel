# Install and upgrade PFA Laravel

## Install from a release ZIP

Use these steps for a **new installation**. For an upgrade, preserve the
existing `.env`, `APP_KEY`, `pfa-config/config.local.php` and hooks. Follow
the [upgrade checklist](DOCUMENTS/UPGRADE.md) before touching a shared database.

### 1. Prepare the application

Extract the release ZIP into a separate directory. It contains the compiled
assets and Composer lock file. Run the following commands from the directory
containing `artisan` as the deployment account. Use Bash, PHP 8.3, 8.4 or 8.5
(CLI and web), and the PDO driver for MySQL/MariaDB, PostgreSQL or SQLite.
See [installer requirements](#run-the-installer) for Composer options.

```sh
bash ./install.sh
```

This installs production dependencies and prepares Laravel's runtime
directories. If `.env` is absent, the installer copies `.env.example` with
owner-only permissions and generates `APP_KEY`. It preserves an existing
`.env` byte for byte. On first run the installer stops after creating the file so you can customize
it and complete Setup in your browser. With an existing `.env` the same command
installs dependencies from the lock file, clears Laravel caches and checks the
installation. Neither path applies database revisions automatically.

### 2. Configure the environment and web server

- Edit `.env` next to `artisan`. Replace `APP_URL` with the actual public
  HTTPS URL, including any subdirectory. Password recovery uses this URL.
  Check `APP_TIMEZONE` and leave `PFA_CONFIGURED=false` until step 3.
  See the [complete template](#configure-env) for logging, sessions and Redis.
- Verify that `APP_KEY` is populated. If you manually copied the template
  for a **new** installation and the key is empty, run `php artisan key:generate`.
  On an upgrade, restore the original key from your backup.
- Serve only `public/` over HTTPS. Restrict access to Setup during installation.
  The template requires HTTPS for session cookies. Give the PHP service write
  access to `storage/` and `bootstrap/cache/`. Both CLI and web accounts must
  be able to read `.env` and `pfa-config/config.local.php`. See the
  [Apache example](#rocky-linux-and-apache-httpd) for permissions and routing.

### 3. Connect PostfixAdmin

Create an empty database and an account able to create and update its schema.
For a populated database, first read [existing database guidance](#work-with-an-existing-postfixadmin-database).
Create `pfa-config/config.local.php` with the connection details. This example
uses MySQL or MariaDB. Replace the placeholders before continuing.

```php
<?php
$CONF['database_type'] = 'mysqli';
$CONF['database_host'] = 'localhost';
$CONF['database_name'] = 'postfix';
$CONF['database_user'] = 'postfix';
$CONF['database_password'] = 'REPLACE_WITH_DATABASE_PASSWORD';
$CONF['encrypt'] = 'php_crypt';
$CONF['configured'] = true;
```

For PostgreSQL use `pgsql`. For SQLite use `sqlite` and set `database_name`
to the absolute path of an empty file outside the web root. Create it first
and allow PHP to write to the file and its directory. Omit host, username and
password for SQLite. Review `database_port`, `database_prefix` and
`database_tables` in `pfa-config/config.inc.php` if you need overrides.
Keep database credentials, SMTP delivery settings and hooks in the local PHP file.

Review these settings before creating accounts:

| Setting | Where to set it | Purpose |
| --- | --- | --- |
| `APP_KEY` | `.env` | Laravel encryption key generated on first install. Preserve it on upgrades. |
| `$CONF['encrypt']` | `pfa-config/config.local.php` | [Password hashing method](DOCUMENTS/HASHING.md). Match the mail server and any existing installation before saving passwords. |
| `$CONF['setup_password']` | `pfa-config/config.local.php` | Paste the hash generated in step 4 to authorize maintenance. |
| `$CONF['fetchmail_password_key_file']` | `pfa-config/config.local.php` | Path to the separate key file if using [Fetchmail encryption](DOCUMENTS/FETCHMAIL.md). |

Set `PFA_CONFIGURED=true` in `.env`. Clear cached configuration and confirm
the effective time zone.

```sh
php artisan config:clear && php artisan config:show app.timezone
```

### 4. Initialize the schema and create the first administrator

1. Open `/setup.php` under the configured application URL. Select
   **Generate setup_password hash** after entering a unique setup password
   twice. Save the generated hash as `$CONF['setup_password']` in
   `pfa-config/config.local.php` using single quotes. Reload Setup.
2. Confirm the database connection. For a new database, enter the setup
   password and select **Update schema**.
   Confirm that Setup reports the [target revision](#work-with-an-existing-postfixadmin-database).
3. Under **Add a global administrator**, enter the setup password, the
   administrator email address and a separate account password twice.
   See the [administrator guide](DOCUMENTS/SUPERADMIN.md) for details.

### 5. Verify the installation

```sh
bash ./install.sh
```

Check for `passed the installation checks`. Sign in at `/login.php` with
the administrator account and open the domain list. If login returns to
the form, verify HTTPS, the cookie settings and session directory permissions.
Review `storage/logs/` and the PHP service logs for errors. Keep Setup restricted
and back up both local configuration files with the database. Review
[integrations and maintenance](#integrations-and-maintenance) before enabling
scheduled jobs.

### Updating an existing installation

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

Use the [same installation sequence](#install-from-a-release-zip) with
a matching prebuilt `public/build/` directory in the checkout before opening
Setup. For a release tag, copy those assets from the corresponding release ZIP.
For development dependencies, use `bash ./install.sh --dev` in step 5.
Review the production defaults before using a local HTTP development server.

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

The first installation uses the following [.env.example](.env.example).
The generated `.env` contains a unique key in place of the empty `APP_KEY`.
Edit only the local file. Keep it out of version control.

```dotenv
APP_NAME="PFA Laravel"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://mail.example.com/postfixadmin
APP_TIMEZONE=UTC
APP_LOCALE=en
APP_FALLBACK_LOCALE=en

PFA_CONFIGURED=false
PFA_ALLOW_LOCAL_BACKUP=false

LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=warning

SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_COOKIE=pfa_laravel_session
SESSION_SECURE_COOKIE=true
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null

CACHE_STORE=file
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local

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
- New installations start with `APP_TIMEZONE=UTC` from `.env.example`. To use
  local time, set an IANA time zone such as `APP_TIMEZONE=America/Santiago`
  in `.env`. This setting applies to both web requests and Artisan commands.
  On upgrades, add `APP_TIMEZONE=UTC` to retain the previous behavior. If
  omitted, Laravel uses PHP's default time zone, which can differ between
  PHP-FPM and the CLI.
- After changing the time zone, run `php artisan config:clear` and verify it
  with `php artisan config:show app.timezone`. Existing DNS check timestamps
  stay unchanged until the next [DNS check](DOCUMENTS/DOMAIN-DNS-STATUS.md).
  Run `php artisan pfa:domain-dns-check` to refresh them immediately.
- Keep the generated `APP_KEY` on updates so Laravel can read encrypted values.
- The default log stack writes warnings and higher severity messages to
  `storage/logs/laravel.log`. Set `LOG_LEVEL` to adjust verbosity.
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

PFA Laravel 4.1.0-rc.3 and the current branch target schema revision **1860**.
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
