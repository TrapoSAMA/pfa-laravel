# Strict MX policy

Optional Postfix recipient policy for outgoing submissions. It rejects nonexistent
domains, invalid domain syntax, Null MX and domains without explicit MX records
at RCPT TO with 550 5.1.2. This deliberately excludes the implicit A/AAAA fallback
allowed by RFC 5321. A typo that points to a domain with MX records still passes.
This service does not check mailbox existence or MX host reachability.

A usable MX returns DUNNO so other restrictions still run. DNS timeouts, SERVFAIL,
REFUSED and internal lookup failures also return DUNNO. Postfix handles service
outages separately. Use PHP CLI 8.1+ with TCP and UDP streams on Linux. The
optional intl extension enables Unicode domains. Without it Unicode lookups
fail open. The script reads nameservers from /etc/resolv.conf, retries truncated
UDP responses over TCP and caches up to 1000 results per process. Negative
cache entries use at most 300 seconds and never exceed the DNS TTL.

## Installation

Run from the checkout on the Postfix server. No application bootstrap, database,
Composer packages or policy configuration file are needed.

    /usr/bin/php scripts/strict-mx-policy.php --test example.com --verbose
    /usr/bin/php scripts/strict-mx-policy.php --check
    sudo /usr/bin/php scripts/strict-mx-policy.php --fix

The example domain normally publishes Null MX. A test returns 0 for DUNNO,
1 for rejection and 2 for a lookup or execution error. Use --language es for
Spanish replies. The default is English.

The check queries example.com MX and reports a missing service with exit 1.
The fix requires root and appends only a missing service to /etc/postfix/master.cf.
It preserves existing definitions and reports conflicts. Check that nobody can
traverse the installation path and read the script. Example for /var/www/html/postfixadmin

    strict-mx unix  -       n       n       -       10      spawn
            user=nobody argv=/usr/bin/php /var/www/html/postfixadmin/scripts/strict-mx-policy.php

## Enable manually

Review the submission service overrides first. Insert this restriction in the
appropriate smtpd_recipient_restrictions list in /etc/postfix/main.cf. Applying it
globally also affects inbound and local recipients, including internal domains.

            check_policy_service unix:private/strict-mx

If `submission` or `submissions` in `master.cf` overrides the global list
with `-o smtpd_recipient_restrictions=$submission_recipient_restrictions`,
place the policy in that list in `main.cf` before `permit_sasl_authenticated`.

    submission_recipient_restrictions =
            check_policy_service unix:private/strict-mx,
            permit_sasl_authenticated,
            reject

Use the list name referenced by your service. The [Postfix example](POSTFIX_CONF.md)
uses `submission_recipient_checks`.

Keep relay protection in place. When reject_unauth_destination protects relay
access in the same list, put the policy after it. A previous permit terminates
evaluation. For authenticated submissions, enforce relay access separately in
smtpd_relay_restrictions and place the policy before permit_sasl_authenticated
in the recipient list. Preserve commas between entries. Neither main.cf nor
the running service is changed by --fix. Run postfix check and reload Postfix
after review. To disable, remove the restriction before removing the service.

Run php tests/strict-mx-policy.php for offline tests. With pcntl enabled these
include a local UDP/TCP resolver simulation.
