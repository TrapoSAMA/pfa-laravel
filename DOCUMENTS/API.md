# Administrative REST API

## Phase 1

The API is disabled by default. Install the locked Composer dependencies and
apply schema revision 1862 through the PFA setup process. To enable the API,
set the following option in pfa-config/config.local.php.

    $CONF['api_enabled'] = true;

The API tokens page shows the installation's full base URL and a copy button.
GET /api/v1 is public over HTTPS when enabled. It returns the API name, version,
status, authentication scheme and Swagger UI URL. The documentation still
requires an administrator session. A 200 response checks availability only.
Use GET /api/v1/me to verify a token. For example:

    curl -i https://mail.example.org/postfixadmin/api/v1

For all other operations, use HTTPS and pass an Authorization header with the Bearer scheme. Web login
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

Use resource:operation names such as mailboxes:read. The relevant module
must be enabled. Existing handler validations and permissions still apply.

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
by the current role. Revocation removes the selected token immediately. Confirm **Revoke all tokens**
to remove every key belonging to the signed-in administrator, including
duplicates. Other administrators keep their own tokens.

Successful password recovery revokes all keys in the password transaction.
Changing a password normally preserves integrations unless
`api_revoke_on_password_change` is enabled. Disabling or deleting an account
revokes its keys. Role and domain changes continue to affect access on the
next request.

### Token policy

Override these defaults in `pfa-config/config.local.php`. No additional
schema revision is needed beyond 1862.

| Setting | Default | Effect |
| --- | --- | --- |
| api_max_tokens | 10 | Active tokens per administrator. Rotation replaces one key. If already over the limit, revoke excess keys before issuing more. |
| api_idle_days | 0 | Optional inactivity timeout in days, measured from last use or creation. Zero disables it. Enabling this can expire existing integrations immediately. |
| api_require_totp | false | Require TOTP enrollment and verification to create or renew a key. Enable TOTP and enroll administrators first. |
| api_revoke_on_password_change | false | Also revoke keys on routine password changes. |
| api_notify_issuance | false | Send creation and renewal notices to the administrator's email login through PFA SMTP. Configure admin_email and SMTP first. |
| api_docs_enabled | true | When false, hide Swagger UI and OpenAPI, return null for documentation in GET /api/v1 and keep token management available. |
| api_max_request_bytes | 1048576 | Reject larger request bodies with HTTP 413. Also enforce a size limit before PHP at the proxy or web server. |

The token page displays the last authenticated IP from the application
cache when available. This display can disappear after cache eviction or
30 days. Consult the audit log for historical activity. Notifications include
the action, client IP and time, never the key. Delivery failures are logged
as token.notification and do not undo issuance.

### Automatic token cleanup

