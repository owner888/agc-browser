#!/bin/sh
# Standalone XCTest control for an already booted iPad simulator; no browser launch or profile access.
set -eu
id=${1:?Usage: sh scripts/check-ipad-runner.sh SIMULATOR-UDID}
case "$id" in *[!0-9a-fA-F-]*) echo 'Expected a simulator UDID' >&2; exit 2;; esac
case "$(xcrun simctl getenv "$id" SIMULATOR_MODEL_IDENTIFIER)" in
    iPad*) ;;
    *) echo 'Expected a booted iPad simulator' >&2; exit 2;;
esac
work=$(mktemp -d "${TMPDIR:-/tmp}/agc-runner.XXXXXXXX")
echo "Runner evidence: $work"
cp -R "$(dirname "$0")/../tests/ipad-ui" "$work/"
result="$work/runner.xcresult"
status=0
xcodebuild test -project "$work/ipad-ui/Workspace.xcodeproj" -scheme Workspace \
    -destination "platform=iOS Simulator,id=$id" -parallel-testing-enabled NO \
    -only-testing:WorkspaceUITests/WorkspaceUITests/testRunnerEnvironment \
    -test-timeouts-enabled YES -default-test-execution-time-allowance 60 -maximum-test-execution-time-allowance 60 \
    GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_RUNNER_CONTROL=1 \
    -derivedDataPath "$work/build" -resultBundlePath "$result" >"$work/runner.log" 2>&1 || status=$?
# A runner restart can log a successful empty suite after the original test timed out.
# Keep the aggregate even on failure, but never override a failing xcodebuild status.
if [ "$status" -ne 0 ]; then
    tail -30 "$work/runner.log" >&2
fi
if ! xcrun xcresulttool get test-results summary --path "$result" >"$work/summary.json"; then
    if [ "$status" -ne 0 ]; then exit "$status"; fi
    exit 1
fi
php -r '
    $s = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    if ($s["result"] !== "Passed" || $s["totalTestCount"] !== 1 || $s["passedTests"] !== 1) {
        foreach ($s["testFailures"] ?? [] as $failure) {
            fwrite(STDERR, $failure["testName"] . ": " . $failure["failureText"] . PHP_EOL);
        }
        exit((int) $argv[2] ?: 1);
    }
    exit((int) $argv[2]);
' "$work/summary.json" "$status"
echo 'PASS: iPad XCTest runner only (browser not launched)'
