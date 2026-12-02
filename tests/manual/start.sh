#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/../.."
plugin=$PWD
root=$(realpath ../../..)
work="$plugin/tests/.runtime/manual"
site="$work/site"
origin=http://127.0.0.1:18670
inbox=http://127.0.0.2:18671
mkdir -p "$work"
curl_local() { curl --noproxy '*' --max-time 10 "$@"; }

if [[ ! -x "$work/mailpit" ]]; then
    archive="$work/mailpit-v1.34.1.tar.gz"
    if [[ ! -f "$archive" ]]; then
        curl -fLsS --max-time 60 https://github.com/axllent/mailpit/releases/download/v1.34.1/mailpit-linux-amd64.tar.gz -o "$archive"
    fi
    printf '%s  %s\n' 018fb5d931f8d3725ea46839622fcb89ab2440a104186c7f410a74ada04895cc "$archive" | sha256sum -c
    tar -xzf "$archive" -C "$work" mailpit
fi

if [[ ! -f "$site/config.inc.php" ]]; then
    mkdir -p "$site/usr/"{themes,plugins/NekoMailVerify}
    cp -a "$root"/{var,install,index.php,install.php,admin} "$site/"
    cp -a "$root/usr/themes/default" "$site/usr/themes/"
    mkdir -p "$site/usr/themes/NekoEcho"
    for entry in "$root"/usr/themes/NekoEcho/*; do
        case ${entry##*/} in inspire|node_modules) continue;; esac
        cp -a --reflink=auto "$entry" "$site/usr/themes/NekoEcho/"
    done
    cp -a "$root/usr/plugins/CommentNotifier" "$site/usr/plugins/"
    cp -a Plugin.php Confirm.php Action.php panel.php assets src templates data vendor "$site/usr/plugins/NekoMailVerify/"
    (
        cd "$site"
        TYPECHO_DB_ADAPTER=Pdo_SQLite TYPECHO_DB_FILE=manual.db TYPECHO_SITE_URL="$origin" \
            TYPECHO_USER_NAME=testadmin TYPECHO_USER_PASSWORD='Nmv-Test-Admin!27' \
            TYPECHO_USER_MAIL=owner@example.test php install.php > "$work/install.log"
        printf "\ndefine('NMV_ISOLATED_HTTP', true);\n" >> config.inc.php
        php "$plugin/tests/manual/seed.php"
    )
fi

if ! curl_local -fsS "$inbox/api/v1/info" >/dev/null 2>&1; then
    printf '%s\n' 'fixture:fixture' > "$work/smtp-auth.txt"
    nohup env -i PATH="$PATH" "$work/mailpit" --listen 127.0.0.2:18671 --smtp 127.0.0.1:18672 \
        --allowed-hosts 127.0.0.2 --database "$work/mailpit.db" \
        --smtp-auth-file "$work/smtp-auth.txt" --smtp-auth-allow-insecure --smtp-disable-rdns \
        --smtp-allowed-recipients '(?i)@[^@]+\.test$' > "$work/mailpit.log" 2>&1 </dev/null &
    printf '%s\n' "$!" > "$work/mailpit.pid"
fi

if ! curl_local -fsS "$origin/admin/login.php" >/dev/null 2>&1; then
    nohup php -S 127.0.0.1:18670 -t "$site" "$plugin/tests/manual/router.php" \
        > "$work/typecho.log" 2>&1 </dev/null &
    printf '%s\n' "$!" > "$work/typecho.pid"
fi

for _ in {1..40}; do
    if curl_local -fsS "$inbox/api/v1/info" >/dev/null 2>&1 && curl_local -fsS "$origin/admin/login.php" >/dev/null 2>&1; then
        break
    fi
    sleep .25
done
curl_local -fsS "$inbox/api/v1/info" >/dev/null
curl_local -fsS "$origin/admin/login.php" >/dev/null

if [[ ! -f "$work/ready" ]]; then
    jar="$work/admin-bootstrap.cookies"
    login=$(curl_local -fsS -c "$jar" "$origin/admin/login.php" | sed -n 's/.*<form action="\([^"]*\)".*/\1/p')
    [[ "$login" == "$origin/"* ]]
    curl_local -fsS -b "$jar" -c "$jar" -e "$origin/admin/login.php" -o /dev/null \
        --data-urlencode name=testadmin --data-urlencode 'password=Nmv-Test-Admin!27' "$login"
    curl_local -fsS -b "$jar" -c "$jar" -o /dev/null "$origin/admin/welcome.php"
    activate=$(curl_local -fsS -b "$jar" "$origin/admin/plugins.php" | sed -n 's/.*href="\([^"]*[?&]activate=NekoMailVerify[^"]*\)".*/\1/p')
    if [[ -n "$activate" ]]; then
        [[ "$activate" == "$origin/"* ]]
        curl_local -fsS -b "$jar" -e "$origin/admin/plugins.php" -o /dev/null "$activate"
    fi
    sqlite3 "$site/usr/manual.db" "
        UPDATE typecho_options SET value=json_set(value,'$.smtpHost','127.0.0.1','$.smtpPort',18672,
            '$.smtpUser','fixture','$.fromAddress','sender@example.test','$.fromName','本地评论邮箱验证')
        WHERE name='plugin:NekoMailVerify' AND user=0;
        REPLACE INTO typecho_nmv_secrets(name,value) VALUES ('smtp','fixture');"
    touch "$work/ready"
fi

printf '评论测试页 %s/archives/1/\nTypecho 后台 %s/admin/\nMailpit 收件箱 %s/\n' "$origin" "$origin" "$inbox"
if [[ ${1:-} == --foreground ]]; then
    wait
fi
