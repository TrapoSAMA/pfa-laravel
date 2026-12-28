#!/bin/sh
set -eu
umask 022

case "$#" in
    0)
        cd "$(dirname "$0")/.."
        version=$(sed -n '1s/^pfa-laravel (\([^)]*\)).*/\1/p' debian/changelog)
        output=$(realpath -m -- "debian/pfa-laravel_${version}_all.deb")
        ;;
    2)
        version=$1
        output=$(realpath -m -- "$2")
        cd "$(dirname "$0")/.."
        ;;
    *)
        printf '%s\n' 'Usage: debian/build.sh [DEB_VERSION OUTPUT.deb]' >&2
        exit 2
        ;;
esac
dpkg --validate-version "$version"
test -s public/build/manifest.json

stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
chmod 0755 "$stage"
app="$stage/usr/share/pfa-laravel"
docs="$stage/usr/share/doc/pfa-laravel"
install -d "$app/pfa-config" "$app/bootstrap" "$docs" "$stage/DEBIAN" "$stage/etc/pfa-laravel"

set --
while IFS= read -r path; do
    set -- "$@" "$path"
done < debian/pfa-laravel.install
git --git-dir=.git --work-tree=. ls-files --cached -z -- "$@" > "$stage/file-list"
tar --null --verbatim-files-from -cf "$stage/source.tar" -T "$stage/file-list"
tar -xf "$stage/source.tar" -C "$app"
rm -f "$stage/source.tar" "$stage/file-list"
cp -R public/build "$app/public/"
install -m 0644 .env.example "$docs/env.example"
install -m 0644 debian/copyright LICENSE.TXT GPL-LICENSE.TXT "$docs/"
gzip -n -9 -c debian/changelog > "$docs/changelog.Debian.gz"
install -m 0644 INSTALL.md "$docs/INSTALL.md"
install -m 0644 debian/README.Debian debian/apache.conf.example debian/nginx.conf.example "$docs/"

while read -r source destination; do
    ln -s "$source" "$stage/$destination"
done < debian/pfa-laravel.links

php -r '
    $manifest = json_decode(file_get_contents($argv[1]."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    if (!$manifest) {
        throw new RuntimeException("Empty asset manifest");
    }
    foreach ($manifest as $entry) {
        foreach (array_merge([$entry["file"]], $entry["css"] ?? [], $entry["assets"] ?? []) as $file) {
            if (!is_file($argv[1]."/".$file)) {
                throw new RuntimeException("Missing compiled asset: ".$file);
            }
        }
    }
' "$app/public/build"

(
    cd "$app"
    composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-plugins
    cp composer.json composer.json.original
    composer config platform-check true
    composer dump-autoload --no-dev --optimize --no-interaction --no-scripts --no-plugins
    mv composer.json.original composer.json
    composer check-platform-reqs --no-dev --no-interaction
    tar -czf vendor.tar.gz -C vendor .
    sha256sum composer.lock vendor.tar.gz > vendor.sha256
    rm -rf vendor
)

{
    printf 'Version: %s\n' "$version"
    sed -n '/^Package: /,$p' debian/control
    sed -n '/^Section: /p; /^Priority: /p; /^Maintainer: /p; /^Homepage: /p' debian/control
} > "$stage/DEBIAN/control"
install -m 0755 debian/pfa-laravel.postinst "$stage/DEBIAN/postinst"
install -m 0755 debian/pfa-laravel.postrm "$stage/DEBIAN/postrm"
dpkg-deb --root-owner-group --build "$stage" "$output"
