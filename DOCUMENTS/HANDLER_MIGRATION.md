# PostfixAdmin handler migration to Laravel

The domain alias pilot established the target structure. HTTP and CLI entry
points delegate to shared application operations on the existing PostfixAdmin
schema. Move one operation or module at a time, starting with mailbox
display-name editing. Keep shared form and list behavior available to the
modules that still use it.

## Route integrity ([#799](https://github.com/postfixadmin/postfixadmin/issues/799), local development)

One capability covers mailbox removal, ongoing warnings and superadmin repair.
RouteIntegrity owns the action plan. Existing scoped handlers own permissions,
storage, validation and side effects. No new notification inbox, SMTP workflow,
cross-domain creation policy or schema change is planned.

### 1. Direct impact and shared planning (implemented, read-only)

Mailbox::removalDependencies checks the target. AddressRouting loads exact
incoming routes through Alias and MailboxForwarding, excluding self-delivery
and the synthetic Vacation target. RouteIntegrity::plan considers all selected
destinations of one source together. A list keeps its remaining recipients.
An ordinary alias losing its last destination can be deleted. A mailbox losing
its last exclusive forward needs local delivery restored, preserving Vacation
and the active flag. Protected routes and ambiguous Vacation-only aliases
remain review-only. A preview grants no write access.

RouteIntegrity::selectedActions defaults to permitted actions only. An explicit
empty selection keeps all references. Unknown, protected, repeated and malformed
selections fail with the same message. Read-only destination fields prevent
destination edits. Indirect sources do not appear in the direct impact plan.

Local checks: 32 tests, 468 assertions across RouteIntegrityTest, MailboxTest
and AliasTest with isolated SQLite. Pint passed on the five affected PHP files.

### 2. Live findings and compact indicators (implemented locally)

RouteIntegrity::findings checks visible source domains or the current page of
addresses in batches of 350. The domain list receives counts only. The virtual
list receives affected destinations for authorized sources. Each source and
destination pair counts once. The scan includes inactive sources and treats
existing inactive targets as present. A catch-all does not replace an exact
address. Recipient extensions use the configured delimiter. External addresses,
secondary MX domains, domain aliases and synthetic Vacation routes are excluded.
No SMTP probe or persisted alert is required. Reloading reflects corrections.

Amber triangle buttons show counts on domains and sources and flag individual
destinations. Native titles and popovers expose the localized label. Tested
in Chromium with keyboard and emulated touch. SQLite checks across five test
classes passed (48 tests, 756 assertions), including a 351-destination fixture.
All 36 catalogs passed syntax, key order and uniqueness checks. Existing format
differences in unrelated translations were left untouched.

### 3. Transactional cleanup (implemented locally, internal only)

RouteIntegrity::reviewRepair builds a server-side review of selected missing
destinations grouped by source. RouteIntegrity::repair requires a current active
superadmin and locks the actor, affected domains and source routes in stable
order. It checks the live findings, destination list revision, permissions and
planned actions again. A stale selection, including a recreated destination,
rejects the whole batch. Refresh the preview before retrying.

The locked operation delegates to Alias and MailboxForwarding on the same
connection. Their existing audit writes participate in the outer transaction.
An enabled audit failure rolls back the batch. Inactive routes retain their
state, forwarding preserves Vacation and restores local delivery when needed.
Downstream cleanup never recursively deletes upstream aliases. Subsequent
scans expose any new missing destinations. No new endpoint is enabled.

SQLite tests cover intervening edits, role revocation, forged plans, target
recreation, list changes, partial batch failure and failed audit insertion.
See stage 6 for the two-connection checks on MySQL and PostgreSQL.
### 4. Mailbox deletion entry points (implemented locally)

Mailbox::removalPreview binds the visible plan to the actor, mailbox timestamps
and scoped route revisions. Mailbox::remove rechecks the actor, assignments,
mailbox and incoming sources inside one transaction. It delegates selected
changes to RouteIntegrity, using the same locked mutation path as repair.
Route and mailbox audit writes commit together. The existing post-deletion
script runs only after commit. An explicit empty selection keeps all routes.

