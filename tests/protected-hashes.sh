#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../../../.."
find var admin usr/themes/NekoEcho usr/plugins/CommentNotifier usr/plugins/EmailVerifyer usr/plugins/CommentFilter \
    -name .git -prune -o -type f -print0 |
    sort -z | xargs -0 sha256sum
sha256sum index.php install.php install/SQLite.sql config.inc.php
