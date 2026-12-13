# Protect a PFA Laravel installation

## Web server and files

Serve only `public/` over HTTPS. Keep `APP_DEBUG=false` and restrict
`/setup.php` to maintenance operators. Protect `.env`, `pfa-config/config.local.php`,
database maps and backups from public access.

Give the PHP service account write access to `storage/` and `bootstrap/cache/`.
Keep application code and privileged [hook scripts](../ADDITIONS/HOOKS/README.md)
under deployment control. See [installation permissions](../INSTALL.md).

## Database accounts

Use separate credentials for each service. Match privileges to the queries
you actually enable.

| Service | Access to plan for |
| --- | --- |
| Postfix | Read the columns used by [lookup maps](POSTFIX_CONF.md) |
| Dovecot | Read authentication and mailbox data, plus writes for quota tracking or password migration if enabled |
| Vacation responder | Read alias and vacation data and record notifications in `vacation_notification` |
| PFA Laravel | Read and update application data |
| Schema maintenance | Create and alter schema objects required by the [upgrade](UPGRADE.md) |

## Web and mail authentication

Enabling TOTP for web sign-in does not change SMTP, IMAP or POP authentication.
Before rolling out a new policy, keep a tested [recovery path](MFA.md).

1. Review [Dovecot authentication](DOVECOT.md) and the
   [PostgreSQL example](Postfix-Dovecot-Postgresql-Example.md). Check how each
   service handles app passwords, IP exceptions and disabled accounts.
2. If webmail shares TOTP secrets, review the
   [Roundcube example](../ADDITIONS/HOOKS/sync-roundcubemail-totp.php).
   `$CONF['mailbox_post_TOTP_change_secret_script']` receives the username and
   domain as arguments. Standard input contains the secret followed by a NUL
   byte, or a single NUL byte when disabled. Never log that input.
3. Enable the features you support in `pfa-config/config.local.php`.

   ```php
   $CONF['totp'] = 'YES';
   $CONF['app_passwords'] = 'YES';
   ```

4. With a test account, verify web sign-in, mail client access and rejection
   of a revoked app password. Test connections outside any allowed IP range.
