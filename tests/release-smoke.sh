#!/usr/bin/env bash
set -euo pipefail
umask 077
prefix=${1:-typecho_}
[[ $prefix =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]
cd "$(dirname "$0")/.."
root=$(realpath ../../..)
work=$(mktemp -d "$PWD/tests/.runtime/release-XXXXXX")
site="$work/site"
mkdir -p "$site/usr/plugins" "$site/usr/themes"
cp -a "$root"/{var,install,index.php,install.php,admin} "$site/"
cp -a "$root/usr/themes/default" "$site/usr/themes/"
version=$(git show HEAD:Plugin.php | sed -n 's/^ \* @version //p')
unzip -q "dist/NekoMailVerify-$version.zip" -d "$site/usr/plugins"
verify="$site/usr/plugins/NekoMailVerify/bin/uninstall.php"
(
    cd "$site"
    TYPECHO_DB_ADAPTER=Pdo_SQLite TYPECHO_DB_PREFIX="$prefix" TYPECHO_DB_FILE=release.db TYPECHO_SITE_URL=http://127.0.0.1:18669 \
    TYPECHO_USER_NAME=fixtureadmin TYPECHO_USER_PASSWORD=fixture-admin-password \
    TYPECHO_USER_MAIL=owner@example.test php install.php >/dev/null
)
cat > "$work/router.php" <<'PHP'
<?php
$site = __DIR__ . '/site';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($site . $path)) {
    return false;
}
chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';
require 'index.php';
PHP
php -S 127.0.0.1:18669 -t "$site" "$work/router.php" > "$work/php.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
base=http://127.0.0.1:18669
db="$site/usr/release.db"
jar="$work/jar"
for _ in {1..30}; do
    if curl --noproxy '*' -fsS "$base/admin/login.php" -o "$work/login.html" -c "$jar" 2>/dev/null; then break; fi
    sleep .1
done
login=$(sed -n 's/.*<form action="\([^"]*\)".*/\1/p' "$work/login.html")
[[ "$login" == "$base/"* ]]
curl --noproxy '*' -fsS -o /dev/null -b "$jar" -c "$jar" -e "$base/admin/login.php" \
    --data-urlencode 'name=fixtureadmin' --data-urlencode 'password=fixture-admin-password' "$login"
curl --noproxy '*' -fsS -o /dev/null -b "$jar" -c "$jar" "$base/admin/welcome.php"

action() {
    local op=$1 link status
    link=$(curl --noproxy '*' -fsS -b "$jar" "$base/admin/plugins.php" | sed -n "s/.*href=\"\([^\"]*$op=NekoMailVerify[^\"]*\)\".*/\1/p")
    [[ "$link" == "$base/"* ]]
    status=$(curl --noproxy '*' -fsS -o /dev/null -w '%{http_code}' -b "$jar" -e "$base/admin/plugins.php" "$link")
    [[ "$status" == 302 ]]
}

action activate
[[ $(sqlite3 "$db" "SELECT value FROM ${prefix}nmv_meta WHERE name='schema';") == 7 ]]
[[ $(sqlite3 "$db" "SELECT json_extract(value,'$.siteCount') FROM ${prefix}options WHERE name='plugin:NekoMailVerify';") == 100 ]]
[[ $(sqlite3 "$db" "SELECT count(*) FROM ${prefix}comments;") == 1 ]]
code=0
php "$verify" --confirm=DROP-NEKOMAILVERIFY-DATA 2>/dev/null || code=$?
[[ "$code" == 2 ]]
printf 'Prefix: %s\n' "$prefix"
printf '%s\n' 'Clean Typecho installed offline ZIP and activated schema v7; active uninstall refused.'
sqlite3 "$db" "UPDATE ${prefix}options SET value=json_set(value,'$.siteCount',41) WHERE name='plugin:NekoMailVerify';"
action deactivate
[[ $(sqlite3 "$db" "SELECT json_extract(value,'$.siteCount') FROM ${prefix}nmv_secrets WHERE name='settings';") == 41 ]]
action activate
[[ $(sqlite3 "$db" "SELECT json_extract(value,'$.siteCount') FROM ${prefix}options WHERE name='plugin:NekoMailVerify';") == 41 ]]
action deactivate
sqlite3 "$db" ".backup '$work/backup.db'"
php "$verify" --confirm=DROP-NEKOMAILVERIFY-DATA
[[ $(sqlite3 "$db" "SELECT count(*) FROM sqlite_master WHERE name GLOB '${prefix}nmv_*';") == 0 ]]
[[ $(sqlite3 "$db" "SELECT count(*) FROM ${prefix}comments;") == 1 ]]
sqlite3 "$db" ".restore '$work/backup.db'"
action activate
[[ $(sqlite3 "$db" "SELECT value FROM ${prefix}nmv_meta WHERE name='schema';") == 7 ]]
printf '%s\n' 'Deactivate/reactivate preserved settings, explicit uninstall preserved comments, and backup restore reactivated.'
