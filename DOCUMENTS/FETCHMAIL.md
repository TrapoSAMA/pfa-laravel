# PHP Fetchmail runner

The PHP runner replaces the bundled Perl runner in PFA-LARAVEL.

PostfixAdmin stores remote mail accounts in the fetchmail table. A scheduled CLI
process reads due rules and invokes the system Fetchmail executable. Install PHP
CLI 8.3 or later, Fetchmail and the PDO driver for MySQL, PostgreSQL or SQLite.
Use an unprivileged service account with a private writable runtime directory.

Run `php scripts/fetchmail.php --check-dependencies` to check the Fetchmail
binary, PHP functions and PDO drivers before creating the INI. The default
binary is `/usr/bin/fetchmail`. With an existing configuration, the command checks
the configured binary and PDO driver, the runtime directory and a read-only
database query. Use `--config PATH` for a different INI. The check returns a
nonzero status until the configuration and dependencies are ready.

## Create or import the configuration

Run `php scripts/fetchmail.php --init-config` to create
`/etc/postfixadmin/fetchmail.ini`. Use `--config PATH` to select a different
destination. The command creates a private file and refuses to overwrite an
existing file.

When run from a PostfixAdmin checkout, initialization detects its configuration
and records its path in `postfixadmin_root`, as with Vacation. Use
`--postfixadmin-root PATH` or the `POSTFIXADMIN_ROOT` environment variable to
choose a different installation. On each run, the worker reads the database
settings and table mapping from that installation. The service account must
be able to read its PostfixAdmin configuration. Explicit database settings in
the INI, including imported Perl settings, override the corresponding values
from PostfixAdmin.

The initializer reads `/etc/mail/postfixadmin/fetchmail.conf` first and then
`/etc/fetchmail-all/config`. Use `--legacy-config PATH` to replace the second
source, or `--no-import` to start from defaults. The importer accepts supported
settings assigned as quoted string literals. It reports line numbers when a
source contains unsupported Perl, such as variables, expressions or executable
statements. In that case initialize with `--no-import` and transfer the effective
settings manually. Keep the config readable by the service account and restrict
access to its database credentials.

For a standalone configuration or a dedicated database account, review `db_type` (`Pg`, `mysql` or `SQLite`), `db_host`, `db_name`,
`db_username`, `db_password` and the optional `db_port`. For SQLite, use an
absolute path to the existing database in `db_name`. Set `db_table` if the
installation uses a different physical table name. The server database account
needs SELECT and UPDATE on that table. Review `run_dir`, `fetchmail_binary` and
`dovecot_deliver` for local paths.

### Destination policy and credential encryption

Set `fetchmail_allowed_endpoints` in the shared PostfixAdmin configuration, or
`allowed_endpoints` in a standalone runner INI. Supply a comma-separated list
of approved DNS names and explicit ports, for example
`imap.example.org:993,pop.example.org:995`. Set the source port explicitly on
each rule. An empty allowlist blocks validation and polling. The policy trusts
the DNS for approved names. Use an outbound firewall for both the PHP web
service and the polling process to enforce your network boundary at connection
time. The runner accepts its built-in Dovecot delivery mode and rejects custom
MDA commands and raw Fetchmail options.

For authenticated credential encryption, generate a 32-byte binary key
outside the web root and database backup path. Install PHP sodium and restrict
key-file reads to the web and polling service accounts. Set
`fetchmail_password_key_file` in the shared configuration and
`password_key_file` in a standalone runner INI. Upgrade all consumers of the
shared Fetchmail table before enabling encryption. Legacy credentials remain
readable and are encrypted when re-entered and saved. Archive the key
separately from database backups. The 255-character database field supports
up to 146 bytes of password data with encryption enabled.

Run `php scripts/fetchmail.php --check-config --config PATH` as the service
account. It checks configuration, the Fetchmail executable, the PDO connection
and the rule-selection query without polling a mailbox or updating a rule.

## Create a rule

In **Fetch Email**, choose the local destination mailbox and enter the remote
server and user. Enter the password exactly as supplied by the provider.
Preserve any quote or other special character that is part of the password.

- Choose IMAP or POP3. With **SSL** selected, the usual ports are 993 for
  IMAP and 995 for POP3. Leave **Port** at `0` to use the default, or enter a
  custom port beside the protocol and SSL options.
- With IMAP, leave **Folder** blank for the inbox or enter the exact remote
  folder name. Leave it blank for POP3.
- By default, Fetchmail selects new messages. In IMAP, messages already
  marked as read are skipped. Turn on **Fetch all** if the rule should also
  retrieve messages already marked as read.
- **Keep** controls whether successfully retrieved messages remain on the
  remote server. Enable it for an initial test if you want to preserve the
  originals. It does not change which messages the rule selects.

The existing MTA and Dovecot delivery modes are available. The custom MDA and
extra options fields contain raw Fetchmail configuration. Enable their editing
only for trusted users.

## Validate a connection from the administration list

