# PostfixAdmin handler migration to Laravel

The domain alias pilot established the target structure. HTTP and CLI entry
points delegate to shared application operations on the existing PostfixAdmin
schema. Move one operation or module at a time, starting with mailbox
display-name editing. Keep shared form and list behavior available to the
modules that still use it.

## Mailbox forwarding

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
   classic and modern_ui against the equivalent master screen. Cover the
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
