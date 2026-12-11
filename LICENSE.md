# Licensing and third-party notices

## PostfixAdmin and Laravel

PFA Laravel derives application code, translations, templates, and artwork
from [PostfixAdmin](https://github.com/postfixadmin/postfixadmin). Preserve
the [original copyright and license notice](licenses/postfixadmin/LICENSE.TXT)
and the [GNU GPL version 2 text](licenses/postfixadmin/GPL-LICENSE.TXT).
The original notice grants version 2 or any later version. The upstream Composer
metadata declares GPL-2.0-only. Source-file notices remain in place while the
scope of that difference is reviewed.

The project also incorporates the [Laravel application skeleton](https://github.com/laravel/laravel)
and uses the Laravel framework. Laravel's MIT terms apply to those components.
The [Laravel MIT notice](licenses/laravel/LICENSE.md) is included in this
repository. Composer installs the framework with its own notice under
`vendor/laravel/framework/`.

## Bundled dependencies

Keep the notices included in each Composer package. The production package
versions and declared licenses are recorded in `composer.lock`. Current release
ZIPs install these packages separately with Composer.

Distribute the following notices with the current frontend assets.

| Component | Version | License notice |
| --- | --- | --- |
| Tabler | 1.4.0 | [MIT](public/assets/tabler/LICENSE) |
| Tabler Icons | 3.34.1 | [MIT](public/assets/tabler/LICENSE.icons) |
| Bootstrap, incorporated in the Tabler bundle | 5.3.7 | [MIT](licenses/bootstrap/5.3.7-LICENSE) |
| Popper, incorporated in the Tabler JavaScript | 2.11.8 | [MIT](licenses/popper/LICENSE.md) |

The [standalone Bootstrap notice](licenses/bootstrap/LICENSE) and the
[Bootstrap Icons notice](licenses/bootstrap-icons/LICENSE) are retained for
earlier releases.

## Release ZIPs and Composer dependencies

The release ZIP contains the application, its built frontend assets, and
`composer.json` and `composer.lock`. It excludes `vendor/`. The lockfile
describes which PHP packages Composer downloads during installation, including
[PhpOption 1.10.0](https://github.com/schmittjoh/php-option) under Apache-2.0 and
[PostfixAdmin Password Hashing 0.0.2](https://github.com/postfixadmin/pacrypt),
which declares the [legacy GPL-2.0 identifier](https://spdx.org/licenses/GPL-2.0.html).

If a future package includes those Composer dependencies, review the upstream
grants for that distribution. The Free Software Foundation identifies
Apache-2.0 as compatible with GPLv3 and incompatible with GPLv2.
[GNU license guidance](https://www.gnu.org/licenses/license-list.html#apache2)

When distributing a ZIP, make the corresponding source available with the same
release. Verify that it matches the tag and includes the preferred form for
modification, applicable notices, and the scripts and locked inputs used to
build and install the shipped artifacts.
[GNU GPL version 2, section 3](https://www.gnu.org/licenses/old-licenses/gpl-2.0.en.html)

Verify that `install.sh` can install production dependencies from
`composer.lock` and validate an extracted installation.
