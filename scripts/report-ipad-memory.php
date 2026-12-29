<?php

declare(strict_types=1);

// Use an isolated XCTest result, not log lines or RSS. The warm-up is not a metric sample.
if ($argc !== 3 || !ctype_digit($argv[2]) || (int) $argv[2] < 1) {
    fwrite(STDERR, "Usage: php scripts/report-ipad-memory.php result.xcresult measured-rounds\n");
    exit(2);
}

function results(string $kind, string $path): array
{
    $command = 'xcrun xcresulttool get test-results ' . $kind . ' --path ' . escapeshellarg($path);
    exec($command, $lines, $status);
    if ($status !== 0) {
        throw new RuntimeException("Cannot read XCTest $kind");
    }
    return json_decode(implode("\n", $lines), true, flags: JSON_THROW_ON_ERROR);
}

function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $n = count($values);
    return ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
}

$rounds = (int) $argv[2];
$summary = results('summary', $argv[1]);
if ($summary['result'] !== 'Passed' || $summary['totalTestCount'] !== 1 || $summary['passedTests'] !== 1) {
    throw new RuntimeException('Expected exactly one passing test');
}
$tests = results('metrics', $argv[1]);
if (
    count($tests) !== 1
    || $tests[0]['testIdentifier'] !== 'WorkspaceUITests/testTabCycles'
    || count($tests[0]['testRuns']) !== 1
) {
    throw new RuntimeException('Expected one testTabCycles run');
}
$app = json_decode(file_get_contents(__DIR__ . '/../myphp.json'), true, flags: JSON_THROW_ON_ERROR);
$series = [];
foreach (['physical_absolute', 'physical_peak', 'physical'] as $key) {
    $id = 'com.apple.dt.XCTMetric_Memory-' . $app['identifier'] . '.' . $key;
    $matches = array_values(array_filter(
        $tests[0]['testRuns'][0]['metrics'],
        static fn($m) => $m['identifier'] === $id,
    ));
    if (
        count($matches) !== 1
        || $matches[0]['unitOfMeasurement'] !== 'kB'
        || count($matches[0]['measurements']) !== $rounds
    ) {
        throw new RuntimeException("Expected $rounds $key measurements in kB");
    }
    $series[] = $matches[0]['measurements'];
}
[$end, $peak, $delta] = $series;
echo
    "# Browser process only — XCTest physical memory\n\nWarm-up excluded. No WebContent, GPU or networking processes.\n\n";
echo "| Round | End (kB) | Peak (kB) | Delta (kB) |\n|---:|---:|---:|---:|\n";
foreach ($end as $i => $value) {
    printf("| %d | %.0f | %.0f | %+.0f |\n", $i + 1, $value, $peak[$i], $delta[$i]);
}
printf("\nFirst to last: %+.0f kB. Peak: %.0f kB.\n", $end[$rounds - 1] - $end[0], max($peak));
if ($rounds >= 10) {
    $tail = array_slice($end, -10);
    printf("Last ten span: %.0f kB.\n", max($tail) - min($tail));
    foreach (array_chunk($end, 5) as $i => $group) {
        printf("\nRounds %d–%d median: %.0f kB.\n", ($i * 5) + 1, ($i * 5) + count($group), median($group));
    }
}
