#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
base=http://127.0.0.1:18660
for role in admin member; do
    jar=".runtime/$role.jar"
    rm -f "$jar"
    action=$(curl -fsS -c "$jar" "$base/admin/login.php" | sed -n 's/.*<form action="\([^"]*\)".*/\1/p')
    [[ "$action" == "$base/"* ]]
    curl -sS -b "$jar" -c "$jar" -o /dev/null -w "login $role %{http_code}\n" \
        -e "$base/admin/login.php" --data-urlencode "name=fixture$role" \
        --data-urlencode "password=fixture-$role-password" "$action"
    curl -sS -b "$jar" -c "$jar" -o /dev/null -w "comment $role %{http_code}\n" \
        -e "$base/archives/3/" --data-urlencode "text=Fixture $role comment" \
        --data-urlencode "mail=ignored@example.test" --data-urlencode "author=Ignored" "$base/archives/3/comment"
done
