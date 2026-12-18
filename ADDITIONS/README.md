# PostfixAdmin integration tools

Run these optional PHP utilities from the root of an installed PFA Laravel
checkout. The maintenance scripts that use a database read the application's
connection settings and table mappings, including
`pfa-config/config.local.php`. Keep `ADDITIONS/` outside the web document root.

## Maintenance

The examples below preview changes. Add `--apply` to make the changes or pass
`--help` to see all options for a script.

### Clean up orphan Maildirs

| Script | What it cleans up |
| --- | --- |
| [cleanupdirs.php](cleanupdirs.php) | Orphan Maildirs and empty orphan domain directories |
| [pfa_maildir_cleanup.php](pfa_maildir_cleanup.php) | Orphan Maildirs and empty orphan domain directories |
| [mailbox_remover.php](mailbox_remover.php) | Orphan Maildirs, with a compressed backup required before deletion |
| [virtualmaildel.php](virtualmaildel.php) | Orphan Maildirs and their Sieve directories when using the domain layout |

Preview a cleanup and specify an archive directory when you need backups.

```bash
php ADDITIONS/cleanupdirs.php /home/vmail
php ADDITIONS/mailbox_remover.php /home/vmail --archive=/var/archive/mailboxes
```

Use the dedicated Maildir root. The default layout follows `domain_path`. Override it
with `--layout=domain` or `--layout=flat`. Candidates must contain
`cur`, `new` and `tmp`. Applying changes requires at least one registered
Maildir to match the selected root and layout. Run cleanup during a
maintenance window without concurrent provisioning or delivery to the
candidate directories. Any cleanup script accepts `--archive` with an existing
directory outside the Maildir root.

### Manage accounts and aliases

#### [Import mailboxes from CSV](import_users_from_csv.php)

Use headers
`user,password,domain` and optionally `name`, in any order. The script creates
missing domains and uses PFA's mailbox settings, password hashing and hooks.

```bash
php ADDITIONS/import_users_from_csv.php users.csv --quota=100 --defaultaliases
```

Quota is in MB and defaults to zero. Protect the CSV because it contains
plaintext passwords. Failed rows produce a nonzero exit status. Successful
rows remain, and reruns skip existing mailboxes. Previews for new domains
cannot perform checks that require the domain to exist.

#### [Import password hashes from a shadow export](convert-passwd-to-postfixadmin.php)

Use a protected file containing only the accounts selected for migration and
specify an existing active domain.

```bash
php ADDITIONS/convert-passwd-to-postfixadmin.php example.org /secure/selected.shadow
```

Supported hashes are MD5-crypt, bcrypt, SHA256-crypt and SHA512-crypt. Verify
support in your mail server. Locked accounts and empty passwords are skipped.
Unsupported formats such as yescrypt are counted and return a nonzero exit
status. The script refuses to apply the import if mailbox creation or password
hooks are configured.

#### [Create a domain-wide alias](mkeveryone.php)

The alias points to active
mailboxes. The default address is `everyone@domain`. Repeat `--ignore` to
exclude multiple addresses.

```bash
php ADDITIONS/mkeveryone.php example.org all@example.org --ignore=service@example.org
```

### Inspect the Postfix queue

Use [delete-mailq-by-domain.php](delete-mailq-by-domain.php)
with `--list` alone for counts by domain, or add `--domain` to preview deletion
by exact envelope recipient domain.

```bash
php ADDITIONS/delete-mailq-by-domain.php --list --domain=example.org
```

Listing uses `postqueue -j` (Postfix 3.1+). Applying deletion requires
`postsuper` permissions and `enable_long_queue_ids = yes`. With
`--include-mixed`, deleting a matching message also removes it for its
recipients in other domains.

## Fetchmail and Vacation

- **[Fetchmail](../scripts/fetchmail.php).** Set `postfixadmin_root` in the INI file or
  generate it with `--init-config --postfixadmin-root /path/to/pfa-laravel`.
  Explicit INI database settings take precedence. Use `--check-config` to
  validate the connection and executable.
- **[Vacation](../scripts/vacation.php).** Use `--check` for diagnostics and
  `--expire --dry-run` to count expired replies. The [old cron wrapper](vacation-cron.php)
  remains compatible. For external scripts and Postfix routing, see the
  [migration instructions](VIRTUAL_VACATION/PHP_README.md#14-upgrade-an-existing-installation).

## Hooks and mail server integrations

- **Mailbox and domain hooks.** Find the configuration options and examples
  for Maildir, Dovecot mail-crypt, Sieve and Roundcube in the
  [hook directory](HOOKS/README.md).
- **Permissions.** Set `basedir` and `trashbase` for Maildir hooks and run them
  as the Maildir owner. For each hook called via sudo, grant only the exact
  installed script path and target account. Keep privileged scripts in a
  root-owned location writable only by the administrator.
- **Rspamd DKIM.** See the installation paths, service accounts and sudoers
  examples in the [Rspamd DKIM guide](../DOCUMENTS/RSPAMD-DKIM-HOOKS.md).
- **Quota reporting.** The legacy `quota_usage.pl` utility has been removed.
  Check scheduled jobs that still call it. See the
  [Dovecot guide](../DOCUMENTS/DOVECOT.md) and the
  [Dovecot 2.4 example](../DOCUMENTS/examples/dovecot-2.4-local.conf).
- **Strict MX policy.** The standalone
  [postfix-strict-mx-policy](https://github.com/TrapoSAMA/postfix-strict-mx-policy)
  rejects recipient domains without an explicit MX record.

## Credits

Original utilities by Jared Bell (`cleanupdirs`), Stephen Fulton
(`pfa_maildir_cleanup`), Petr Znojemsky (`mailbox_remover`), George Vieira
(`virtualmaildel`), Joshua Preston (`mkeveryone`), Simone Piccardi (CSV import)
and David Goodwin (shadow import). The Maildir hook examples come from
Troels Arvin.
