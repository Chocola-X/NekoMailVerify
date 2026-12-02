#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
root=$(realpath ../../../..)
runtime="$PWD/.runtime"
site="$runtime/site"
mkdir -p "$site/usr/"{themes,plugins}
cp -a "$root"/{var,install,index.php,install.php,admin} "$site/"
cp -a "$root/usr/themes/default" "$site/usr/themes/"
for entry in "$root"/usr/themes/NekoEcho/*; do
    case ${entry##*/} in inspire|node_modules) continue;; esac
    mkdir -p "$site/usr/themes/NekoEcho"
    cp -a --reflink=auto "$entry" "$site/usr/themes/NekoEcho/"
done
cp -a "$root/usr/plugins/CommentNotifier" "$site/usr/plugins/"
cd "$site"
if [[ ! -e config.inc.php ]]; then
    TYPECHO_DB_ADAPTER=Pdo_SQLite TYPECHO_DB_FILE=fixture.db TYPECHO_SITE_URL=http://127.0.0.1:18660 TYPECHO_USER_NAME=fixtureadmin \
        TYPECHO_USER_PASSWORD=fixture-admin-password TYPECHO_USER_MAIL=owner@example.test \
        php install.php
fi
php "$runtime/../seed.php"
