# Contributing to PFA Laravel

Use [GitHub Issues](https://github.com/TrapoSAMA/pfa-laravel/issues) for bugs and
feature proposals specific to PFA Laravel. Include the PFA Laravel version or
commit, PHP version, database engine and schema revision when relevant. Describe
the expected and observed behavior and use sanitized examples. Keep sensitive
security details out of public issues.

## Pull requests

1. Fork the repository and branch from `main`.
2. Follow the [source installation guide](INSTALL.md#install-from-source) and use
   a disposable database or sanitized fixture when testing.
3. Run `php artisan test` and describe any relevant browser or integration
   checks in the pull request. Check both UI modes if a shared screen changes.
4. Record user-visible changes under **Unreleased** in [CHANGELOG.md](CHANGELOG.md).
5. Preserve upstream copyright notices and document any third-party code or
   assets you add. See the [licensing notes](THIRD-PARTY-NOTICES.md).

For translations, follow the [translation guide](DOCUMENTS/Translations.md).
