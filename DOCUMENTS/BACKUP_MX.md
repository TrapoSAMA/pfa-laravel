# Configure a backup MX with MySQL

A backup MX accepts mail for relay to the primary server. Mark the relevant
domains as backup MX in PFA Laravel and check the route to the primary server.

> **Recipient validation matters.** The lookup below checks domains only.
> Use `relay_recipient_maps` synchronized with the primary server or evaluate
> `reject_unverified_recipient` before accepting traffic. Accepting unknown
> recipients can generate backscatter.

## Separate relay and local domains

In `main.cf`, merge the relay map with any existing relay sources.

```ini
relay_domains = proxy:mysql:/etc/postfix/sql/mysql_relay_domains.cf
```

Use the following backup MX variant of `mysql_relay_domains.cf`. If your
[Postfix configuration](POSTFIX_CONF.md) already selects relays by transport,
combine the criteria according to your routing policy.

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT domain FROM domain WHERE domain = '%s' AND active = '1' AND backupmx = '1' AND domain != 'ALL'
```

Protect the credentials and use the corresponding local-domain query in
`mysql_virtual_domains_maps.cf` to prevent overlap.

```ini
query = SELECT domain FROM domain WHERE domain = '%s' AND active = '1' AND backupmx = '0' AND domain != 'ALL'
```

## Verify routing

Replace `example.org` with a backup domain. The first lookup should return
the domain and the second should return nothing.

```sh
postmap -q example.org mysql:/etc/postfix/sql/mysql_relay_domains.cf
postmap -q example.org mysql:/etc/postfix/sql/mysql_virtual_domains_maps.cf
```

Run `postfix check`, review diagnostics and reload Postfix. Test delivery to
a valid recipient and confirm rejection of an unknown recipient during SMTP.

Based on the original guide by Mischa Peters. Copyright (c) 2002-2005 High5!
See the [license](../GPL-LICENSE.TXT).
