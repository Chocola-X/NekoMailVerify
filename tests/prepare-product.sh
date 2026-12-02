#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
site=tests/.runtime/site
if [[ ${NMV_TEST_MARIADB:-} == 1 ]]; then
    site=tests/.runtime/mariadb-fixture/site
fi
[[ -f "$site/config.inc.php" ]] || bash tests/setup.sh
target="$site/usr/plugins/NekoMailVerify"
mkdir -p "$target"
cp -a Plugin.php Confirm.php Action.php panel.php assets src templates data vendor "$target/"
if ! grep -q 'NMV_ISOLATED_HTTP' "$site/config.inc.php"; then
    cat >> "$site/config.inc.php" <<'PHP'
define('NMV_ISOLATED_HTTP', true);
define('NMV_SMTP_PASSWORD', 'fixture');
PHP
fi
