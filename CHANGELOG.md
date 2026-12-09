# Changelog

This file records user-visible changes, configuration changes, and upgrade notes for PFA Laravel. Add new entries under Unreleased as changes land and move them to a dated section when cutting a release or recording a milestone. The dates below mark project milestones.

## Unreleased

## 0.1.0-beta.12 (2026-12-09)

- Keep the TOTP verification card compact under the application content security policy.
- Shorten the Spanish and English TOTP verification prompts.

- Share the Blade quota meter between mailbox and domain lists.
- Use a compact verification card for the TOTP login challenge.
- Search the domain list by a partial domain name from the pagination row.
- Open the All tab when selecting a domain from the domain list.

## 0.1.0-beta.11 (2026-12-07)

- Render account and mailbox tables with a shared Blade component.
- Test that mailbox table headers match rendered rows and that alias and vacation actions appear in the correct columns in both interface modes.

- Resolve password recovery and reset portal selection from the registered route name.
- Move DKIM into its own admin menu before Tools, with key actions followed by signing table actions.
- Move Add Alias Domain back to Virtual Addresses, where alias domains are listed.

## 0.1.0-beta.10 (2026-12-05)

- Use `install.sh`. Install production dependencies by default, include development dependencies with `--dev`, and fall back to a local or downloaded Composer PHAR.
- Require confirmation in an application dialog for each deletion or revocation, and keep list rows stable while the dialog is open.

- Choose the Tools menu layout with `$CONF['admin_tools_menu']` in `pfa-config/config.local.php`. The default `nested` uses submenus, and `flat` shows the actions in one dropdown.
- Move administrator security and logout into the account menu at the right of the navigation bar.
- Move Add Alias Domain into Domains.

## 0.1.0-beta.9 (2026-12-01)

- Organize secondary administration links into collapsible groups under Tools and place Logout at the right of the expanded admin navigation.

- Confirm Fetchmail rule deletion in a browser dialog that identifies the destination mailbox.
- Use `YES` and `NO` for Fetchmail connection validation and report invalid INI values.
- Create missing Laravel runtime directories before checking their permissions during production installation.

- Ship a smaller release ZIP with compiled assets and locked Composer dependencies installed separately. Run the production installation check to install them before validating the application.

- Add the Fetchmail schema revision and document connection validation, scheduling, and polling behavior.

- Keep mailbox table columns and action buttons in place when toggling the account status in the modern interface.

- Add opt-in Fetchmail connection validation and require a validated connection before polling.

- Load Vacation settings through the Laravel bootstrap so the worker uses the configured database and table mapping.

- Load the Fetchmail database settings from the selected PostfixAdmin installation.

- Add a Fetchmail dependency check that also runs before configuration is created.

- Simplify the Fetchmail administration list and show rule details on demand.

- Group connection and port settings in the Fetchmail administration form.

- Replace the bundled Perl Fetchmail runner with PHP. Import the existing settings, validate the new configuration, and update the scheduled job as described in [the Fetchmail guide](DOCUMENTS/FETCHMAIL.md).

- Remove the obsolete webmail add-on, its archived password plugin, and the associated setup references.

- Group bundled hook sources under `ADDITIONS/HOOKS/` and index their configuration options. When a configuration executes a script directly from the checkout, update it to the new source path.

- Document the actual arguments and stdin for the TOTP hooks in the example configuration.

- Align the standalone Maildir and Dovecot hook examples with the Rspamd DKIM hook conventions.

## 0.1.0-beta.8 (2026-11-30)

