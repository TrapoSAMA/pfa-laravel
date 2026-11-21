# Changelog

This file records user-visible changes, configuration changes, and upgrade notes for PFA Laravel. Add new entries under Unreleased as changes land and move them to a dated section when cutting a release or recording a milestone. The dates below mark project milestones.

## Unreleased

## 2026-11-21

### Added

- Ported the PostfixAdmin administration and mailbox portals to Laravel routes and Blade views, including MFA and TOTP settings, broadcast queues, and account management.
- Added Artisan commands to refresh domain DNS status and expire vacation replies. Both commands support a dry run.
- Included the PostfixAdmin integration examples, documentation, and PHP Virtual Vacation transport.

### Changed

- Use the existing PostfixAdmin MySQL database and schema. Manage database settings in `pfa-config/config.local.php` and Laravel runtime settings in `.env`.
- Run PostfixAdmin schema revisions through the setup flow or the bundled CLI upgrade worker. This milestone includes schema revision 1858.
- Bundle the PFA stylesheet, Bootstrap 5.3.8, and Bootstrap Icons 1.13.1 with Vite. Run `npm ci` and `npm run build` when preparing a deployment.
- Use the PHP Virtual Vacation transport, which requires the `mailparse` and `mbstring` PHP extensions.

### Fixed

- Require exactly one `@` in new alias identifiers while retaining regular and catch-all aliases ([#1214](https://github.com/postfixadmin/postfixadmin/pull/1214)).
- Escape domain validation messages once at the Blade rendering boundary ([#1215](https://github.com/postfixadmin/postfixadmin/pull/1215)).

## 2026-11-19

- Initialized the Laravel demo.
