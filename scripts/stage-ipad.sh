#!/bin/sh
# The CLI's Chromium flag applies to a whole project. Stage the shared PHP
# workspace and catalogs, not the desktop bootstrap, CEF configuration or data.
set -eu
cd "$(dirname "$0")/.."
mkdir -p .myphp
project=$(mktemp -d "$PWD/.myphp/ipad.XXXXXXXX")
mkdir -p "$project/src/State" "$project/src/Views" "$project/locales"
php scripts/stage-ipad-identity.php "$project"
cp ipad/app.php ipad/WebKitPreview.php view.php "$project/"
php scripts/check-ipad-location.php "$project"
cp src/*.php "$project/src/"
cp src/State/*.php "$project/src/State/"
cp src/Views/*.php "$project/src/Views/"
cp locales/Locales.php locales/*.json "$project/locales/"
printf '%s\n' "$project"
