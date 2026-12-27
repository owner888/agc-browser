#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
test "$#" -eq 1 || exit 2
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
php -r 'require "src/BrowserContentBlocker.php";require "ipad/WebKitPreview.php";echo AgcBrowser\IPad\WebKitPreview::privacyRules();' > "$work/rules.json"
xcrun --sdk iphonesimulator clang -target arm64-apple-ios26.0-simulator -isysroot "$(xcrun --sdk iphonesimulator --show-sdk-path)" \
    -fobjc-arc -framework Foundation -framework UIKit -framework WebKit -Werror tests/ipad_content_rules.m -o "$work/filters"
xcrun simctl spawn "$1" "$work/filters" "$work/rules.json"