Back up the database and run `php scripts/pfa-upgrade.php` from the installation
directory to apply revision 1860, which adds `fetchmail.validation_state`.
Then enable the built-in connection check in `pfa-config/config.local.php`:

~~~php
$CONF['fetchmail_validation_enabled'] = 'YES';
~~~

In **Actions**, choose **Validate connection** for a saved rule. The check
tests the IMAP or POP3 connection and authentication without downloading
messages or changing **Last attempt**. A successful check sets the rule to
**Active**. The status button then lets an editor pause or re-enable it.

New rules and rules with changed connection settings need validation. If
authentication is rejected during a scheduled poll, the rule is deactivated
and needs another successful check. The PHP runner skips unvalidated rules
when connection validation is enabled. For a standalone INI that does not read the
PostfixAdmin configuration, set `require_validation = "YES"` as well.

**View details** shows the validation diagnostic and the Fetchmail exit code
when available. If the provider requires an app password, enter that
credential in **Password**. For configured OAuth providers, complete authorization in the web portal
before testing the saved rule from the CLI. Rules with custom raw Fetchmail
options are outside the built-in check.

## CLI and web validation

Use the installed scripts/fetchmail.php entry point with Composer dependencies.
If cron uses a standalone copy, change the command to the installed script and
keep the existing INI. Verify the configuration under the cron account before
switching. The working directory does not matter. Never run both copies.

With inherited settings, bootstrap = light loads Laravel environment, cached
configuration and console context. Set bootstrap = full in fetchmail.ini if
your local configuration requires application providers.

- --check runs the dependency and database checks. The existing
  --check-dependencies and --check-config commands remain available.
- --fix creates a missing runtime directory and checks dependencies. It can
  reset an existing directory to 0700 only for an absolute canonical path
  named fetchmail or fetchmail-php owned by the caller. Run as the cron
  account. It never changes owners, database records or the INI.
- --test ID checks a saved rule even when inactive or not due. It does not
  deliver mail, change activation or record an attempt. OAuth requires a
  previous browser authorization and may rotate an encrypted refresh token.
  Success returns 0 and failure returns 1.

## Runtime directory

New configurations default to `/var/lib/postfixadmin/fetchmail`. Use
`--init-config --run-dir /absolute/path` to override the default or an imported
path. Initialization, configuration checks and polling create a missing run
directory with mode 0700 under the invoking account. Existing permissions
and configured paths are preserved. Use persistent storage for retrieval history.

Use the account that runs the cron job. It can be the PHP account
(`apache` on typical RHEL-family and Fedora systems, `www-data` on Debian
and Ubuntu) or another service account. No user named `fetchmail` is required.
The web form does not read `fetchmail.ini`. If an existing job runs as
`root`, check access as root without granting the web account access.
Prefer an unprivileged account for polling.

For an existing INI, run the following as root from the project directory.
Set `runner` to the actual cron account and `ini` to the configured path.
Grant read access only if needed. This exposes the entire INI to that account.

~~~sh
runner=apache
ini=/etc/postfixadmin/fetchmail.ini
runuser -u "$runner" -- test -r "$ini" || setfacl -m "u:$runner:r--" "$ini"
runuser -u "$runner" -- test -r "$ini" && echo OK
~~~

If the runner cannot create a missing `run_dir` under its parent, create it
as root using the path from the INI. Then verify the configuration and
dependencies as the runner.

~~~sh
run_dir=/var/lib/postfixadmin/fetchmail
test -d "$run_dir" || install -d -m 0700 -o "$runner" -g "$(id -gn "$runner")" "$run_dir"
runuser -u "$runner" -- php scripts/fetchmail.php --config "$ini" --check-config
runuser -u "$runner" -- php scripts/fetchmail.php --config "$ini" --check-dependencies
~~~

## Schedule the runner

Use an unprivileged account that can read the PHP file and the INI, read the
PostfixAdmin configuration when inherited, query and update the Fetchmail
table, and write in `run_dir`. When invoked through PHP, the script only
needs to be readable by that account.

Choose one scheduling method. The cron schedule controls when the runner
wakes up. The rule's **Poll interval** controls when that rule is due, so a
rule is processed on the next scheduled run after its interval has elapsed.

### User crontab

Run `crontab -e` as the user that will run Fetchmail. This example checks
for due rules every five minutes:

~~~cron
*/5 * * * * /usr/bin/php /var/www/pfa-laravel/scripts/fetchmail.php
~~~

### System cron file

For a centrally managed schedule, create `/etc/cron.d/postfixadmin-fetchmail`
owned by root with mode `0644`. The extra field after the schedule names
the runner account. Replace `apache` with the selected user. This example checks every
fifteen minutes:

~~~cron
*/15 * * * * apache /usr/bin/php /var/www/pfa-laravel/scripts/fetchmail.php
~~~

In both examples, use the actual paths to your PHP CLI and `fetchmail.php`.
The runner uses a lock to prevent overlapping PHP runs.

If the installation still schedules the old Perl script, remove that entry and let any current run finish before enabling PHP.

## Check polling and delivery