Expired keys immediately stop working, disappear from the token list and
no longer count toward the limit. The [shared scheduler](../INSTALL.md#scheduled-maintenance)
runs `php artisan pfa:api-token-cleanup` hourly by default, even without traffic.
API cleanup needs no individual cron job. Leave the built-in portal and API
request check enabled with either scheduling method. It can run alongside
Laravel Scheduler because both paths share the same lock and skip cleanup
if it ran recently. Without the scheduler, deletion waits for the first
request after the interval expires.

Set api_cleanup_interval_minutes in pfa-config/config.local.php to change
the default of 60 minutes (minimum 1). A cache lock prevents simultaneous
cleanup. Use shared persistent cache across application servers. Clearing
the cache can trigger an earlier cleanup. No cleanup runs while the API
is disabled.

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
| api_delete_limit | 10 | DELETE requests across all tokens of the same administrator |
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

## Phase 5 — administrative resources

Use HTTPS with an Authorization header containing Bearer followed by the
token. Permissions for each operation are independent. For example, a
mailboxes:read token cannot change a mailbox or read quota limits.

| Collection | Identifier | Main fields for writes |
| --- | --- | --- |
| /api/v1/domains | domain | description, aliases, mailboxes, maxquota, quota, transport, backupmx, active, default_aliases, password_expiry |
| /api/v1/admins | username | password, domains (array), superadmin, active |
| /api/v1/mailboxes | username | name, password, quota, active, smtp_active, welcome_mail |
| /api/v1/aliases | address | description, goto (array), goto_mailbox, active |
| /api/v1/domain-aliases | alias_domain | target_domain, active |
| /api/v1/fetchmail | numeric id assigned by PFA | mailbox, src_server, src_port, src_auth, src_user, src_password, src_folder, protocol, poll_time, fetchall, keep, usessl, sslcertck, active |
| /api/v1/vacation | email | subject, body, interval_time, activeFrom, activeUntil |
| /api/v1/quotas | username | Read only. Returns the configured limit in quota units and bytes. |
| /api/v1/logs | Collection only | Read only. Returns PFA log records, separate from the API audit files. |

- GET a collection with optional limit (default 25, maximum 100) and offset
  (default 0, maximum 1000000). Append a slash and a URL-encoded identifier
  to GET one record. The logs endpoint only supports listing.
- POST a JSON object to the collection with the identifier, except for
  Fetchmail where PFA assigns the ID. Supply a password when creating an
  administrator or mailbox. Credential fields are write-only.
- PATCH or PUT a JSON object to an individual record. Both update only the
  supplied fields. Identifiers cannot be changed. DELETE targets one record.
  Quotas and logs reject writes. Mailbox quota changes require mailboxes:update.
- Alias lists, creation and deletion apply to standalone aliases. For an
  existing mailbox, GET, PATCH and PUT on `/api/v1/aliases/{address}` access
  its forwarding settings. Use `goto` for recipients and `goto_mailbox` to
  keep a local copy. The `active` flag controls forwarding. The mailbox
  account has its own status. Only standalone aliases accept `description`.
- For a domain alias, both existing domains must be in scope, including the
  previous target when changing a mapping.
- Vacation lists active responses. POST enables a response and PATCH or PUT
  changes one already enabled. Use YYYY-MM-DD HH:MM:SS in the application
  time zone for both dates and seconds for interval_time. DELETE disables
  the response and retains the saved settings for individual GET requests.

### Mailbox deletion and incoming routes

`GET /api/v1/mailboxes/owner@example.org?preview=delete` requires both
`mailboxes:read` and `mailboxes:delete`. It returns `data.revision` and
`data.routes`, keyed by visible source address. Each entry describes its
action, permission, activity, forwarding, local copy and Vacation state.
The preview is optional and does not reserve or change any record.

`DELETE /api/v1/mailboxes/owner@example.org` removes all permitted direct
references by default. Use query parameters only. Send `cleanup=false` to
keep every reference. For partial cleanup, pass the returned `revision`
and repeat `keep[]=sales@example.org` for each source to preserve. Encode
addresses as query values, including any literal plus sign. A revision
may also accompany a full cleanup. Stale or invalid selections return 422
without deleting the mailbox. Fetch a fresh preview before retrying.

Only `mailboxes:delete` is required for the mailbox itself. Without
`aliases:read`, the token sees and changes no incoming routes. Editing
destinations or restoring local delivery requires `aliases:update`.
Removing a standalone alias requires `aliases:delete`. Unselected or
inaccessible references remain available for integrity checks by their owners.

For example, set PFA_URL to the application origin and PFA_TOKEN to a token
with domains:read. Supply --cacert with the certificate path for a private CA
or a self-signed development certificate.

    curl --fail-with-body -H "Authorization: Bearer $PFA_TOKEN" "$PFA_URL/api/v1/domains?limit=10&offset=0"

A successful response contains data. Collection data is an array and detail
data is an object. Creation returns 201. Other successful operations return
200. Writes return a saved flag. A warnings flag indicates that PFA saved
the change but reported a follow-up problem. Check the result before retrying.

Malformed JSON objects return 400, missing permissions or disabled modules
return 403, missing or hidden records generally return 404, unsupported
methods return 405, non-JSON writes return 415 and rejected input or operations
return 422. Authentication and throttling follow the rules above.

## Phase 6 — Swagger UI and clients

Open **API tokens → Swagger UI** from the administrator menu, or visit
[/api-docs](/api-docs) on your installation. The documentation and its assets
require an authenticated administrator session over HTTPS. No external UI,
CDN or online validator is required. The machine-readable contract is available
from the **OpenAPI JSON** link or [in the repository](openapi.json).

1. Create a personal token with the permissions you want to test. Start with
   domains:read. Copy the key before leaving the token page.
2. In Swagger UI, choose **Authorize** and paste the token without the Bearer
   prefix. The client adds the prefix and omits the administrator session cookie
   when calling the API. Reload the page to clear the authorization.
3. Expand GET /me, choose **Try it out** and **Execute**, then check
   GET /me/permissions. The response shows the effective abilities.
   The displayed and copied cURL command uses `Bearer <TOKEN>`. Supply your
   own token when using the command. Request bodies may still contain
   sensitive data, so review examples before sharing them.
4. Use test data when exercising writes. Swagger UI calls the current
   installation directly. Deletions and other changes take effect immediately.

### Command-line examples

For Bash, set PFA_URL to the installation URL without a trailing slash. Read
the token without putting its value in the shell history.

    export PFA_URL=https://localhost:8443
    read -rs -p 'PFA token: ' PFA_TOKEN && export PFA_TOKEN
    export PFA_CA="$HOME/.config/pfa-laravel-https/localhost.crt"
    export CURL_CA_BUNDLE="$PFA_CA"

Skip the last two lines when the server certificate is already trusted.
Use the following examples individually. The first three only read data.

    curl --fail-with-body -H "Authorization: Bearer $PFA_TOKEN" "$PFA_URL/api/v1/me"
    curl --fail-with-body -H "Authorization: Bearer $PFA_TOKEN" "$PFA_URL/api/v1/me/permissions"
    php DOCUMENTS/examples/api-domains.php

The [PHP cURL example](examples/api-domains.php) prints up to ten domain names.
Run it from the application root with a token that has domains:read. To test
alias creation on a disposable domain, replace both addresses below and use a
token with aliases:create.

    curl --fail-with-body -H "Authorization: Bearer $PFA_TOKEN" -H "Content-Type: application/json" -d '{"address":"team@example.org","goto":["owner@example.org"]}' "$PFA_URL/api/v1/aliases"

Clear the variables when finished.

    unset PFA_TOKEN PFA_URL PFA_CA CURL_CA_BUNDLE

### Contract checks

Run the administrative API suite with the normal project test dependencies.

    vendor/bin/phpunit --filter AdminApiTest

Check cURL credential masking with Node.js.

    node --test tests/JavaScript/api-docs.test.js

The tests compare documented paths, HTTP methods and permissions with the
Laravel routes, check local references and exercise the administrator-only
documentation endpoints. When adding operations, update openapi.json and
verify it with an OpenAPI 3.0 validator. The 41 Laravel routes represent 48
operations because PUT and PATCH share seven update routes. HEAD is implicit.

## Phase 7

The XML-RPC endpoint and its session-based mailbox clients are no longer
supported. Remove xmlrpc_enabled from pfa-config/config.local.php. It has
no effect. Clear cached routes during deployment with php artisan route:clear.
Requests to /xmlrpc.php return 404. There is no automatic redirect or
credential conversion.

Mailbox users manage passwords, forwarding and Vacation through the web
portal. Do not distribute administrator tokens to mailbox users. For
administrative automation, create a separate token per integration, grant
only the necessary abilities and check /api/v1/me/permissions before use.
Review mailbox, alias and Vacation operations above before migrating.
Administrative writes follow administrator permissions and do not implement
the old mailbox password verification or login calls.
