#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
work="$PWD/tests/.runtime/manual"
for name in typecho mailpit; do
    [[ -r "$work/$name.pid" ]] || continue
    read -r pid < "$work/$name.pid"
    [[ $pid =~ ^[1-9][0-9]*$ && -r "/proc/$pid/cmdline" ]] || continue
    args=$(tr '\0' '\n' < "/proc/$pid/cmdline")
    if [[ $name == typecho ]]; then
        expected="$PWD/tests/manual/router.php"
    else
        expected="$work/mailpit"
    fi
    if grep -Fxq "$expected" <<< "$args"; then
        kill "$pid"
        printf '%s 已停止。\n' "$name"
    fi
done