The worker records its polling time as **Last attempt**. That time shows
the rule was processed. Delivery is confirmed separately by the local mail
server or the destination mailbox.

On hosts with systemd, view recent runner and Fetchmail messages together:

~~~sh
journalctl -t fetchmail-all -t fetchmail -n 50 --no-pager
~~~

On hosts using a mail log, check the equivalent entries in `/var/log/mail.log`
or `/var/log/maillog`. Inspect local Postfix or Dovecot delivery logs to
confirm that the destination mailbox received the message. The runner's
syslog tag is `fetchmail-all` and the Fetchmail binary uses `fetchmail`.

For example, `3 messages (3 seen)` followed by exit code `1` means all
three messages were already read and no eligible messages were retrieved.
That is expected with **Fetch all** disabled. For a delivery test, send a new
message to the remote inbox and leave it unread. Exit code `3` means the
remote server rejected authentication. See the
[Fetchmail exit codes](https://www.fetchmail.info/fetchmail-man.html#EXIT-CODES)
for the other statuses.

## Mailbox self-service

Mailbox access is disabled by default. To enable it, set the following in
config.local.php and replace the example endpoint with an approved server.

~~~php
$CONF['fetchmail'] = 'YES';
$CONF['user_fetchmail'] = 'YES';
$CONF['fetchmail_validation_enabled'] = 'YES';
$CONF['fetchmail_allowed_endpoints'] = 'imap.example.org:993';
~~~

The mailbox portal shows Fetchmail on the dashboard and menu. A signed-in
user can create, validate, edit, pause, resume, export and remove rules for
their own destination mailbox. The server sets the destination from the
session. Domain administrators manage rules in their assigned domains.
Global administrators can view all domains. Ownership follows the destination
mailbox regardless of who created the rule. Disabling user_fetchmail removes
self-service access and leaves existing scheduled rules intact.

Use IMAP or POP3 and an allowed server and port. Port zero selects the
protocol default with or without TLS. Both portals hide the password for a
configured OAuth endpoint. Save the rule and select Validate connection.
The existing cron and database schema serve both portals.

## Optional OAuth for IMAP

Enable this only on a Laravel-managed poller. Older PHP and Perl runners cannot
interpret the OAuth references stored in src_password. Do not run them against
these rules. No schema migration is needed. Keep the standard Fetchmail binary
installed. Run getmail6 as an unprivileged account with access to local sendmail
or the configured Dovecot delivery executable. This implementation uses the
Debian/Ubuntu CA bundle at /etc/ssl/certs/ca-certificates.crt.

Register a web application for each provider in use. Register the exact external
HTTPS callback URL including any installation prefix. Grant delegated IMAP
access and offline access. Google additionally uses verified email identity.
Configure the following in config.local.php, merging the endpoints with the
existing allowlist. Restrict outbound traffic to authorized destinations.

~~~php
$CONF['fetchmail_validation_enabled'] = 'YES';
$CONF['fetchmail_allowed_endpoints'] = 'imap.gmail.com:993,outlook.office365.com:993';
$CONF['fetchmail_password_key_file'] = '/etc/postfixadmin/fetchmail.key';
$CONF['fetchmail_oauth_file'] = '/etc/postfixadmin/fetchmail-oauth.json';
$CONF['getmail_binary'] = '/usr/bin/getmail';
~~~

Example JSON outside the web root, readable only by the web and polling accounts:

~~~json
{
  "callback": "https://mail.example.org/postfixadmin/fetchmail-oauth.php",
  "token_dir": "/var/lib/postfixadmin/oauth",
  "google": {"client_id": "REPLACE", "client_secret": "REPLACE"},
  "microsoft": {"client_id": "REPLACE", "client_secret": "REPLACE"}
}
~~~

The web and cron processes need the same private, writable token directory and
the same 32-byte password key. Keep encrypted credential files readable by
both accounts, including after renewal. Keep the key separate from backups.
A standalone INI must set oauth_file, getmail_binary, password_key_file,
allowed_endpoints and require_validation = "YES". Use a private persistent
run_dir for getmail delivery history. Install PHP sodium and cURL with IMAPS.

Run **php scripts/fetchmail.php --check-dependencies** to check the installed
getmail major version. It is optional when OAuth is disabled. With the OAuth
file configured, IMAP over TLS on port 993 at imap.gmail.com, imap.googlemail.com
or outlook.office365.com uses the corresponding provider during validation.
Include every permitted endpoint explicitly. Leave the password empty for new
OAuth rules. Existing password rules retain their polling method until a
successful OAuth conversion. Use the remote email address as username.

**Validate connection** checks getmail6 before redirecting. The provider handles
MFA. Return in the same browser session within ten minutes. Only successful
IMAP authentication activates a new rule. The scheduled poll rechecks getmail6
and refreshes the token without browser interaction. A revoked grant pauses
the rule until validation succeeds again. Temporary failures are retried on the
next eligible poll. The normal setting searches UNSEEN and tracks downloaded
messages. Fetch all with keep enabled can deliver duplicates on successive runs.
Test first with a dedicated mailbox and keep enabled.
