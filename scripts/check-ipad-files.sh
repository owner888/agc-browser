#!/bin/sh
# Read-only companion to testFilesExport. Use only a disposable iPad simulator.
set -eu
id=${1:?Usage: sh scripts/check-ipad-files.sh SIMULATOR-UDID before|after}
case ${2:-} in
    before) expected=0 ;;
    after) expected=1 ;;
    *) exit 2 ;;
esac
data=$(xcrun simctl get_app_container "$id" com.agc.browser.ipad.preview data)
local=$(xcrun simctl get_app_container "$id" com.apple.DocumentsApp groups |
    awk '$1 == "group.com.apple.FileProvider.LocalStorage" { sub(/^[^[:space:]]+[[:space:]]+/, ""); print }')
test -d "$local" && test -d "$data" || exit 1
file="$local/File Provider Storage/Download.txt"
db="$data/Library/Application Support/AGC Browser Preview/ipad-workspace.store"
if [ "$expected" = 0 ]; then
    test ! -e "$file" && test ! -L "$file" || { echo 'Use a clean local Files provider.' >&2; exit 1; }
else
    test -f "$file" && test ! -L "$file" || { echo 'Missing local export.' >&2; exit 1; }
    printf 'Hello, World!\n' | cmp -s - "$file" || { echo 'Unexpected export bytes.' >&2; exit 1; }
fi
count=$(sqlite3 -readonly "$db" "SELECT count(*) FROM BrowserDownloadRecord
    WHERE name='Download.txt' AND status='completed' AND size=14 AND path=''
    AND url IN ('https://www.selenium.dev', 'https://www.selenium.dev/');")
test "$count" = "$expected" || { echo 'Unexpected completed receipt count.' >&2; exit 1; }
echo "PASS: local Files fixture ($2), $count completed receipt(s)"
