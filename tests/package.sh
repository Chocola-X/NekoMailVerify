#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist
git archive --format=zip --prefix=NekoMailVerify/ --output=dist/NekoMailVerify-0.9.10-preview.zip HEAD \
    Plugin.php Confirm.php Action.php panel.php README.md CHANGELOG.md LICENSE assets src templates data vendor bin docs
unzip -tq dist/NekoMailVerify-0.9.10-preview.zip
cd dist
sha256sum NekoMailVerify-0.9.10-preview.zip > NekoMailVerify-0.9.10-preview.zip.sha256
