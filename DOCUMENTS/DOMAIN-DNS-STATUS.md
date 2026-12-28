# Domain DNS status

The domain overview can show a binary DNS status without performing DNS
lookups during page rendering.

## Installation requirements

Install the Composer dependencies and verify the PostfixAdmin schema as described in [INSTALL.md](../INSTALL.md).

The PHP runtime must provide `dns_get_record()` and working DNS resolution.
Zone mode additionally requires outbound UDP port 53 access directly to
authoritative nameservers. MX mode requires the configured resolver to answer
MX, A, and AAAA queries.

## Configuration

Add `$CONF['domain_dns_status_check'] = 1;` to `pfa-config/config.local.php`.

The supported values are `0` (disabled), `1` (authoritative zone check), and
`2` (MX check). MX mode requires at least one MX target with a resolvable A or
AAAA address. A null MX declaration is considered inactive.

In zone mode, a domain is active when it has NS delegation and at least one
listed authoritative server answers a direct SOA query with an authoritative,
successful response. This does not check whether email delivery succeeds.

## Manual refresh: no cron required

The application works without cron or a background worker:

- In the domain overview, the DNS refresh button checks the selected
  administrator's domain set.
- Beside the domain selector on the virtual-address page, the DNS refresh
  button checks only that domain.
- The red `DNS (N)` alert appears only when saved results include inactive
  domains. Clicking it filters the affected domains.

To check all domains from a terminal instead, run
`php artisan pfa:domain-dns-check` from the PostfixAdmin installation directory.
Exit code 0 means no checked domain is inactive; exit code 2 means at least
one is inactive. This is a global check, not a check limited to a web user's
selected group. Keep configuration value `0` if checking should be disabled.

## Automatic refresh

Choose one method for periodic DNS refreshes. The recommended
[shared scheduler](../INSTALL.md#scheduled-maintenance) checks hourly in DNS
modes 1 and 2. Set `domain_dns_check_interval_minutes` to 15 to retain a
quarter-hour schedule.

For compatibility, existing installations can keep the individual
`php artisan pfa:domain-dns-check` or `php scripts/domain-dns-check.php`
cron job while the scheduler is off. Remove the individual job and its lock
wrapper before enabling the scheduler. Laravel prevents overlapping scheduled checks.
Manual refreshes run independently. The scheduled command logs the number of
inactive domains as a notice. Manual CLI checks still return 2 for that result.

## Execution time

Checks are sequential. A large group or unresponsive nameservers can take
time; scheduling them does not make the check itself faster. For large sets,
prefer CLI/cron or refresh a single domain. A global web refresh must finish
within the PHP/web server request timeout.

## Last-check times and individual refresh

The domain overview shows the oldest saved check time in the selected
administrator's domain set. This makes the least recent result visible without
storing duplicate batch metadata. If any domain has not been checked, the group
shows "Not checked".

The selected domain's virtual-address page shows its saved DNS status and
last-check timestamp beside the domain selector, with a button that refreshes
only that domain. Its refresh can advance the oldest group time when it was the
least recently checked domain.
Timestamps use the PHP server's configured timezone. Domains without a saved
check show "Not checked".

If a group check fails or is interrupted, already completed domains retain
their individual results and the oldest saved time exposes any older or
unchecked result. Results describe the last check, not continuous availability.
Opening either page does not trigger DNS queries;
there is no TTL-based expiry or automatic background refresh.

This is intentionally a binary health signal. It does not classify warnings or
provide advanced DNS diagnostics. A domain has no displayed status until its
first manual or scheduled refresh.
