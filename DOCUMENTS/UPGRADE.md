# Upgrade PFA Laravel

Use the [installation and upgrade instructions](../INSTALL.md) for the
requirements, supported database revisions and commands for this release.

## Before replacing files

- Back up the database, `.env`, `pfa-config/config.local.php` and external hooks.
  Verify that you can restore them. Keep the existing `APP_KEY`.
- If another PostfixAdmin installation uses the same database, check its schema
  compatibility and designate one installation to perform the update.
- Rename any $CONF['edit_alias'] override in pfa-config/config.local.php to
  $CONF['edit_user_forwarding'] before upgrading. The old key is ignored.
  To keep personal forwarding edits disabled, set the new key to 'NO'.
  The default is 'YES'. Existing forwarding destinations are unchanged.
- Prepare a clean release directory. Compare local overrides with the new
  `pfa-config/config.inc.php` defaults. Review [custom fields](ACCOUNT_FIELDS.md)
  and [password formats](HASHING.md) before changing any passwords.

## Update the installation

1. Follow [INSTALL.md](../INSTALL.md) to install dependencies and restore local
   settings. Point the web server at `public/` and check write access to
   `storage/` and `bootstrap/cache/`.
2. Open `/setup.php` to inspect the installed database revision. Opening the
   page leaves the schema unchanged.
3. If an update is required, submit **Update schema** with the setup password
   or run the worker once from the project root.

   ```sh
   php scripts/pfa-upgrade.php
   ```

## Verify the scheduler

Check the [scheduler account and cron entry](../INSTALL.md#scheduled-maintenance)
after upgrading. Compare the existing entry with the paths printed by the
installer. Update the existing user crontab if the installation moved.

## Verify the result

Check the revision again, sign in and verify domain, mailbox and alias listings.
Test delivery and authentication with a test mailbox. If you use alias domains,
check the [Postfix lookup maps](POSTFIX_CONF.md). Review the
[operational test plan](OPERATIONAL_TEST.md) before reopening access.