- **Breaking configuration change.** Remove the legacy field builder. Update any local `PFAHandler::pacol()` calls to `App\Support\Pfa\AccountField::define()` before upgrading. Convert old option arrays to named arguments as shown in [the upgrade instructions](DOCUMENTS/ACCOUNT_FIELDS.md#upgrading-configuration-hooks).

- Remove the transitional stateful account workflow from web and CLI and retain shared form definitions and direct CRUD operations.

- Use shared mailbox create, update, status and delete operations from web and CLI. Keep alias synchronization and dependent record cleanup transactional and preserve configured callbacks and scripts.

- Use explicit mailbox lookups and list queries for web, CSV, CLI, DKIM signing, and Fetchmail. Keep account secrets out of the returned rows.

- Use explicit administrator and TOTP exception operations across web and CLI. Keep administrator domain assignments transactional and preserve the existing TOTP script arguments and failure messages.

- Use explicit shared lookup and write operations for DKIM keys, DKIM signing rules and Fetchmail. Keep private keys out of lists and exports and Fetchmail credentials write-only.

- Use explicit address alias operations for lookup, listing, creation, updates, and deletion across web, CLI, and XML-RPC. Preserve filters, access rules, and existing mailbox forwarding behavior.

- Use shared explicit operations for domain lookup, listing, creation, updates, and removal. Run configured scripts after the related database changes commit.

- Share field definitions across Laravel account operations and remove the old stateful base class.

- Make PostgreSQL schema setup work when the PL/pgSQL extension is already installed.

- Verify mailbox operations with SQLite, MySQL and PostgreSQL in CI. Capture and check the mailbox welcome message with Mailpit.

- Document the repeatable [administrator and mailbox operational test](DOCUMENTS/OPERATIONAL_TEST.md) for both UI modes.

## 0.1.0-beta.7 (2026-11-29)

- Add an installation check option to install only production Composer dependencies and show dependency funding links when Composer is available.

- Use shared Laravel mailbox operations for web and CLI, including quota limits, alias synchronization, MFA reset and password recovery. Commit mailbox and alias writes together. Consume a recovery code in the same write that changes the password. Remove mailbox-specific app passwords and TOTP exceptions on deletion.

- Share address alias operations across administrator and mailbox forms, XML-RPC and CLI. Preserve local delivery and vacation destinations when changing forwarding, scope alias lists before pagination, and keep default destination preferences with the alias creation that saves them.

- Remove the unused Laravel base controller.

- Manage domains through shared Laravel operations for web and CLI, including scoped lists, DNS status and bulk SMTP controls. Create default aliases with the domain and delete related records in the same transaction. Domain CSV exports follow the list filters and SQLite shows the modification date.

- Preserve exact mailbox username and active-state search filters in virtual mailbox lists, pagination and CSV downloads (#1216).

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

## 0.1.0-beta.6 (2026-11-28)

- Use the Laravel domain alias service for CLI operations and the domain deletion check. Interactive CLI add and update support target selection. The Laravel service also uses the existing custom field hook in the web interface and CLI. The old domain alias handler has been removed.

- Use Laravel queries for the generic domain alias list, including filtering, pagination and CSV export. The CSV follows the list filters, and SQLite displays the modification date.

- Render the line break in the Spanish catch-all help on the alias creation form.

- Manage domain aliases from the virtual account list with Laravel database queries and validation on the existing PostfixAdmin schema. The classic and modern interfaces keep their current forms and actions.

- Show and manage SMTP access for all mailboxes in a domain when the SMTP flag is enabled, following PostfixAdmin #1223. The domain indicator tooltip shows the enabled and total mailbox counts.

- Clarify the page-expired message and tell users to select Continue and retry, following PostfixAdmin #1221.

- Improve the session-expired page with a centered, responsive warning card.

## 0.1.0-beta.5 (2026-11-28)

- Apply schema revision 1859 from PostfixAdmin #1215 to decode stored descriptions for app passwords and TOTP exceptions once.

- Use plain text in Bulgarian, Czech, Galician, and Ukrainian messages ported from PostfixAdmin #1215.

- Exclude development-only agent, editor, and npm configuration files from the installable ZIP.

- Remove unused Laravel starter views, demo assets, sample user data, and the example console command.

- Improve the default Vacation subject and plain-text message in English and Spanish.

- Document the PHP-FPM read access required by the Vacation form.

- Refine top navigation spacing and current-page indicators under the modern interface setting.

## 0.1.0-beta.4 (2026-11-24)

- Add a deployment check script to clear local Laravel caches and validate the installation.

- Add responsive admin and mailbox dashboards to the optional modern interface.

- Apply the optional modern layout to alias and domain alias lists.

- Update Bootstrap to 5.3.9 and Bootstrap Icons to 1.13.2.

- Remove the unused jQuery 3.7.0 asset.

## 0.1.0-beta.3 (2026-11-22)

- Keep domain names and DNS warnings on one line in the modern domain list.

- Determine the compact form layout from the administrative create route and the modern interface setting to avoid an undefined view variable.

- Show the complete version history from the bundled changelog on the version screen.

- Compact administrative creation forms in the optional modern interface, including mailboxes, aliases, and domains.

- Keep DNS warnings next to domain names and match the modern domain quota label to the meter.

- Document how to clear compiled Blade views after extracting a release ZIP over an existing installation.

## 0.1.0-beta.2 (2026-11-22)

- Restrict the administrator password handler to the signed-in administrator and disable deletion through that handler (#1214).
- Scope virtual search to the selected domain or all permitted domains, add the search icon, and export CSV with the same filters as the list (#1216).

- Add a global modern interface setting and an optional mailbox-list preview with domain and status filters, quota meters above their values, grouped actions, and a configuration switch back to the classic view. When enabled, the virtual account list opens the preview by default. The Domains list also uses the modern layout and quota meters.

## 0.1.0-beta.1 (2026-11-22)

- Support PHP 8.3 through 8.5 in the release package and check each PHP version in CI.

- Validate fresh installs and the 1857 to 1858 schema upgrade on MySQL 9.7.4, PostgreSQL 16.15, and SQLite in WSL. The tests used synthetic data and table prefixes, verified that rerunning the upgrade found no pending revisions, and included an isolated MySQL copy of the master schema. MariaDB was outside that test run.

- Use the configured display version when set and fall back to the packaged version.

- Show version notes from the bundled changelog on the update screen.

- Resolve compiled icon fonts and CSS assets under the deployment subdirectory.

- Restore domain list tooltips, color-coded quota meters, and DNS and activation indicators. Restore mailbox quota, expiry, and status indicators.

### Changed

- Align sign-in labels, the password-change action, and TOTP footer controls with PostfixAdmin master.

- Restore the broadcast form layout and the setup password confirmation and headings.

- Match virtual-list action columns, mailbox destinations, the quota text colors, and the status legend to PostfixAdmin master.

- Restore the placement of headers, fields, and footer actions in account forms and administrative tools.

- Restore list action buttons, disabled and unlimited limit labels, and desktop dropdown widths for long labels.

- Restore missing icons, captions, status summaries, and controls across sign-in, account forms, messaging, reports, and virtual lists.

- Restore the shared light and dark theme switch with the same initial theme as PostfixAdmin master.

- Restore the responsive admin and mailbox navigation bars and dashboard action buttons with Bootstrap Icons. Open dropdowns on mouse hover in the expanded desktop bar, as in PostfixAdmin master, and link the logo to the current portal dashboard.

### Fixed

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

- Initialized the Laravel demo.