The admin web form reviews direct sources before confirmation. Interactive
CLI supports toggling, all, none and cancellation. Unattended calls apply
permitted actions by default and accept keep exclusions (README.md).
The API uses independent GET and DELETE requests with additional token
checks, documented in API.md and openapi.json. Source addresses outside
scope are excluded from previews and results. Domain deletion is unchanged.

Local SQLite regression and launcher checks passed (100 tests, 1671 assertions).
Chromium checked selection and confirmation with a Spanish admin fixture.
See stage 6 for concurrent writes and isolated SMTP delivery checks.

### 5. Global repair (implemented locally)

Tools > Maintenance > Alias and forwarding repair is available only to active
superadmins. RouteIntegrity::globalScan batches scoped sources and destinations.
The scan counts source-destination pairs, so one absent mailbox may account
for multiple findings. Select individual destinations or preview all eligible
changes. Manual cases stay visible and are excluded from automatic repair.

The server resolves selection indices against a fresh scan and recalculates
the plan per source. Previewing a subset can turn alias deletion into a list
edit. Only Save changes applies the batch. The current session holds one
review bound to the actor with a single-use confirmation valid for 15 minutes.
A stale review aborts the batch, including when a destination has reappeared.
The result reports repaired sources and refreshes the remaining findings.

### 6. Local validation (completed)

- PHP 8.4.28 and SQLite passed the full suite (176 tests, 2,679 assertions).
  Strict MX, Composer platform checks and the 36 translation catalogs were
  checked separately. Historical placeholder differences outside the route
  labels remain unchanged.
- Private MySQL 9.7.4 and PostgreSQL 16 instances each passed 18 targeted
  scenarios using separate fixture databases. A further two-connection
  experiment on each engine held a source lock and added a destination.
  The repair waited, rejected the stale plan and preserved both destinations.
- An ordinary alias scan used 18 queries for both 2 and 42 sources in the
  SQLite fixture. The previous 42-source scan used 60. The regression test
  checks growth within one batch rather than a fixed query count.
- Chromium checked the domain, virtual address, deletion, scan and review
  screens at 390 and 1280 pixels with keyboard and emulated touch.
- A network-isolated Postfix 3.8.6 instance used SQLite snapshots and local
  Maildir delivery. Without a catch-all, the deleted mailbox and removed
  standalone alias returned SMTP 550. The remaining list recipient, restored
  local delivery and a retained cross-domain alias with a catch-all each
  delivered to the expected Maildir. No external delivery was attempted.

These checks cover the local checkout. MariaDB, Dovecot LMTP, production
configuration and hosted CI for the unpublished changes were not exercised.

## Incoming aliases and forwards ([#960](https://github.com/postfixadmin/postfixadmin/issues/960), proposal only)

Show mailbox users a read-only list of direct source addresses and their
type (alias or personal forward) across hosted domains. Resolve the target
from the authenticated mailbox only. Exclude self-delivery and Vacation
routes. Never expose co-recipients, descriptions or management controls.
Do not infer indirect delivery through alias chains or catch-alls.

Use the exact destination lookup in AliasDestinations with a mailbox-specific
projection. Administrative cleanup permissions do not apply to this view.
Test cross-domain visibility, forged target parameters and recipient privacy.

Proposed notifications would compare the previous and committed destination
sets for web, CLI and API writes. Notify each newly added local mailbox once
after commit, even if the user never opens the portal. Do not send on rollback,
unchanged saves or unrelated edits. The proposed default is local delivery
with a disable option. External delivery and abuse prevention remain open.
No notification setting or runtime behavior is introduced by this proposal.

## Mailbox forwarding

MailboxForwarding::userEnabled reads edit_user_forwarding for the mailbox
menu, direct form access and handler checks. Administrator controls and the
edit_alias audit action remain independent of this setting.

MailboxForwarding handles mailbox delivery options in the web portal, CLI
and API. Alias manages standalone addresses. Both use AddressRouting for
shared reads and AliasDestinations for destination storage. Existing alias
edit links for mailboxes resolve to the forwarding form. Clearing all
forwarding recipients restores local delivery.
Vacation now checks only the mailbox encoded by Postfix. Transport tests
cover expired replies, forwarding, alias domains, catch-all addresses and
independent deliveries to forwarded mailboxes.

## Address alias storage (revision 1864)

