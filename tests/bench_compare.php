<?php
declare(strict_types=1);

// Cross-browser macOS benchmark helper: compares installed size, cold launch,
// process-tree RSS (main + all helpers/renderers/GPU) and idle CPU% across
// AGC Browser, Nook, Google Chrome, Safari and Arc on the same Mac.
//
// Run in an interactive macOS desktop session (not SSH background):
//   php tests/bench_compare.php [--run] [--samples=10] [--url=https://example.com]
// Without --run, prints installed bundle sizes & detected browsers only (safe, non-intrusive).

$doRun = in_array('--run', $argv, true);
$samples = 10;
$url = 'https://example.com';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--samples=')) { $samples = max(3, min(60, (int)substr($arg, 10))); }
    elseif (str_starts_with($arg, '--url=')) { $url = substr($arg, 6); }
}

$agcApp = realpath(__DIR__ . '/../dist/darwin-arm64/AGC Browser.app') ?: '';
$targets = [
    'AGC Browser' => ['app' => $agcApp, 'proc' => 'AGC Browser'],
    'Nook' => ['app' => '/Applications/Nook.app', 'proc' => 'Nook'],
    'Google Chrome' => ['app' => '/Applications/Google Chrome.app', 'proc' => 'Google Chrome'],
    'Safari' => ['app' => '/Applications/Safari.app', 'proc' => 'Safari'],
    'Arc' => ['app' => '/Applications/Arc.app', 'proc' => 'Arc'],
];

function appSizeMb(string $path): ?float
{
    if ($path === '' || !is_dir($path)) { return null; }
    $out = trim((string)shell_exec('du -sk ' . escapeshellarg($path) . ' 2>/dev/null'));
    if ($out === '' || !preg_match('/^(\d+)/', $out, $m)) { return null; }
    return (int)$m[1] / 1024.0;
}

/** Sums RSS (MB) and CPU (%) across every process matching $prefix (main + helpers/WebContent).
 * @return array{procs:int,rss_mb:float,cpu:float} */
function sampleProcessTree(string $prefix): array
{
    $raw = (string)shell_exec('ps -eo pid=,rss=,%cpu=,comm= 2>/dev/null');
    $procs = 0; $rssKb = 0; $cpu = 0.0;
    $needle = strtolower($prefix);
    foreach (explode("\n", trim($raw)) as $line) {
        if (!preg_match('/^\s*(\d+)\s+(\d+)\s+([0-9.]+)\s+(.+)$/', $line, $m)) { continue; }
        $comm = strtolower(trim($m[4]));
        if (str_contains($comm, $needle)) {
            ++$procs;
            $rssKb += (int)$m[2];
            $cpu += (float)$m[3];
        }
    }
    return ['procs' => $procs, 'rss_mb' => $rssKb / 1024.0, 'cpu' => $cpu];
}

echo "=== Cross-Browser macOS Benchmark ===\n";
if (!$doRun) {
    echo "(Inventory mode; pass --run in an interactive desktop session to measure live RSS & idle CPU)\n\n";
    printf("%-16s | %-12s | %s\n", 'Browser', 'Installed MB', 'Path');
    echo str_repeat('-', 78) . "\n";
    foreach ($targets as $name => $info) {
        $mb = appSizeMb($info['app']);
        printf("%-16s | %-12s | %s\n",
            $name,
            $mb !== null ? sprintf('%8.1f MB', $mb) : 'not found',
            $mb !== null ? $info['app'] : '-');
    }
    exit(0);
}

printf("%-16s | %-10s | %-10s | %-8s | %-10s | %-8s\n",
    'Browser', 'Bundle MB', 'Launch s', 'Procs', 'Tree RSS', 'Idle CPU');
echo str_repeat('-', 76) . "\n";

foreach ($targets as $name => $info) {
    $mb = appSizeMb($info['app']);
    if ($mb === null) { continue; }
    // Skip if already running so we don't disturb an active user session.
    if (sampleProcessTree($info['proc'])['procs'] > 0) {
        printf("%-16s | %7.1f MB | %-10s | %-8s | %-10s | %-8s\n", $name, $mb, 'running', '-', '-', '-');
        continue;
    }
    $t0 = hrtime(true);
    shell_exec('open -a ' . escapeshellarg($info['app']) . ' ' . escapeshellarg($url) . ' 2>/dev/null');
    $launchSec = 0.0;
    for ($i = 0; $i < 100; ++$i) {
        usleep(50_000);
        if (sampleProcessTree($info['proc'])['procs'] > 0) {
            $launchSec = (hrtime(true) - $t0) / 1e9;
            break;
        }
    }
    sleep(3); // settle initial page load
    $rssSum = 0.0; $cpuSum = 0.0; $maxProcs = 0;
    for ($s = 0; $s < $samples; ++$s) {
        $snap = sampleProcessTree($info['proc']);
        $rssSum += $snap['rss_mb'];
        $cpuSum += $snap['cpu'];
        $maxProcs = max($maxProcs, $snap['procs']);
        sleep(1);
    }
    printf("%-16s | %7.1f MB | %7.2f s  | %-8d | %7.1f MB | %6.2f%%\n",
        $name, $mb, $launchSec, $maxProcs, $rssSum / $samples, $cpuSum / $samples);
    shell_exec('osascript -e ' . escapeshellarg('tell application "' . $name . '" to quit') . ' 2>/dev/null');
    sleep(2);
}
