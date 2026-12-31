#!/bin/sh
# One installed Release workflow on a fresh, disposable iPad simulator.
set -eu
id=${1:?Usage: sh scripts/check-ipad-daily.sh SIMULATOR-UDID navigation|search}
case "$id" in *[!0-9a-fA-F-]*) echo 'Expected a simulator UDID' >&2; exit 2;; esac
case "${2:-}" in
    navigation) method=testDailyNavigationRestore;;
    search) method=testDailyKeywordResult;;
    *) echo 'Select navigation or search' >&2; exit 2;;
esac
case "$(xcrun simctl getenv "$id" SIMULATOR_MODEL_IDENTIFIER)" in
    iPad*) ;;
    *) echo 'Expected a booted iPad simulator' >&2; exit 2;;
esac
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/agc-daily.XXXXXXXX")
echo "Daily browsing evidence: $work"
app=$(xcrun simctl get_app_container "$id" com.agc.browser)
php "$root/scripts/check-ipad-location.php" "$app"
test "$(/usr/libexec/PlistBuddy -c 'Print :MyPHPProduction' "$app/Info.plist")" = true
exe=$(/usr/libexec/PlistBuddy -c 'Print :CFBundleExecutable' "$app/Info.plist")
xcrun nm -gU "$app/$exe" >"$work/symbols.txt"
if grep -Eq 'myphp_ext_(soak|input_memory)' "$work/symbols.txt"; then
    echo 'Expected the normal Release app, not a diagnostic bundle' >&2
    exit 2
fi
cp -R "$root/tests/ipad-ui" "$work/"
result="$work/workspace.xcresult"
status=0
python3 - "$work/xcodebuild.log" xcodebuild test -project "$work/ipad-ui/Workspace.xcodeproj" -scheme Workspace \
    -destination "platform=iOS Simulator,id=$id" -parallel-testing-enabled NO \
    -only-testing:"WorkspaceUITests/WorkspaceUITests/$method" \
    -test-timeouts-enabled YES -default-test-execution-time-allowance 150 -maximum-test-execution-time-allowance 150 \
    GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_DAILY_BROWSING=1 \
    -derivedDataPath "$work/build" -resultBundlePath "$result" <<'PY' || status=$?
import os, signal, subprocess, sys
with open(sys.argv[1], 'w') as log:
    p = subprocess.Popen(sys.argv[2:], stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
    try:
        status = p.wait(timeout=210)
    except subprocess.TimeoutExpired:
        os.killpg(p.pid, signal.SIGTERM)
        try:
            p.wait(timeout=10)
        except subprocess.TimeoutExpired:
            os.killpg(p.pid, signal.SIGKILL)
            p.wait()
        status = 124
    sys.exit(status)
PY
if [ "$status" -ne 0 ]; then
    tail -20 "$work/xcodebuild.log" >&2
fi
if ! xcrun xcresulttool get test-results summary --path "$result" >"$work/summary.json"; then
    [ "$status" -ne 0 ] || status=1
    exit "$status"
fi
php -r '
    $s = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $ok = $s["result"] === "Passed" && $s["totalTestCount"] === 1 && $s["passedTests"] === 1;
    exit((int) $argv[2] ?: ($ok ? 0 : 1));
' "$work/summary.json" "$status"
echo "PASS: $method"
