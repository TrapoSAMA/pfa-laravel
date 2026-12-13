# Connect OpenDKIM to PFA Laravel

This example uses OpenDKIM 2.11.x with OpenDBX and MySQL. Check your build
for SQL support. For Rspamd, see [DKIM hooks](RSPAMD-DKIM-HOOKS.md).

## Enable key management

Set the following in `pfa-config/config.local.php`.

```php
$CONF['dkim'] = 'YES';
```

Leave `$CONF['dkim_all_admins']` at `'NO'` for global administrators only.
Set it to `'YES'` to delegate key and signing table management to domain
administrators within their assigned domains.

## Connect the signing tables

Adapt the following entries in `/etc/opendkim.conf`. Replace the connection
placeholders and adjust table names if your installation uses a prefix.
Restrict access to the file and use a database account with read access
only to the required data, including the private key.

```text
SigningTable dsn:mysql://{USER}:{PASSWORD}@{HOST}/{DATABASE}/table=dkim_signing?keycol=author?datacol=dkim_id
KeyTable     dsn:mysql://{USER}:{PASSWORD}@{HOST}/{DATABASE}/table=dkim?keycol=id?datacol=domain_name,selector,private_key
```

## Verify signing

Create a domain key and associate a sender with it in the signing table.
Publish the public key at `<selector>._domainkey.<domain>` in DNS.
Send a message through the signing service and check the receiving server's
DKIM result, domain and selector.

Based on Fredrik Falk's OpenDKIM guide.
