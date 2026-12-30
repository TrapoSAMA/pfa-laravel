# Postfix SQL maps for PFA Laravel

Run `postconf -m` to check for `mysql` and `proxy`. For PostgreSQL, see
[Postfix and Dovecot with PostgreSQL](Postfix-Dovecot-Postgresql-Example.md).
These examples assume the default table names, `domain_path = YES` and
`domain_in_mailbox = NO`. Compare the stored mail paths with your delivery agent.

## Generate the MySQL files

Run the [map generator](examples/postfix-mysql-maps.sh) from the project root.
It reads the templates below and prompts for connection details.

```sh
bash DOCUMENTS/examples/postfix-mysql-maps.sh
```

Review the files in the private temporary directory it prints. Install only
the maps you use under `/etc/postfix/sql/`. Allow the Postfix lookup service
to read them and protect the database password. Remove temporary copies
after installation.

## Configure virtual delivery

Merge these settings into `main.cf`. The alias domain lookups cover individual
addresses, catch-all aliases and mailboxes on the target domain.

```ini
virtual_mailbox_domains = proxy:mysql:/etc/postfix/sql/mysql_virtual_domains_maps.cf
virtual_alias_maps =
   proxy:mysql:/etc/postfix/sql/mysql_virtual_alias_maps.cf,
   proxy:mysql:/etc/postfix/sql/mysql_virtual_alias_domain_maps.cf,
   proxy:mysql:/etc/postfix/sql/mysql_virtual_alias_domain_catchall_maps.cf
virtual_mailbox_maps =
   proxy:mysql:/etc/postfix/sql/mysql_virtual_mailbox_maps.cf,
   proxy:mysql:/etc/postfix/sql/mysql_virtual_alias_domain_mailbox_maps.cf
```

For direct virtual delivery, set `virtual_mailbox_base` to the mail root
(for example, `/var/mail/vmail`). For LMTP, see [Dovecot](DOVECOT.md).

### Optional transport routing

Enable `$CONF['transport']` and review `$CONF['transport_options']` in
`pfa-config/config.local.php`. Select the transport-aware query in
`mysql_virtual_domains_maps.cf` to exclude relay domains from local delivery.
For routing by backup flag, see [backup MX](BACKUP_MX.md).

```ini
relay_domains = proxy:mysql:/etc/postfix/sql/mysql_relay_domains.cf
transport_maps = proxy:mysql:/etc/postfix/sql/mysql_transport_maps.cf
```

### Optional authenticated submission

Configure the Dovecot authentication socket and these `main.cf` settings.
Adapt the restrictions to your sender policy. The mailbox lookup below
allows a login to send as its own mailbox address.

```ini
smtpd_sasl_path = private/auth
smtpd_sasl_type = dovecot
smtpd_sasl_authenticated_header = yes
```

```ini
smtpd_sender_login_maps = proxy:mysql:/etc/postfix/sql/mysql_mailbox_maps.cf
smtpd_sasl_auth_enable = no
smtpd_relay_restrictions = permit_mynetworks permit_sasl_authenticated reject_unauth_destination
smtpd_restriction_classes = submission_recipient_checks, submission_sender_checks
submission_recipient_checks = reject_unknown_recipient_domain,permit_sasl_authenticated,reject_unauth_destination
submission_sender_checks = reject_sender_login_mismatch
submission_client_checks = permit_sasl_authenticated,reject_unauth_destination
```

Merge the submission service into `master.cf`. Check that TLS is configured.

```ini
submission inet n      -       n       -       -       smtpd
        -o syslog_name=postfix/submission
        -o stress=
        -o smtpd_sasl_auth_enable=yes
        -o smtpd_delay_reject=no
        -o smtpd_etrn_restrictions=reject
        -o smtpd_helo_restrictions=
        -o smtpd_client_restrictions=$submission_client_checks
        -o smtpd_sender_restrictions=$submission_sender_checks
        -o smtpd_recipient_restrictions=$submission_recipient_checks
        -o smtpd_tls_security_level=encrypt
```

## Verify the maps

