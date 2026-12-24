#!/bin/sh
# The CLI's Chromium flag applies to a whole project. Give WebKit only the
# shared shell, pure tab model and local fixture target, never a CEF project.
set -eu
cd "$(dirname "$0")/.."
mkdir -p .myphp
project=$(mktemp -d "$PWD/.myphp/ipad.XXXXXXXX")
mkdir "$project/src"
cp ipad/myphp.json ipad/app.php ipad/PreviewState.php view.php "$project/"
cp src/BrowserTabs.php "$project/src/"
printf '%s\n' "$project"
