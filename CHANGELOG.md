# Changelog

This file records user-visible changes, configuration changes, and upgrade notes for PFA Laravel. Add new entries under the applicable heading in Unreleased as changes land and move them to a dated section when cutting a release or recording a milestone. The dates below mark project milestones.

## Unreleased

### Added

- Let superadmins review and repair selected or all eligible missing local destinations under Tools > Maintenance > Alias and forwarding repair ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)). Changes require a separate confirmation and a fresh permission and route check.
- Add an internal transactional repair operation for reviewed missing local destinations ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)). It rechecks superadmin access, rejects stale reviews and rolls back the batch on write or audit failure.
- Flag missing local destinations on domain, alias and mailbox lists with compact, localized warnings. Counts follow source permissions and refresh when the list reloads ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)).
- Add a read-only route integrity planner for mailbox removal previews, including scoped aliases, recipient lists and restoration of local delivery after the last exclusive forward ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)). The planner selects permitted actions by default and supports keeping all or selected references.

### Changed

- Rename `edit_alias` to `edit_user_forwarding` for mailbox self-service. The old key is ignored. Rename any local override before upgrading, especially `NO` because the default is `YES`.
- Avoid a separate superadmin lookup for each ordinary alias during integrity scans and list rendering ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)).
- Mailbox deletion now removes permitted direct references by default in the admin portal, CLI and API ([#799](https://github.com/postfixadmin/postfixadmin/issues/799)). Review or exclude sources before deleting. The last exclusive forward restores local delivery. Interactive CLI deletion now asks for confirmation even with an explicit ID. Use `--no-interaction` for unattended runs. See README.md and DOCUMENTS/API.md for retention options and token requirements.
- Show the remote account and server alongside the local mailbox when administrators and mailbox users confirm Fetchmail job deletion ([#436](https://github.com/postfixadmin/postfixadmin/issues/436)).

- Make the modern interface always active. Existing `modern_ui` settings are ignored.

### Installation and upgrades

- Print the scheduler entry on first installation, even with no enabled services, and after verification. Show how to edit the crontab for the application user, with examples for `apache` and `www-data`, alongside the actual project and PHP CLI paths.

## 4.1.0-rc.9 (2026-12-30)

### Changed

- Manage mailbox forwarding separately from standalone aliases. Administrators can keep a local copy and toggle forwarding on the same line. Existing mailbox edit links and API item URLs still work. Use the forwarding module for mailbox routing in the CLI.

### Fixed

- Restrict each Vacation reply to the mailbox encoded by Postfix. An expired or missing reply can no longer trigger another mailbox’s response through forwarding, an alias domain or a catch-all.

- Use the active administrator’s superadmin flag for global access, including Vacation. Ignore obsolete ALL assignments and exclude ALL from Postfix map examples.

- Poll Fetchmail rules as soon as their configured interval has elapsed, including the exact second it expires.
- Encode Vacation reply bodies as quoted-printable after date substitution to preserve UTF-8 on 7-bit SMTP servers. Document the encoding and test non-ASCII text, line wrapping and date placeholders.

### Installation and upgrades

- Revision 1864 stores each alias destination separately. Back up the database and pause writers before upgrading. Postfix can continue reading the temporary `alias` view while administrators switch to the [direct SQL maps](DOCUMENTS/POSTFIX_CONF.md). Programs that write to `alias` or expect one comma-separated row must be updated.
- Enable SQLite foreign keys for PFA connections and repair the old Vacation notification reference on installations with mapped or prefixed tables.

- Apply schema revision 1863 to remove the reserved ALL domain and its assignments. Review global roles before upgrading. See [upgrade instructions](INSTALL.md).

- Add a Debian-package build recipe with offline installation and replacement of the locked production PHP dependencies.

### Documentation

- Document the proposed read-only mailbox view and notification scope for [#960](https://github.com/postfixadmin/postfixadmin/issues/960).
- Link upstream issue and pull request numbers directly to PostfixAdmin throughout the Markdown documentation.
- Show where to place Strict MX in global and authenticated submission recipient restrictions.
- Remove obsolete comments, disabled code examples, and historical references from migrated PHP helpers and schema scripts.

## 4.1.0-rc.8 (2026-12-28)

### Installation and upgrades

- Sign in again after upgrading. Schema revision 1862 remains current. For older databases, run `bash ./install.sh` and confirm the pending upgrade. A backup is recommended.
- Use standard file permissions for documentation and scripts invoked through PHP.

### Scheduled maintenance

- Choose [one Laravel scheduler entry](INSTALL.md#scheduled-maintenance) (recommended) or retain individual Vacation, Fetchmail and DNS cron jobs for compatibility. Remove individual jobs before enabling the scheduler to prevent duplicate runs. Installation checks print the command.
- Clarify the scheduling options in each service guide. API cleanup on web requests can safely coexist with scheduled cleanup.
- Check Vacation and Fetchmail every 15 minutes and DNS and API tokens hourly by default. Configure intervals independently. Keep Fetchmail rule intervals and API cleanup on web activity as a fallback.
- Prevent overlapping scheduled runs per task and log failures. Report partial Vacation failures with a nonzero exit status. Preserve the manual DNS exit code for inactive domains. No schema change required.

### Strict MX policy

- Add optional scripts/strict-mx-policy.php, DOCUMENTS/STRICT-MX-POLICY.md and offline tests in tests/strict-mx-policy.php. Setup can append a missing master.cf service. Enable the restriction in main.cf manually. No database changes.

### Integration security

- Limit SMTP replies in the portal and Vacation to 64 lines of 512 bytes each. Reject incomplete or inconsistent replies and omit server reply text from errors.
- Validate portal SMTP settings before connecting and set a 30-second socket timeout.
- Redact sensitive parameters in PHP traces for mail delivery, Fetchmail, DKIM and external commands. Omit command arguments from process startup errors. No schema change required.

### Portal security

- Limit administrator and mailbox sessions to 12 hours and pending TOTP sign-ins to five minutes by default. See [session settings](INSTALL.md#portal-sessions-and-totp) for overrides.
- Invalidate earlier sessions after TOTP changes. Verify the existing authenticator before disabling or replacing it, check the new code during replacement, and limit repeated settings attempts. Label the two codes separately in all 36 catalogs.
- Require sign-in after promotion to global administrator. Rotate the session ID on demotion and retain only current access. Add regression tests for session deadlines, privilege changes and TOTP management. No schema update required.

### Administrative API

- Add account-wide token revocation, last authenticated IP display and localized controls in all 36 catalogs. Successful administrator password recovery revokes tokens. Routine password changes can opt in.
- Limit active tokens to 10 per administrator, DELETE requests to 10 per administrator per minute and request bodies to 1 MiB by default. Update the OpenAPI contract and add regression tests for these controls.
- Add optional idle expiry, mandatory TOTP enrollment for issuance, SMTP issuance notices and a separate Swagger UI switch. [Automatic cleanup](DOCUMENTS/API.md#automatic-token-cleanup) runs on the first portal or API request after 60 minutes by default. Expired keys disappear immediately without cron. No schema upgrade is required from revision 1862.
- Show a copyable API base URL on the administrator token page. Add a public HTTPS availability check at `GET /api/v1` when enabled, with rate limits and audit logging. All other operations still require a bearer token.

### Documentation

- Document the API base URL, identity check and Swagger UI paths beside `api_enabled` in `pfa-config/config.inc.php`.

## 4.1.0-rc.7 (2026-12-27)

### Installation and upgrades

- **Database upgrade required for existing schemas below revision 1862**, even when the API is disabled. Databases already at 1862 need no schema changes. For new installations, initialize the database in `/setup.php`.
- A backup is recommended before upgrading. Run `bash ./install.sh` and confirm the prompt to apply pending revisions. Declining or running unattended with pending revisions leaves the database unchanged and returns status 1. You can also use **Update schema** in `/setup.php` or run `php scripts/pfa-upgrade.php`.
- Move installation checks to `scripts/install-check.php`. Share revision detection with the schema worker and reuse the web setup maintenance lock.

### Administrative API

- Breaking change. Remove /xmlrpc.php, its CSRF exception, controller, mailbox proxies, shardj/zf1-future dependency and xmlrpc_enabled setting. Existing mailbox clients must use the web portal for self-service. See the [administrative API migration guide](DOCUMENTS/API.md#phase-7).
- Add a local Swagger UI at /api-docs and the OpenAPI 3.0.3 contract at /openapi.json for signed-in administrators. Add PHP and cURL examples, session checks and route coverage tests. Run composer install to install the locked Swagger UI assets.
- Update locked versions of league/commonmark to 2.11.5 and nesbot/carbon to 3.17.0 to address Composer advisories.
- Expose nine administrative resources under /api/v1. Apply token abilities, active domain assignments, module settings and PFA handler validations. Limit collection sizes and expose quota limits and logs as read-only resources. Require access to both endpoints of a domain alias.
- Distinguish enabling Vacation from changing an active response under the mailbox lock. Preserve the existing web and CLI behavior.
- Require TOTP for token creation and renewal by enrolled administrators. Add optional IPv4 and IPv6 restrictions per token in schema revision 1862, configurable request and issuance limits, and a dedicated daily audit log. Existing tokens remain unrestricted by address until replaced.
- Add personal API token management to the administrator account menu in all 36 locales. Show each key once, rotate or revoke tokens and restrict permission choices by role. Redirect after submission and reject repeated creation requests from the same form.
- Add /api/v1/me/permissions and restrict token abilities by administrator role. Share active domain assignments with the Domain handler and recheck scope on each request.
- Add an opt-in HTTPS JSON endpoint at /api/v1/me for active administrators using Laravel Sanctum bearer tokens.
- Add admin_api_tokens in schema revision 1861. Include its structure in application backups and omit token rows. Remove tokens when administrators are disabled or deleted through the admin handler.

### Changed

- Update 23 production and 8 development Composer packages within their existing major versions, including Laravel 13.49.0 and OTPHP 11.6.1. Run `composer install` to apply the lock file.
- Mask bearer credentials in Swagger UI cURL examples and their clipboard copies. Keep authorization intact for API requests. Add a JavaScript regression test.

- Run Fetchmail from the installed `scripts/fetchmail.php` with Composer dependencies. Replace standalone cron copies with the installed path. Web validation and polling now share one implementation. Add `--check`, `--fix` and `--test ID`. Inherited configuration uses lightweight Laravel startup by default with `bootstrap = full` available.

- Move record management to `php artisan pfa:manage`. Replace the legacy
  dispatcher and shell base class with Laravel console input and output.
  Both CLI launchers continue to accept existing module and task names and
  field options. Update the launchers with the application. The executable
  launcher now requires PHP on PATH. Clarify CLI attribution in LICENSE.TXT.

- Reduce Laravel startup work for Vacation delivery and message inspection. Preserve PFA configuration, environment and cached settings. Use `bootstrap = full` under `[postfixadmin]` in vacation.ini for installations that need application providers. Document the fallback and test equivalent responses from both modes.

- Share SMTP delivery between Vacation test and production messages. Query the mailbox display name only when requested. Reuse the mailbox alias encoder in delivery and domain migration and skip redundant lookups. Respect each configured recipient delimiter and skip inactive direct aliases, catch-all aliases and alias domains. Update the guide and transport tests.

- Move Vacation mail handling into app/Support/Pfa/ and remove its Vacation subdirectory. Consolidate reply composition in VacationTransport, replace the two message exceptions with VacationException, and rename the inspection result to VacationMessageInspectionResult. Simplify the CLI loader and preserve Postfix exit codes, including errors before application startup. Add regression tests for exit statuses without Composer. Update external launchers together with the application.

- Replace the Composer password-hashing dependency with the internal
  PasswordHasher service. Existing passwords and configuration remain in place.
  The password hashing change itself requires no data conversion.

- Update Tabler to 1.8.4.

- Declare GPL-2.0-or-later in Composer and the README. As in PostfixAdmin,
  [LICENSE.TXT](LICENSE.TXT) contains the project and third-party notices and
  [GPL-LICENSE.TXT](GPL-LICENSE.TXT) contains the full GPLv2 text.

## 4.1.0-rc.6 (2026-12-19)

### Fixed

- Align Vacation service columns in master.cf and indent the user line by eight spaces. Apply the same layout to existing entries during --fix. Update examples and regression tests.

- Remove the confirmed legacy Vacation PHP path after verifying the new Postfix service. Skip backup and symlink creation, preserve Perl and pre-existing backups, and update the migration example and tests.

- Require root or sudo for Vacation `--fix`. Offer and verify minimal pipe-account ACLs on configuration paths. Keep the existing PFA database connection. Shorten standard launcher arguments, format the service on two lines and repair the Vacation recipient limit without changing global defaults.
- Verify the configured autoreply domain, migrate encoded mailbox destinations and retire obsolete Vacation mappings. Synchronize the INI domain override when present. Update installation and migration guides and add regression tests.

### Added

- Offer an interactive migration of legacy Vacation pipes to scripts/vacation.php. Leave Perl files untouched. Declined or unattended legacy migrations perform read-only checks.

- Check the Postfix Vacation pipe, service permissions and recipient limit. After MySQL verification, --fix can install a missing vacation/unix service in master.cf, verify it with postconf and report the result. Use --pipe-user to select the account. Existing services require confirmation to migrate.

- Add scripts/vacation.php as a CLI entry point for the existing Vacation transport and diagnostics. Use --expire for the existing expiration job or --expire --dry-run to count expired entries. External installations can copy or symlink this executable.

### Changed

- Credit Rodrigo Cortés Cano (@TrapoSAMA) for the first major Vacation redesign after the Perl-to-PHP migration.

- Document Vacation setup, migration and rollback for both launch paths. Defer the recipient limit check until the pipe can be verified so an unrecognized transport does not produce a misleading default limit.

- Configure Vacation per mailbox in both web portals. Keep the three presets and allow custom hours or days. Preserve existing intervals in `vacation.interval_time` without a schema change (1860). Add the form styles and localized fields in all 36 catalogs, with 34 translations marked for review.
- Require `vacation.ini` for transport and inspection. Retire `vacation_choice_of_reply` and `VacationReplyIntervals.php`. Report obsolete `[reply_intervals]` sections in `--check` and remove them with `--fix` while preserving other INI settings and file permissions. The web form and expiration job no longer need INI access. Set `POSTFIXADMIN_ROOT` for external expiration launchers.
- Update version, installation instructions, Vacation examples and tests for 4.1.0-rc.6.

- Move Vacation message inspection, database lookups, notification handling, reply composition and delivery coordination into app/Support/Pfa/Vacation/. Update the application before replacing an external copy of vacation.php. Add tests for both launch paths, rejected messages, retries and duplicate suppression.

- Move the Vacation guide and credits to DOCUMENTS/VACATION.md and DOCUMENTS/VACATION-CREDITS.txt, and the seven sample emails to tests/Fixtures/Vacation/. Add DOCUMENTS/VACATION-EXAMPLE.md with a complete setup and verification walkthrough. Update the installation guide, references and migration tests using example domains.

### Removed

- Remove ADDITIONS/VIRTUAL_VACATION/ and ADDITIONS/vacation-cron.php. Update Postfix to scripts/vacation.php and replace the old cron command with scripts/vacation.php --expire. Confirmed pipe migration recognizes the retired project path even after removal.

## 4.1.0-rc.5 (2026-12-18)

### Added

- Vacation CLI requires a MySQL alias_domain route. `--check` diagnoses routing without changes. `--fix` creates or reactivates the alias, comments the previous relay query when replacing it, and removes the matching legacy Vacation entry only after verifying MySQL. It rebuilds the index and preserves unrelated routes. Delivery is unchanged.
- Warn administrators that disabling a forward also affects alias-domain addresses that use it when alias domains are enabled. The warning is available in all 36 languages, with 34 translations marked for review.

### Fixed

- Load Vacation CLI support classes from the configured PFA Laravel installation when vacation.php runs outside the project tree.

### Changed

- Set the application version and installation guide to 4.1.0-rc.5. The database schema remains at revision 1860.
- Show active and MFA status with distinct, accessible icons in list views. Refresh the documentation screenshots and remove the release number from the gallery introduction.

- Align the key order in all language catalogs with lang/en.lang and document this convention in AGENTS.md.
- Remove legacy translator comment blocks from all 36 language files.

- Localize 59 previously missing or English-only interface strings in 34 additional languages and document the translation review convention in AGENTS.md.

- Document in AGENTS.md when to reuse, extend or create a handler or service for an operation.

- Clarify PHP and cron account permissions for Vacation and Fetchmail in INSTALL.md and DOCUMENTS/FETCHMAIL.md.

### Removed

- Remove the legacy Smarty escaping reference and retain the Blade output guidance in AGENTS.md.

## 4.1.0-rc.4 (2026-12-17)

### Changed

- Use the new PFA Laravel logo in the application and README. Custom theme logos remain supported.
- Replace both favicons with the mailbox icon and honor the configured theme_favicon. Remove the four legacy PNGs and map their theme_logo paths to the new logo.
- Remove the unused legacy background image mail_bg.gif.
- Center "PFA Laravel (NEW PostfixAdmin)" in the README and on both sign-in pages.
- Pin endroid/qr-code to 6.0.9 and use its constructor API for MFA enrollment QR codes.
- Update Guzzle, PSR-7, Symfony components and phpdotenv to resolve 28 security advisories in production dependencies.
- Upgrade Laravel to 13.48.0, Pao to 1.1.6, Pint to 1.33.0 and PHPUnit to 12.5.50. Refresh test dependencies and remove the unused myclabs/deep-copy package.
- Review `$CONF['backup']` before upgrading. It defaults to `'NO'`. An existing `'YES'` now enables SQL downloads for global administrators on MySQL/MariaDB or PostgreSQL in all environments, including production. Remove the obsolete `PFA_ALLOW_LOCAL_BACKUP` setting from `.env`.

### Added

- Include administrator preferences and the three broadcast queue tables in SQL downloads for MySQL, MariaDB and PostgreSQL.
- Download selected PostgreSQL tables with `pg_dump` from the Backup screen. See [client requirements and restore instructions](INSTALL.md#optional-sql-download).

- Run `bash ./install.sh` to install production dependencies and create a private `.env` with a new application key on first install. The HTTPS template disables debugging and keeps Redis optional. The installer also creates a private `pfa-config/config.local.php` with MySQL example settings, `ARGON2ID` and `configured=false`. Existing files are preserved.

- Configure the application time zone with `APP_TIMEZONE`. New installations use UTC. Existing installations without this setting use PHP's default time zone. Set `APP_TIMEZONE=UTC` on upgrade to keep the previous behavior.

### Fixed

- Make scripts/fetchmail.php executable and create missing runtime directories during setup, validation and polling. New configurations use /var/lib/postfixadmin/fetchmail by default. Existing INI paths and permissions are preserved.

## 4.1.0-rc.3 (2026-12-16)

### Added

- Add optional mailbox self-service for Fetchmail with `user_fetchmail` (default `NO`). Users manage only their own destination. Domain administrators retain access to their domains and global administrators to all rules. Both forms hide the password for configured OAuth endpoints.
- Add optional IMAP OAuth validation for Google and Microsoft, encrypted refresh tokens and automatic getmail6 polling. Report missing getmail6 before authorization and during scheduled polling. Password rules continue using Fetchmail.

### Security

- Require a fresh web sign-in after an account password changes or is reset, and reject sessions for deleted or disabled accounts. Existing sessions will need to sign in again after upgrading. When an administrator loses global privileges, requests denied by the current permissions return the browser to the administration home page.

### Changed

- Distribute the standalone Fetchmail runner as `scripts/fetchmail.php`. Update cron entries that call the old path inside the installation, or copy the standalone script to the polling host and use its installed path. Move the GUI connection check into application code.

- Move recovery code generation and delivery into a shared operation outside the HTTP controller.

- Refresh nine administration and mail server guides in Markdown. Run `bash DOCUMENTS/examples/postfix-mysql-maps.sh` to generate the [Postfix SQL maps](DOCUMENTS/POSTFIX_CONF.md).

- Compact the virtual list overview by placing the domain summary, counts, and list navigation in a shared row that wraps on narrow screens.

### Fixed

- Fix PHP 8.5 deprecation notices when the application, Fetchmail, or Vacation connects to MySQL over TLS.

## 4.1.0-rc.2 (2026-12-12)

### Changed

- Let superadmins create a source domain directly from the compact domain alias form, with a shortcut from the domain creation form.
- Apply the modern mailbox table to the All tab when modern_ui is enabled.
- Restore the title and add-mailbox button alignment in the modern mailbox toolbar.
- Match mailbox action spacing to aliases and show mailbox and SMTP status in one column.

### Security

- Update Composer dependencies with security advisories and verify the pinned Composer download before installation.
- Bind XML-RPC password checks to the authenticated mailbox, limit failed attempts, and apply the password policy to XML-RPC password changes.
- Require an explicit Fetchmail host and port allowlist for validation and polling. Configure it before upgrading an active runner. Arbitrary Fetchmail options and delivery commands are rejected by the runner.
- Support authenticated encryption for Fetchmail credentials with a shared key file. Re-save existing credentials after all consumers support the encrypted format.

## 4.1.0-rc.1 (2026-12-10)

### Changed

- Place the PostfixAdmin translation catalogs directly in `lang/`.
- Remove the unused Laravel starter migrations and their `database/` directory.
- Move Virtual Vacation to `ADDITIONS/VIRTUAL_VACATION/`. Update existing Postfix pipe commands and scheduled jobs that invoke the transport script.
- Replace legacy Perl and Python maintenance utilities in `ADDITIONS/` with PHP CLI tools and migrate `virtualmaildel.php` to the shared PostfixAdmin connection. Update scheduled jobs to use the PHP paths and review the new preview and apply options.
- Document contributions, frontend license notices, and migration from PostfixAdmin master and 4.0.
- Replace the standalone Bootstrap assets and Bootstrap Icons with Tabler 1.8.2 and Tabler Icons.

### Removed

- Remove the bundled Cyrus IMAP hook examples and their configuration. Review any hook commands that point directly into the checkout.

### Fixed

- Align the TOTP code field and confirmation button to the same width.
- Restore the 16 px base text size and improve the readability of the dashboard tiles.
- Align alphabetic pagination to the right in the domain and mailbox lists and give it a subtle background.

## 0.1.0-beta.12 (2026-12-09)

### Added

- Search the domain list by a partial domain name from the pagination row.

### Changed

- Shorten the Spanish and English TOTP verification prompts.

- Share the Blade quota meter between mailbox and domain lists.

- Use a compact verification card for the TOTP login challenge.

- Open the All tab when selecting a domain from the domain list.

- Use compact cards for both password recovery steps and shorter English and Spanish prompts when requesting a code.

- Refresh the README and screenshot gallery with current Setup, administration, and mailbox portal screens.

### Fixed

- Keep the TOTP verification card compact under the application content security policy.

- Render the Setup page before and after the setup password is configured.

## 0.1.0-beta.11 (2026-12-07)

### Added

- Test that mailbox table headers match rendered rows and that alias and vacation actions appear in the correct columns in both interface modes.

### Changed

- Render account and mailbox tables with a shared Blade component.

- Move DKIM into its own admin menu before Tools, with key actions followed by signing table actions.

- Move Add Alias Domain back to Virtual Addresses, where alias domains are listed.

### Fixed

- Resolve password recovery and reset portal selection from the registered route name.

## 0.1.0-beta.10 (2026-12-05)

### Added

- Require confirmation in an application dialog for each deletion or revocation, and keep list rows stable while the dialog is open.

- Choose the Tools menu layout with `$CONF['admin_tools_menu']` in `pfa-config/config.local.php`. The default `nested` uses submenus, and `flat` shows the actions in one dropdown.

### Changed

- Use `install.sh`. Install production dependencies by default, include development dependencies with `--dev`, and fall back to a local or downloaded Composer PHAR.

- Move administrator security and logout into the account menu at the right of the navigation bar.

- Move Add Alias Domain into Domains.

## 0.1.0-beta.9 (2026-12-01)

### Added

- Confirm Fetchmail rule deletion in a browser dialog that identifies the destination mailbox.

- Add the Fetchmail schema revision and document connection validation, scheduling, and polling behavior.

- Add opt-in Fetchmail connection validation and require a validated connection before polling.

- Add a Fetchmail dependency check that also runs before configuration is created.

### Changed

- Organize secondary administration links into collapsible groups under Tools and place Logout at the right of the expanded admin navigation.

- Use `YES` and `NO` for Fetchmail connection validation and report invalid INI values.

- Ship a smaller release ZIP with compiled assets and locked Composer dependencies installed separately. Run the production installation check to install them before validating the application.

- Simplify the Fetchmail administration list and show rule details on demand.

- Group connection and port settings in the Fetchmail administration form.

- Replace the bundled Perl Fetchmail runner with PHP. Import the existing settings, validate the new configuration, and update the scheduled job as described in [the Fetchmail guide](DOCUMENTS/FETCHMAIL.md).

- Group bundled hook sources under `ADDITIONS/HOOKS/` and index their configuration options. When a configuration executes a script directly from the checkout, update it to the new source path.

- Align the standalone Maildir and Dovecot hook examples with the Rspamd DKIM hook conventions.

### Fixed

- Create missing Laravel runtime directories before checking their permissions during production installation.

- Keep mailbox table columns and action buttons in place when toggling the account status in the modern interface.

- Load Vacation settings through the Laravel bootstrap so the worker uses the configured database and table mapping.

- Load the Fetchmail database settings from the selected PostfixAdmin installation.

### Removed

- Remove the obsolete webmail add-on, its archived password plugin, and the associated setup references.

### Documentation

- Document the actual arguments and stdin for the TOTP hooks in the example configuration.

## 0.1.0-beta.8 (2026-11-30)

### Added

- Verify mailbox operations with SQLite, MySQL and PostgreSQL in CI. Capture and check the mailbox welcome message with Mailpit.

### Changed

- Use shared mailbox create, update, status and delete operations from web and CLI. Keep alias synchronization and dependent record cleanup transactional and preserve configured callbacks and scripts.

- Use explicit mailbox lookups and list queries for web, CSV, CLI, DKIM signing, and Fetchmail. Keep account secrets out of the returned rows.

- Use explicit administrator and TOTP exception operations across web and CLI. Keep administrator domain assignments transactional and preserve the existing TOTP script arguments and failure messages.

- Use explicit shared lookup and write operations for DKIM keys, DKIM signing rules and Fetchmail. Keep private keys out of lists and exports and Fetchmail credentials write-only.

- Use explicit address alias operations for lookup, listing, creation, updates, and deletion across web, CLI, and XML-RPC. Preserve filters, access rules, and existing mailbox forwarding behavior.

- Use shared explicit operations for domain lookup, listing, creation, updates, and removal. Run configured scripts after the related database changes commit.

- Share field definitions across Laravel account operations and remove the old stateful base class.

### Fixed

- Make PostgreSQL schema setup work when the PL/pgSQL extension is already installed.

### Removed

- **Breaking configuration change.** Remove the legacy field builder. Update any local `PFAHandler::pacol()` calls to `App\Support\Pfa\AccountField::define()` before upgrading. Convert old option arrays to named arguments as shown in [the upgrade instructions](DOCUMENTS/ACCOUNT_FIELDS.md#upgrading-configuration-hooks).

- Remove the transitional stateful account workflow from web and CLI and retain shared form definitions and direct CRUD operations.

### Documentation

- Document the repeatable [administrator and mailbox operational test](DOCUMENTS/OPERATIONAL_TEST.md) for both UI modes.

## 0.1.0-beta.7 (2026-11-29)

### Added

- Add an installation check option to install only production Composer dependencies and show dependency funding links when Composer is available.

### Changed

- Use shared Laravel mailbox operations for web and CLI, including quota limits, alias synchronization, MFA reset and password recovery. Commit mailbox and alias writes together. Consume a recovery code in the same write that changes the password. Remove mailbox-specific app passwords and TOTP exceptions on deletion.

- Share address alias operations across administrator and mailbox forms, XML-RPC and CLI. Preserve local delivery and vacation destinations when changing forwarding, scope alias lists before pagination, and keep default destination preferences with the alias creation that saves them.

- Manage domains through shared Laravel operations for web and CLI, including scoped lists, DNS status and bulk SMTP controls. Create default aliases with the domain and delete related records in the same transaction. Domain CSV exports follow the list filters and SQLite shows the modification date.

- Share TOTP exception management across the dedicated forms and generic account editor. Validate the acting account’s password on create and edit, apply scope before pagination, and replace matching records in a transaction.

- Share vacation reply operations across the web interface, XML-RPC and the expiration command. Save vacation settings, the vacation alias destination and notification cleanup in one transaction. Honor vacation self-service settings and fall back to the default reply interval for invalid form input. Use a MySQL-compatible end date when XML-RPC clients omit it.

- Manage administrators through shared Laravel operations in the web interface and CLI. Save administrator details, domain assignments and the superadministrator flag together. The setup and recovery flows also use the new implementation. Administrator modification dates display on SQLite.

- Change the signed-in administrator’s password through a shared Laravel operation. Require the current password, a policy-compliant new password, and exact confirmation. The password form only writes the password and modification date.

- Manage Fetchmail accounts through shared Laravel operations for web and CLI. Keep existing credentials on edits with a blank password and preserve the storage format used by the Fetchmail script. Fetchmail modification dates display on SQLite.

- Use shared Laravel operations for DKIM signing rules in the web interface and CLI. Apply author scope before pagination and export the filtered signing list.

- Manage DKIM keys through shared Laravel operations for web and CLI, preserving signing-rule references and custom fields. DKIM CSV exports use the active list filters. Private keys stay out of lists, exports, and database error messages.

- Use the shared Laravel operation for self-service mailbox display-name editing, including the existing post-edit script and audit entry. Remove the legacy display-name handler.

- Share submitted field processing between the generic account form and the domain alias form.

- Validate domain alias search modes and status changes in the shared service so callers can handle errors without an HTTP request.

### Fixed

- Preserve exact mailbox username and active-state search filters in virtual mailbox lists, pagination and CSV downloads ([#1216](https://github.com/postfixadmin/postfixadmin/pull/1216)).

### Removed

- Remove the unused Laravel base controller.

## 0.1.0-beta.6 (2026-11-28)

### Added

- Show and manage SMTP access for all mailboxes in a domain when the SMTP flag is enabled, following PostfixAdmin [#1223](https://github.com/postfixadmin/postfixadmin/pull/1223). The domain indicator tooltip shows the enabled and total mailbox counts.

### Changed

- Use the Laravel domain alias service for CLI operations and the domain deletion check. Interactive CLI add and update support target selection. The Laravel service also uses the existing custom field hook in the web interface and CLI. The old domain alias handler has been removed.

- Use Laravel queries for the generic domain alias list, including filtering, pagination and CSV export. The CSV follows the list filters, and SQLite displays the modification date.

- Manage domain aliases from the virtual account list with Laravel database queries and validation on the existing PostfixAdmin schema. The classic and modern interfaces keep their current forms and actions.

- Clarify the page-expired message and tell users to select Continue and retry, following PostfixAdmin [#1221](https://github.com/postfixadmin/postfixadmin/pull/1221).

- Improve the session-expired page with a centered, responsive warning card.

### Fixed

- Render the line break in the Spanish catch-all help on the alias creation form.

## 0.1.0-beta.5 (2026-11-28)

### Changed

- Use plain text in Bulgarian, Czech, Galician, and Ukrainian messages ported from PostfixAdmin [#1215](https://github.com/postfixadmin/postfixadmin/pull/1215).

- Improve the default Vacation subject and plain-text message in English and Spanish.

- Refine top navigation spacing and current-page indicators under the modern interface setting.

### Fixed

- Apply schema revision 1859 from PostfixAdmin [#1215](https://github.com/postfixadmin/postfixadmin/pull/1215) to decode stored descriptions for app passwords and TOTP exceptions once.

### Removed

- Exclude development-only tooling configuration from the installable ZIP.

- Remove unused Laravel starter views, demo assets, sample user data, and the example console command.

### Documentation

- Document the PHP-FPM read access required by the Vacation form.

## 0.1.0-beta.4 (2026-11-24)

### Added

- Add a deployment check script to clear local Laravel caches and validate the installation.

- Add responsive admin and mailbox dashboards to the optional modern interface.

- Apply the optional modern layout to alias and domain alias lists.

### Changed

- Update Bootstrap to 5.3.9 and Bootstrap Icons to 1.13.2.

### Removed

- Remove the unused jQuery 3.7.0 asset.

## 0.1.0-beta.3 (2026-11-22)

### Added

- Show the complete version history from the bundled changelog on the version screen.

### Changed

- Compact administrative creation forms in the optional modern interface, including mailboxes, aliases, and domains.

### Fixed

- Keep domain names and DNS warnings on one line in the modern domain list.

- Determine the compact form layout from the administrative create route and the modern interface setting to avoid an undefined view variable.

- Keep DNS warnings next to domain names and match the modern domain quota label to the meter.

### Documentation

- Document how to clear compiled Blade views after extracting a release ZIP over an existing installation.

## 0.1.0-beta.2 (2026-11-22)

### Added

- Add a global modern interface setting and an optional mailbox-list preview with domain and status filters, quota meters above their values, grouped actions, and a configuration switch back to the classic view. When enabled, the virtual account list opens the preview by default. The Domains list also uses the modern layout and quota meters.

### Fixed

- Restrict the administrator password handler to the signed-in administrator and disable deletion through that handler ([#1214](https://github.com/postfixadmin/postfixadmin/pull/1214)).

- Scope virtual search to the selected domain or all permitted domains, add the search icon, and export CSV with the same filters as the list ([#1216](https://github.com/postfixadmin/postfixadmin/pull/1216)).

## 0.1.0-beta.1 (2026-11-22)

### Added

- Support PHP 8.3 through 8.5 in the release package and check each PHP version in CI.

- Validate fresh installs and the 1857 to 1858 schema upgrade on MySQL 9.7.4, PostgreSQL 16.15, and SQLite in WSL. The tests used synthetic data and table prefixes, verified that rerunning the upgrade found no pending revisions, and included an isolated MySQL copy of the master schema. MariaDB was outside that test run.

- Show version notes from the bundled changelog on the update screen.

### Changed

- Use the configured display version when set and fall back to the packaged version.

- Align sign-in labels, the password-change action, and TOTP footer controls with PostfixAdmin master.

- Restore the broadcast form layout and the setup password confirmation and headings.

- Match virtual-list action columns, mailbox destinations, the quota text colors, and the status legend to PostfixAdmin master.

- Restore the placement of headers, fields, and footer actions in account forms and administrative tools.

- Restore list action buttons, disabled and unlimited limit labels, and desktop dropdown widths for long labels.

- Restore missing icons, captions, status summaries, and controls across sign-in, account forms, messaging, reports, and virtual lists.

- Restore the shared light and dark theme switch with the same initial theme as PostfixAdmin master.

- Restore the responsive admin and mailbox navigation bars and dashboard action buttons with Bootstrap Icons. Open dropdowns on mouse hover in the expanded desktop bar, as in PostfixAdmin master, and link the logo to the current portal dashboard.

### Fixed

- Resolve compiled icon fonts and CSS assets under the deployment subdirectory.

- Restore domain list tooltips, color-coded quota meters, and DNS and activation indicators. Restore mailbox quota, expiry, and status indicators.

- Show the PFA Laravel release version and send update checks to the project releases page.

### Documentation

- Document deployment environment settings and clarify that the release ZIP includes compiled assets.

- Document the Rocky Linux Apache alias, Laravel rewrite rules, configuration file permissions, and rollback steps.

## 0.1.0-alpha.1 (2026-11-21)

### Added

- Ported the PostfixAdmin administration and mailbox portals to Laravel routes and Blade views, including MFA and TOTP settings, broadcast queues, and account management.
- Added Artisan commands to refresh domain DNS status and expire vacation replies. Both commands support a dry run.
- Included the PostfixAdmin integration examples, documentation, and PHP Virtual Vacation transport.

### Changed

- Use the existing PostfixAdmin database and schema. Manage database settings in `pfa-config/config.local.php` and Laravel runtime settings in `.env`.
- Run PostfixAdmin schema revisions through the setup flow or the bundled CLI upgrade worker. This milestone includes schema revision 1858.
- Bundle the PFA stylesheet, Bootstrap 5.3.8, and Bootstrap Icons 1.13.1 as compiled assets in `public/build` in the release ZIP.
- Use the PHP Virtual Vacation transport, which requires the `mailparse` and `mbstring` PHP extensions.

### Fixed

- Require exactly one `@` in new alias identifiers while retaining regular and catch-all aliases ([#1214](https://github.com/postfixadmin/postfixadmin/pull/1214)).
- Escape domain validation messages once at the Blade rendering boundary ([#1215](https://github.com/postfixadmin/postfixadmin/pull/1215)).

## 2026-11-19

### Added

- Initialized the Laravel demo.