Replace the examples with a local domain and mailbox. Expect the domain
and the relative mailbox path respectively.

```sh
postmap -q example.org mysql:/etc/postfix/sql/mysql_virtual_domains_maps.cf
postmap -q user@example.org mysql:/etc/postfix/sql/mysql_virtual_mailbox_maps.cf
```

Test aliases and unknown recipients, run `postfix check` and review any
diagnostics before reloading Postfix.

## MySQL templates

Each heading names one generated file. Choose only one active query per map.
The quota lookup is optional and requires a consumer that supports it.

### `mysql_mailbox_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT username FROM mailbox WHERE username = '%s' AND active = '1'
```

### Address aliases since revision 1864

Use the direct queries below for new installations. The old
`SELECT goto FROM alias WHERE address='%s' AND active='1'` lookup remains
available through a temporary compatibility view. Postfix combines multiple
rows. Do not add LIMIT 1 or set expansion_limit to 1 on these maps.
Grant the lookup user SELECT on both tables and use the configured table names.
Compare the old and new maps with `postmap -q sales@example.org mysql:/path/to/map.cf`
using an active alias with several recipients, then check an inactive alias.
The direct maps work independently of the view.

### `mysql_virtual_alias_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT d.destination FROM alias_base a JOIN alias_destination d ON d.address=a.address WHERE a.address='%s' AND a.active='1'
#expansion_limit = 100
```

### `mysql_virtual_alias_domain_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT d.destination FROM alias_domain ad JOIN alias_base a ON a.address=CONCAT('%u', '@', ad.target_domain) JOIN alias_destination d ON d.address=a.address WHERE ad.alias_domain='%d' AND a.active='1' AND ad.active='1'
```

### `mysql_virtual_alias_domain_catchall_maps.cf`

```ini
# handles catch-all settings of target-domain
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query  = SELECT d.destination FROM alias_domain ad JOIN alias_base a ON a.address=CONCAT('@', ad.target_domain) JOIN alias_destination d ON d.address=a.address WHERE ad.alias_domain='%d' AND a.active='1' AND ad.active='1'
```

### `mysql_virtual_domains_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query          = SELECT domain FROM domain WHERE domain='%s' AND active = '1' AND domain != 'ALL'
#query          = SELECT domain FROM domain WHERE domain='%s' AND domain != 'ALL'
#optional query to use when relaying for backup MX
#query           = SELECT domain FROM domain WHERE domain='%s' AND backupmx = '0' AND active = '1' AND domain != 'ALL'
#optional query to use for transport map support
#query           = SELECT domain FROM domain WHERE domain='%s' AND active = '1' AND NOT (transport LIKE 'smtp%%' OR transport LIKE 'relay%%') AND domain != 'ALL'
#expansion_limit = 100
```

### `mysql_virtual_mailbox_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query           = SELECT maildir FROM mailbox WHERE username='%s' AND active = '1'
#expansion_limit = 100
```

### `mysql_virtual_alias_domain_mailbox_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT maildir FROM mailbox,alias_domain WHERE alias_domain.alias_domain = '%d' and mailbox.username = CONCAT('%u', '@', alias_domain.target_domain) AND mailbox.active='1' AND alias_domain.active='1'
```

### `mysql_relay_domains.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT domain FROM domain WHERE domain='%s' AND active = '1' AND (transport LIKE 'smtp%%' OR transport LIKE 'relay%%') AND domain != 'ALL'
```

### `mysql_transport_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
#query = SELECT transport FROM domain WHERE domain='%s' AND active = '1' AND transport != 'virtual' AND domain != 'ALL'
# Enforce virtual transport (catches internal virtual domains and avoid mails being lost in other transport maps)
query = SELECT REPLACE(transport, 'virtual', ':') AS transport FROM domain WHERE domain='%s' AND active = '1' AND domain != 'ALL'
```

### `mysql_virtual_mailbox_limit_maps.cf`

```ini
user = postfix
password = DATABASE_PASSWORD
hosts = localhost
dbname = postfix
query = SELECT quota FROM mailbox WHERE username='%s' AND active = '1'
```