Alias, mailbox, domain, broadcast and Vacation operations now use the base
and destination tables. AliasDestinations handles batched list reads and
transactional changes. Web, CLI and API callers keep the existing field names.
The compatibility view is for Postfix lookups during migration. Upgrades
from 1863 passed on isolated SQLite, MySQL, MariaDB and PostgreSQL databases.
Postfix returned the same recipients through the view and the direct query.
Backup restores passed on MySQL, MariaDB and PostgreSQL. The production
installer upgraded an SQLite fixture and skipped the revision on a second run.
Pending release work includes testing site-specific grants and real delivery
and agreeing on a retirement date for the view.

## Administrator scope

DomainScope now checks the active administrator’s superadmin flag for domain
lists, ownership and Vacation. Revision 1863 removes legacy ALL records.
SQLite tests cover migration and restricted access. A temporary PostgreSQL database also passed the cleanup and retry checks.
Full server upgrades on MariaDB and PostgreSQL remain pending.

## Inventory by file size

Line counts are physical lines, including comments and blank lines, in
app/Support/Pfa at the start of the 2026-11-29 review. The inventory had eleven
concrete handlers after AliasdomainHandler.php was removed in Beta 6. The
common PFAHandler.php base had 1,162 lines and is tracked separately.

| Size order | Handler | Lines | Migration order |
| ---: | --- | ---: | ---: |
| 1 | MailboxnameHandler (replaced by [MailboxName](../app/Support/MailboxName.php)) | 103 | 1 |
| 2 | DkimHandler (replaced by [Dkim](../app/Support/Pfa/Dkim.php)) | 124 | 2 |
| 3 | AdminpasswordHandler (replaced by [AdminPassword](../app/Support/AdminPassword.php)) | 134 | 5 |
| 4 | DkimsigningHandler (replaced by [Dkimsigning](../app/Support/Pfa/Dkimsigning.php)) | 168 | 3 |
| 5 | FetchmailHandler (replaced by [Fetchmail](../app/Support/Pfa/Fetchmail.php)) | 200 | 4 |
| 6 | AdminHandler (replaced by [Admin](../app/Support/Pfa/Admin.php)) | 253 | 6 |
| 7 | VacationHandler (replaced by [Vacation](../app/Support/Pfa/Vacation.php)) | 307 | 7 |
| 8 | TotpexceptionHandler (replaced by [TotpException](../app/Support/Pfa/TotpException.php)) | 374 | 8 |
| 9 | DomainHandler (replaced by [Domain](../app/Support/Pfa/Domain.php)) | 523 | 9 |
| 10 | AliasHandler (replaced by [Alias](../app/Support/Pfa/Alias.php)) | 620 | 10 |
| 11 | MailboxHandler (replaced by [Mailbox](../app/Support/Pfa/Mailbox.php)) | 780 | 11 |

## Migration order and verification

Use file size as a starting point. The proposed order also accounts for
authorization, credential handling, shared dependencies, database side
effects, and external integrations. Admin password editing follows the
smaller CRUD modules because it changes credentials. DKIM keys come before
signing rules because those rules reference the keys. Each row is pending
unless the status section records otherwise.

