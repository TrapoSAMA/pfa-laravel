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
The framework's copyright and license are included with its Composer package
in vendor/laravel/framework/LICENSE.md in the installable ZIP.

## Bundled dependencies

Keep the notices included in each Composer package when assembling the ZIP.
The production package versions and declared licenses are in composer.lock.
The frontend bundle also includes the compiled code and assets of the following
packages. Distribute these notice files with the bundle.

| Package | Version | License notice |
| --- | --- | --- |
| Bootstrap | 5.3.9 | [MIT](licenses/bootstrap/LICENSE) |
| Bootstrap Icons | 1.13.2 | [MIT](licenses/bootstrap-icons/LICENSE) |

## Release review

The production lockfile includes phpoption/phpoption 1.10.0 under Apache-2.0.
Both vlucas/phpdotenv 5.8.0 and graham-campbell/result-type 1.2.0 require
PhpOption ^1.10. The only stable 1.10 release in the registry is Apache-2.0.
Older releases checked also use Apache terms. Composer rejects 1.9.6 with the
current dependency set.
An isolated prototype replaced version 1.10.0 without updating other
dependencies. On PHP 8.4, Laravel booted and passed the 39 project tests,
.env interpolation checks, and configuration caching. This verifies the
current consumers only. The prototype is outside the production lockfile.
[PhpOption upstream](https://github.com/schmittjoh/php-option)

The Free Software Foundation identifies Apache-2.0 as compatible with GPLv3
and incompatible with GPLv2. In addition to the difference in PostfixAdmin's
upstream notices, postfixadmin/password-hashing 0.0.2 uses the legacy GPL-2.0
identifier, which SPDX lists as GPL version 2 only. Confirm the applicable
grants for both upstream components before
declaring a license for the combined package or publishing another ZIP.
If a combined component is limited to GPLv2, resolve the dependency combination
or obtain the applicable permission before distribution.
[GNU license compatibility guidance](https://www.gnu.org/licenses/license-compatibility.html)
[SPDX GPL-2.0 identifier](https://spdx.org/licenses/GPL-2.0.html)

When distributing a ZIP, make the corresponding source available with the same
release. Verify that it matches the tag and includes the preferred form for
modification, applicable notices, and the scripts and locked inputs used
to build and install the shipped artifacts. Record the verification with the
release. [GNU GPL version 2, section 3](https://www.gnu.org/licenses/old-licenses/gpl-2.0.en.html)


An unpacked source release without vendor/ is under review. The ZIP already
includes check-install.sh. Before adopting that layout, verify that --prod can
run Composer before the vendor/autoload.php check, and test installation from
an extracted ZIP with no vendor directory.
