# Admin and mailbox operational test

Run this check after changes to account operations, authentication, forms, or
navigation. Use a disposable checkout and database initialized with the current
schema. Never run the delete, password, or mail steps against live accounts.

## Prepare the fixture

1. Install Composer dependencies and use the prebuilt frontend assets for
   the revision under test. Follow the [installation guide](../INSTALL.md) to
   configure the test database and validate the schema.
2. Use a superadmin, a domain administrator assigned to only one test domain,
   and two disposable domains with test mailboxes. Use reserved names such as
   `qa.test` and `other.test`. Keep a clean snapshot of the fixture.
3. Enable user forwarding, mailbox display-name editing, vacation, TOTP,
   app passwords, SMTP status, and the optional DKIM, Fetchmail and send-mail
   features you intend to test. Enable recovery for each portal being tested.
   Leave external scripts disabled, or point them to fixture scripts that record
   their arguments. Point SMTP to a local capture service such as Mailpit.
4. Use independent browser contexts for the admin and mailbox portals. Run
   the sequence with `modern_ui` disabled, then restore the database and run
   again with it enabled. Check the main screens at 1440 px and at 390 px.
   Exercise the light/dark switch separately from `modern_ui`.

## Administrator

| Step | Expected result |
| --- | --- |
| Sign in at `/login.php` and open the dashboard. Try invalid credentials first. | Login errors are visible. A valid login opens the dashboard and displays the correct account and menu. |
| Open the domain, alias-domain, mailbox, alias, administrator, DKIM, signing rule, Fetchmail and TOTP exception lists and edit forms. | The expected heading, fields, labels, buttons and back links are visible. Empty lists still provide navigation and permitted actions. Passwords and private keys are not rendered in list or CSV output. |
| Create a domain, save an edited description, create a mailbox and its separate address alias, then edit the mailbox display name. | The virtual list shows the domain and its records. The mailbox creates its own delivery alias. Changes persist after reloading. |
| Search by mailbox address, export CSV, deactivate and reactivate the mailbox. | The exported row matches the filter. Deactivation updates the mailbox and its delivery alias and blocks mailbox login. Reactivation restores login. In the modern list, the status badge changes without moving the columns or wrapping the action buttons. Repeat in Spanish around 1,258 px and confirm that horizontal scrolling stays inside the table at 390 px. |
| Sign in as the restricted domain admin and open its domain list. Try to edit a mailbox in the other domain. | Only authorized accounts and actions appear. The attempted change in the other domain fails and leaves the record intact. |
| Verify the activity log and open send-mail, broadcast, backup and account-security screens for the enabled features. | The log contains the test writes. Menu actions open the expected screens. With `$CONF['backup'] = 'NO'` the menu is hidden and direct downloads are blocked. With `'YES'` verify the download as a global administrator on disposable MySQL and PostgreSQL fixtures. Domain administrators and SQLite cannot download dumps. |
| For a mail integration run, send one test message or queue one broadcast against Mailpit, then inspect the captured messages and job status. | Recipients and contents match the fixture. No external SMTP service is contacted. |

## Mailbox user

| Step | Expected result |
| --- | --- |
| Sign in at `/users/login.php` with the mailbox created above. Try an admin-only URL in the same session. | The mailbox dashboard shows only user actions. Admin pages require a separate admin session. |
| Edit the display name and forwarding, leaving local delivery enabled. | The dashboard shows the new name and the delivery alias contains both the mailbox and its forward target. |
| Enable vacation with a test subject and body. Reopen the form and disable it. | Vacation activates and then stops. Existing forwarding remains intact. |
| Create and revoke an application password. Create and revoke a TOTP exception using a TEST-NET address such as `192.0.2.88`. | Each entry appears in its own list and disappears after revocation. |
| Change the mailbox password, sign out, and sign in with the new password. Enable TOTP, sign out, complete the MFA challenge, then disable TOTP. | The new password works. The MFA step appears only while enabled. |
| Request password recovery using Mailpit, follow the captured link and verify that the token cannot be reused. | The recovery form works through the intended portal and accepts the token only once. |
| Sign out, then remove the test alias, mailbox and domain from the admin portal and sign out as admin. | Protected pages redirect to their respective login screens. The deleted records and the mailbox's own alias are gone. |

## Review and record

- Open a delete confirmation on each populated admin list in both UI modes.
  Cancel and verify that the row, columns, actions and record stay in place.
  Repeat and confirm against a disposable record. Check that the domain
  prompt names the domain and puts the irreversible-deletion warning on a
  separate line. Verify that Escape cancels and each subsequent attempt
  opens the dialog again. Repeat for bulk deletion and revocation.

- Check headings, field-to-label alignment, working navigation, form feedback,
  icons and readable actions. On narrow screens, check for clipped controls and
  unexpected page-wide horizontal scrolling. Tables may have their own scroll
  container.
- Review browser console errors and failed local asset requests. Keep
  screenshots of the admin list, the mailbox form and the mailbox dashboard
  for comparison. For screen changes, compare with the equivalent screen in
  PostfixAdmin master.
- Run `php artisan test --compact`. After pushing, wait for all GitHub Actions
  jobs on that commit. The workflow covers the SQLite/PHP matrix, Mailpit, and
  the MySQL and PostgreSQL schema and mailbox flows.
- Record the commit, database, browser, UI mode, operations verified, results
  and any cases that were deferred. Keep secrets and captured recovery links
  out of the report.

## Reference run

On 2026-11-30 at commit `e79f063`, the browser run used Chromium, a disposable
SQLite fixture, and loopback Mailpit. It completed 64 page visits in each
`modern_ui` mode. Domain, mailbox, and address-alias writes, scoped access,
filtered CSV, the mailbox self-service actions, direct mail, broadcast delivery,
and mailbox password recovery with token replay rejection all passed. DKIM,
Fetchmail, domain alias, administrator and TOTP exception administration screens
also loaded. An additional browser pass verified administrator recovery via
Mailpit, rejection of the used token, and login with the new password. The
automated suite passed with 39 tests and 895 assertions.

The selected mobile screens fit at 390 px. The superadmin navigation with all
tested options enabled produced a 1,566 px document at a 1,440 px viewport in
both Laravel modes. The master fixture reproduced overflow at the same viewport
with a 1,458 px document. The Laravel fixture fit at 390, 1,024 and 1,600 px.
Track the 1,440 px case in future visual checks.

This browser run exercised the SQLite restriction on SQL backup. Verify the
SQL download on a local MySQL fixture when that area changes. Live DNS,
external hooks, real mail delivery, and POP/IMAP authentication are separate
integration checks.
