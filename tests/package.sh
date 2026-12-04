#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version=$(git show HEAD:Plugin.php | sed -n 's/^ \* @version //p')
if [[ ! $version =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z]+([.-][0-9A-Za-z]+)*)?$ ||
      $# -gt 1 || ($# -eq 1 && $1 != "v$version") ]]; then
    printf '%s\n' 'Expected a valid @version in the committed Plugin.php and a matching v<version> tag.' >&2
    exit 1
fi

mkdir -p dist
work=$(mktemp -d "$PWD/dist/.package-XXXXXX")
trap 'rm -rf -- "$work"' EXIT
archive="NekoMailVerify-$version.zip"
git -c tar.umask=0022 archive --format=tar --prefix=NekoMailVerify/ HEAD \
    Plugin.php Confirm.php Action.php panel.php README.md CHANGELOG.md LICENSE assets src templates data vendor bin |
    tar -xf - -C "$work"
find "$work/NekoMailVerify" -type d -exec chmod 755 {} +
find "$work/NekoMailVerify" -type f -exec chmod 644 {} +
(cd "$work" && zip -qr "$archive" NekoMailVerify)
unzip -tq "$work/$archive"
mv -f "$work/$archive" "dist/$archive"
cd dist
sha256sum "$archive" > "$archive.sha256"
