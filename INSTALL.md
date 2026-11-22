# Install and upgrade PFA Laravel

## Install from a release ZIP

Extract the ZIP into a separate directory on the target server. The ZIP includes
the Composer production dependencies and compiled assets in public/build.
Use PHP 8.4 with the PDO MySQL driver. Copy .env.example to .env, configure
APP_URL and APP_DEBUG=false, and run php artisan key:generate on a new
installation. Keep the existing key when updating Laravel.

Follow the database configuration and web server steps below. In particular,
point the web server at public/ and give the application account write access
to storage/ and bootstrap/cache/. Review the existing PostfixAdmin schema before
running any upgrade. The ZIP includes schema revisions through 1858.

## Install from source

Use PHP 8.4 with Composer and the PDO MySQL driver. Install the dependencies
from the project root with composer install. Create .env from .env.example if
needed and run php artisan key:generate for a new installation. Keep the
existing APP_KEY when updating an installation.

Set APP_URL to the deployment URL. Create pfa-config/config.local.php to
override the defaults in pfa-config/config.inc.php. Configure the existing
PostfixAdmin database there with the database_type, database_host,
database_user, database_password, database_name and, when needed,
database_port, database_prefix and database_tables settings. Use database_type
mysqli for the local MySQL deployment. Keep the file private and readable by
the web and CLI service accounts. Set the PostfixAdmin configured flag in pfa-config/config.local.php and
PFA_CONFIGURED in .env once configuration is in place.

Install Node.js 22.12 or newer in the Node 22 series and run npm ci followed by
npm run build from the project root. Deploy the generated public/build directory
with the application. Rebuild it when the frontend sources or dependencies change.

Point the web server at public/ and allow Laravel to write to storage/ and
bootstrap/cache/. Disable APP_DEBUG for deployments. The local WSL demo
listens at http://localhost:8086/. For a standalone development instance,
use php artisan serve --host=127.0.0.1 --port=8086 if that port is available.
Use php8.4 in place of php on the local WSL installation.

## Triton (Rocky Linux and Apache httpd)

These paths assume Laravel is installed at /var/www/html/postfixadmin.
For a parallel trial, use a separate directory and URL and adjust the
Alias, Directory, and APP_URL together.

Set the public URL in .env:

    APP_URL=https://triton.edcom.cl/postfixadmin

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

The application reuses the PostfixAdmin schema. Back up the database before
upgrading it and verify that all consumers of a shared database support the
target schema. Review the setup screen at /setup.php before starting a
PostfixAdmin schema upgrade. The setup flow uses the configured setup password.
The PHP CLI upgrade worker can be run as php scripts/pfa-upgrade.php from the
project root for an explicitly planned schema update. Use this worker or the
web setup flow for the PostfixAdmin tables. Laravel's default migrations and
Composer setup shortcut serve a different schema.

## Integrations and maintenance

- [Domain DNS status](DOCUMENTS/DOMAIN-DNS-STATUS.md)
- [Additional scripts and hooks](ADDITIONS/README.md)
- [Vacation PHP transport](VIRTUAL_VACATION/PHP_README.md)
- [Translations](DOCUMENTS/Translations.md)
- [RSPAMD and DKIM hooks](DOCUMENTS/RSPAMD-DKIM-HOOKS.md)

Run php artisan pfa:vacation-expire --dry-run to count expired autoresponses.
Remove --dry-run only when those entries should be deactivated. Configure any
cron jobs, Postfix transports, and external hooks separately.
