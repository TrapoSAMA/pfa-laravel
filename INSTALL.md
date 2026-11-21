# Install and upgrade PFA Laravel

## Install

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
