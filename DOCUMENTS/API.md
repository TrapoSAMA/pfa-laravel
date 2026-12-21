# Administrative REST API

## Phase 1

The API is disabled by default. Install the locked Composer dependencies and
apply schema revision 1862 through the PFA setup process. To enable the API,
set the following option in pfa-config/config.local.php.

    $CONF['api_enabled'] = true;

Use HTTPS and pass an Authorization header with the Bearer scheme. Web login
cookies and mailbox credentials do not grant API access. Only active PFA
administrators can authenticate. Sanctum stores a SHA-256 digest and enforces a
90-day maximum lifetime or an earlier token expiry.

GET /api/v1/me returns JSON containing only the authenticated username.
A disabled API returns 404. Plain HTTP returns 403. A missing, invalid,
expired or revoked token returns 401. An older installed schema returns 503.
The API uses the existing PFA database, prefix and table mapping. The built-in
backup includes the token table definition without credentials.

## Phase 2 — authorization

GET /api/v1/me/permissions returns the token's effective abilities and the
domain names visible with domains:read. Without that ability the domains array
is empty. The abilities array describes permitted operation types. Every
domain operation must also pass the domain check for the target record.

AdminApiAccess intersects Sanctum abilities with the active administrator's
role. A wildcard is limited to known operations for that role. An empty token
can inspect its own identity and permissions only. DomainScope shares the
domain handler's rules. Global administrators see all real domains. Other
administrators see active assignments to active, non-backup domains. A stale
ALL assignment cannot confer global access. Changes apply on the next request.

| Resource | Operations | Scope |
| --- | --- | --- |
| domains | read | Assigned domains |
| domains | create, update, delete | Global only |
| admins | read, create, update, delete | Global only |
| mailboxes, aliases, domain-aliases, vacation, fetchmail | read, create, update, delete | Assigned domains |
| quotas, logs | read | Assigned domains |

Use resource:operation names such as mailboxes:read. For future resource
handlers, filter lists with AdminApiAccess::domains and use allows with the
actual domain of each record before acting. Check both sides of cross-domain
operations. Existing handler validations and permissions still apply. Only
the two self-inspection endpoints are available at this stage.

## Phase 3 — personal API tokens

Sign in over HTTPS and open **API tokens** in your administrator account menu
(/api-tokens.php). The menu requires api_enabled and schema 1862. Even a global
administrator can only list, create, renew and revoke their own credentials.
There is no public token issuance endpoint.

Enter a descriptive name, select a lifetime of 1–90 days (default 30) and
choose at least one permission. Select domains:read to list the assigned
domains in GET /api/v1/me/permissions. Copy the key immediately and store it
securely. The list displays creation, expiry, last use and granted permissions.

Creation and renewal redirect to a GET with HTTP 303. The key travels in
encrypted, single-use session data and is removed on display. The form ID
is consumed after successful creation. Refreshing the page cannot issue
another token or reveal the key again. If you lose the key, renew the token.

Renewal invalidates the previous key and keeps only permissions still allowed
by the current role. Revocation removes the selected token immediately. Any
previously created duplicates must be revoked individually.

## Phase 4 — API security

If TOTP is enabled for the administrator, creation and renewal require a
current six-digit authenticator code. Revocation stays available without a
second code. Signing in to the administrator portal is still required.

The optional IP/CIDR field accepts up to 32 comma-separated IPv4 or IPv6
addresses or networks (2,048 bytes total). For example, enter
192.0.2.15, 198.51.100.0/24, 2001:db8::/48. Leave it empty to allow all
addresses. Existing tokens have no address restriction after the upgrade.
Renewal retains the restriction. To change it, issue a separate token and
revoke the previous one. Requests outside the list return 403. The address
comes from Laravel's request IP. Verify the client IP and TLS settings at
your trusted reverse proxy before using address restrictions.

The following defaults are configurable in pfa-config/config.local.php.
Use positive integers. The budgets count attempts over 60 seconds.

| Setting | Default | Scope |
| --- | ---: | --- |
| api_rate_limit | 60 | Each authenticated token. Revocations use a separate counter per administrator with this limit. |
| api_ip_rate_limit | 120 | Each client address, including anonymous requests |
| api_global_rate_limit | 600 | API routes sharing a cache, including failed requests |
| api_auth_failure_limit | 10 | HTTP 401 and 403 responses per address |
| api_issuance_limit | 5 | Creation and renewal attempts combined per administrator |

Exhausted budgets return 429 and a Retry-After header in seconds. Limits
depend on the configured Laravel cache. Local file caches count each server
separately. Use a shared cache across replicas and apply independent traffic
limits at the web server or proxy. The application limits are starting values
and have not been load-tested for a particular production deployment.

The daily audit log in storage/logs/api-audit-YYYY-MM-DD.log retains up to
30 daily files. Entries record the route or token operation, IP, HTTP status,
and administrator and token ID when available. Request bodies, authentication
headers, token values and TOTP codes are excluded. Throttling events are
sampled once per operation per minute. Last use is written at most once per
minute per token under sequential access.

## Remaining work
- Phases 5 and 6 cover administrative resources, OpenAPI and integration tests.
- Phase 7 will retire XML-RPC separately. Its mailbox functions remain available
  under the existing XML-RPC configuration until then.
