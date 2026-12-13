# Frequently asked questions

## Why is a new mailbox missing on disk?

PFA Laravel saves the mailbox record in the database. Depending on your
delivery configuration, the mail server may create the directory on first
delivery. Send a test message and check the delivery log and the configured
mail path. For immediate provisioning, review the
[post-creation hook](../ADDITIONS/HOOKS/postfixadmin-mailbox-postcreation.sh).

## Why do files remain after I delete a mailbox?

Deleting the database record leaves the mail store intact by default.
Check your retention policy and backups before enabling
`$CONF['mailbox_postdeletion_script']`. Review the
[deletion example](../ADDITIONS/HOOKS/postfixadmin-mailbox-postdeletion.sh)
and test its path handling on a disposable mailbox.

## How do I run a hook as another user?

See the [hook contracts](../ADDITIONS/HOOKS/README.md). If the hook needs
`sudo`, use `visudo` to grant the PHP service account access to that specific
script as the mail user. Adapt both accounts and the installed path.

```text
www-data ALL=(vmail) NOPASSWD: /usr/local/bin/postfixadmin-mailbox-postcreation.sh
```

Keep the script and its parent directory outside the web account's write access.
Configure the matching command in `pfa-config/config.local.php`.

```php
$CONF['mailbox_postcreation_script'] = 'sudo -u vmail /usr/local/bin/postfixadmin-mailbox-postcreation.sh';
```

## Why does a valid address fail validation?

Check the spelling and DNS resolution from the application host. On non-Windows
hosts the domain check looks for AAAA, A or MX records. An NS-only result
passes with a warning. For an isolated domain without DNS, you can disable
this check globally in `pfa-config/config.local.php`.

```php
$CONF['emailcheck_resolve_domain'] = 'NO';
```

## Where should I look for errors?

Start with the Laravel logging channel configured in `.env`. For file channels,
look in `storage/logs/`. PHP's `error_log()` can also write to the PHP-FPM,
web server or system log. Match entries by request time and keep
`APP_DEBUG=false` in production.
