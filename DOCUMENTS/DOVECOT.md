# Connect Dovecot to PFA Laravel

For Dovecot 2.4, start with the [2.4 guide](DOVECOT-2.4.md) and its
[configuration example](examples/dovecot-2.4-local.conf). The SQL snippets
below use the older Dovecot 2.x variable syntax. Keep them separate from
2.4 configuration files.

## Check the mail store

- Match the delivery path in [Postfix](POSTFIX_CONF.md) to the directory
  returned by Dovecot's user database. Check a real `mailbox.maildir` value
  before choosing the base path.
- Match the UID and GID to the mail owner. Replace `1001` in the examples.
- Check [password hash compatibility](HASHING.md) against `$CONF['encrypt']`
  before changing the default scheme. Require TLS for password authentication.

## Existing SQL installations before 2.4

For a MySQL installation using `dovecot-sql.conf`, these queries fetch the
password, mailbox home, quota limit and list of active users. Adapt the
connection settings separately and restrict access to the credentials.

```ini
password_query = SELECT username AS user, password FROM mailbox WHERE username = '%u' AND active = '1'
user_query = SELECT CONCAT('/var/mail/vmail/', maildir) AS home, 1001 AS uid, 1001 AS gid, CONCAT('*:bytes=', quota) AS quota_rule FROM mailbox WHERE username = '%u' AND active = '1'
iterate_query = SELECT username AS user FROM mailbox WHERE active = '1'
```

For PostgreSQL, review the [Postfix and Dovecot example](Postfix-Dovecot-Postgresql-Example.md).
These basic queries omit app passwords and IP exceptions. Check your
[authentication policy](SECURITY.md) before replacing an existing query.

## Separate SMTP access

Enable `$CONF['smtp_active_flag'] = 'YES';` in `pfa-config/config.local.php`
to expose the SMTP control. Postfix must use an authentication service that
checks `smtp_active`. In older Dovecot SQL queries, replace the active check
in both password and user lookups with this predicate for independent flags.

```sql
AND (('%s' = 'smtp' AND smtp_active = '1')
  OR ('%s' <> 'smtp' AND active = '1'))
```

This permits SMTP when `smtp_active` is set even if `active` is cleared.
If disabling a mailbox must block every service, also require `active = '1'`
for SMTP. Test both protocols after changing either flag.

## Display quota usage

The mailbox quota sets a limit. Dovecot updates the usage counters. For the
`quota2` dictionary in the 2.4 example, use these local settings.

```php
$CONF['quota'] = 'YES';
$CONF['used_quotas'] = 'YES';
$CONF['new_quota_table'] = 'YES';
```

Deliver a test message through Dovecot and compare the stored byte count
with the mailbox list. Check the dictionary connection and write permissions
if the counter stays unchanged.

Based on examples by Massimo Danieli, Sampsa Hario and David Goodwin.
