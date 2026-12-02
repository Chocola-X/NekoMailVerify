#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
root=$(realpath ../../../..)
runtime="$PWD/.runtime"
site="$runtime/site"
if [[ ${NMV_TEST_MARIADB:-} == 1 ]]; then
    socket=${NMV_MARIADB_SOCKET:?Set NMV_MARIADB_SOCKET to the isolated MariaDB socket}
    [[ $socket == /* && -S $socket ]]
    adapter=${NMV_MARIADB_ADAPTER:-Pdo_Mysql}
    [[ $adapter == Pdo_Mysql || $adapter == Mysqli ]]
    site="$runtime/mariadb-fixture/site"
fi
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
    export TYPECHO_USER_NAME=fixtureadmin TYPECHO_USER_PASSWORD=fixture-admin-password TYPECHO_USER_MAIL=owner@example.test
    if [[ ${NMV_TEST_MARIADB:-} == 1 ]]; then
        TYPECHO_DB_ADAPTER="$adapter" TYPECHO_DB_HOST="$socket" TYPECHO_DB_PORT=3306 TYPECHO_DB_DATABASE=nmv_fixture \
            TYPECHO_DB_USER=nmv_fixture TYPECHO_DB_CHARSET=utf8mb4 TYPECHO_SITE_URL=http://127.0.0.1:18674 \
            php -d extension=pdo_mysql -d extension=mysqli install.php
    else
        TYPECHO_DB_ADAPTER=Pdo_SQLite TYPECHO_DB_FILE=fixture.db TYPECHO_SITE_URL=http://127.0.0.1:18660 php install.php
    fi
fi
if [[ ${NMV_TEST_MARIADB:-} == 1 ]]; then
    php -d extension=pdo_mysql -d extension=mysqli "$runtime/../seed.php"
else
    php "$runtime/../seed.php"
fi