| Order | Slice | What to preserve and verify |
| ---: | --- | --- |
| 1 | Mailbox display name | Self-service edit of the account's own name, global and per-domain configuration, name-only writes and auditing. Verify that create and delete remain unavailable and that mail routing and quota fields stay intact. The operation can be separated from MailboxHandler without migrating mailbox CRUD. |
| 2 | DKIM keys | Domain ownership, the DKIM feature and role settings, selector and domain rules, and the database's behavior when a key has signing references. Test with fixture keys and check which fields appear in each existing output. |
| 3 | DKIM signing rules | Domain or mailbox authors, key selection, domain-admin visibility, and the shared list and CSV. Reuse the DKIM key query after step 2 and preserve the existing mailbox and domain selectors. |
| 4 | Fetchmail accounts | Mailbox ownership, protocol and authentication options, initial credentials and preservation of a stored password on partial edits. Use synthetic credentials and check the consumer's existing storage format. |
| 5 | Administrator password | The authenticated account, current-password verification, confirmation, password policy, hashing and audit. Check success, incorrect credentials and a request aimed at another administrator. Exercise the existing interfaces that expose this operation. |
| 6 | Administrators and domain assignments | Administrator lifecycle, scope, domain assignments, superadmin state, MFA availability and deletion side effects. Verify consistent related records and authorization after an interrupted write or retry. |
| 7 | Vacation | Keep the dedicated web path and shared mailbox scope. Check dates, reply intervals, the vacation alias, notification cleanup and enable/disable behavior. Use isolated database and delivery fixtures. |
| 8 | TOTP exceptions | Treat this as an authentication-policy change. Verify global, domain and account scopes, current-password checks, IP validation, auditing, and configured scripts. Exercise the admin and mailbox entry points. The current schema has no expiration field and the login flow does not consult exception records. |
| 9 | Domains | Split into list and read, write and settings, and deletion. Preserve DNS and SMTP controls, quotas, password expiration, configured scripts, related-table cleanup and the domain alias target guard. Coordinate shared account queries with steps 10 and 11. |
| 10 | Address aliases | Split into list and export, then mutations. Preserve domain and mailbox scope, catch-all and multiple destinations, default destinations and preferences, special alias rules, mailbox-linked rows, and vacation interactions. Keep list and CSV filters consistent. |
| 11 | Mailboxes | Split into list and export, create and edit, then deletion. Preserve alias synchronization, quota and password rules, flags, MFA-related behavior, configured scripts and directory and welcome-mail side effects. Verify failures and retries using fixtures before exercising integrations. |

## Completion for each operation

1. Trace the existing web and CLI entry points and any consumers such as
   the administrative API, scripts, configured field hooks or other modules. Record which
   actually apply. Preserve the schema, table settings and existing caller
   contracts.
2. Put validation, authorization for the supplied scope, persistence, and side
   effects in application code callable without a web request. Let HTTP
   controllers obtain the authenticated context and translate outcomes. Reuse
   the shared form processor and account lists as applicable.
3. Verify each supported operation directly, then test the web path with
   authorized and unauthorized roles and realistic existing data. Check
   the Laravel interface against the equivalent master screen. Cover the
   CLI contract where it exists or the task explicitly adds it.
4. Confirm that the replaced class has no remaining consumers before deleting
   it. Record checks and pending compatibility work in the migration register
   and relevant shipped changes in CHANGELOG.md.

## Status

Domain aliases are the completed pilot. The shared operations and hook support
shipped in Beta 6. The later domain alias refinements, mailbox display-name
editing, DKIM keys, DKIM signing rules, and Fetchmail accounts are on main.
Administrator password editing and administrator management are also complete on main.
Administrator management shares AccountRecord with DKIM and Fetchmail and is
used during setup, recovery and MFA reset. Vacation is complete on main. Its web,
the administrative API and expiration flows share one operation. TOTP exception management is
also complete on main. Domains, address aliases, and mailboxes are complete
on main. All concrete handlers have been migrated.

AccountField::define() is the public field definition API. The old stateful
base class and the transitional field adapter have been removed. See the
[field hook upgrade instructions](ACCOUNT_FIELDS.md#upgrading-configuration-hooks).

The pilot is complete. The web form and CLI call Domain::create() directly.
The domain and its default aliases commit together before the configured script runs.
Domain edits, status changes and removal also use explicit operations from their web and CLI entry points. Domain lookup, listing, CSV, and pagination now return results directly. Address alias lookups, list, CSV, and pagination now return results directly as well. Address alias writes now use create(), update(), and remove() from web, CLI, the administrative API and mailbox synchronization. DKIM keys, signing rules, and Fetchmail now share explicit read and write operations. Administrator and TOTP exception reads and writes are explicit in the web and CLI. Mailbox lookup, listings, CSV and selectors now use explicit queries in the local checkout. Mailbox creation, updates (including status), and removal also use explicit operations from web and CLI. Interactive CLI uses the shared target and field validation. Quota limits, alias synchronization, dependent record cleanup, and configured side effects remain part of these operations. The final block is complete in the local checkout. AccountRecord now shares field definitions, validation, queries, and the operation contracts. The web and CLI call those operations directly, including domain aliases via DomainAliasCli. Existing field and script hook configuration keys are preserved.
