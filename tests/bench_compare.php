<?php

declare(strict_types=1);

// Cross-browser macOS benchmark (M3.12): each running browser's processes, memory and idle CPU, side by side on one Mac.
//
//   php tests/bench_compare.php                 installed bundle sizes, and which browsers are running
//   php tests/bench_compare.php --run           measures the running browsers over 60 seconds
//   php tests/bench_compare.php --run --seconds=120 --detail
//
// Protocol: in each browser to compare, open the same tabs (the same pages, signed in alike) and let them load. A page
// that shows draws, and one hidden or covered does not (Chromium and WebKit both stop drawing it), so what a run measures
// depends on which windows show: the idle cost is measured with every browser's window minimized; a page's cost one
// browser at a time, its window in front showing that page and every other minimized. Leave them untouched, then run
// --run. All the running browsers are measured over the same window, so that they share the machine's conditions. A browser's processes are all those macOS accounts to it (its responsible pid, as Activity
// Monitor groups them) or that descend from it: a WebKit browser's web content processes are no children of it, and a
// Chromium one's helpers are not named after it. Memory is the physical footprint (Activity Monitor's Memory), not
// the RSS; idle CPU is the CPU time all of them used over the window, as a share of one core.

$doRun = in_array('--run', $argv, true);
$detail = in_array('--detail', $argv, true);
$seconds = 60;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--seconds=')) {
        $seconds = max(10, min(600, (int) substr($arg, 10)));
    }
}

$targets = [ // shown name => the .app the process runs from
    'AGC Browser' => 'AGC Browser.app',
    'Nook' => 'Nook.app',
    'Google Chrome' => 'Google Chrome.app',
    'Safari' => 'Safari.app',
    'Arc' => 'Arc.app',
];
$installed = [
    'AGC Browser' => realpath(__DIR__ . '/../dist/darwin-arm64/AGC Browser.app') ?: '',
    'Nook' => '/Applications/Nook.app',
    'Google Chrome' => '/Applications/Google Chrome.app',
    'Safari' => '/Applications/Safari.app',
    'Arc' => '/Applications/Arc.app',
];

function appSizeMb(string $path): ?float
{
    if ($path === '' || !is_dir($path)) {
        return null;
    }
    $out = trim((string) shell_exec('du -sk ' . escapeshellarg($path) . ' 2>/dev/null'));
    if ($out === '' || !preg_match('/^(\d+)/', $out, $m)) {
        return null;
    }
    return (int) $m[1] / 1024.0;
}

/** bench_procstat.c, built once into the temporary folder (again when the source is newer). */
function procstat(): string
{
    $src = __DIR__ . '/bench_procstat.c';
    $bin = sys_get_temp_dir() . '/agc-bench-procstat';
    if (!is_file($bin) || filemtime($bin) < filemtime($src)) {
        exec('xcrun clang -O2 -o ' . escapeshellarg($bin) . ' ' . escapeshellarg($src) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("building bench_procstat.c failed:\n" . implode("\n", $out));
        }
    }
    return $bin;
}

/** Every process: pid => [parent, responsible, footprint bytes, cpu ns, path]. @return array<int, array{0:int,1:int,2:int,3:int,4:string}> */
function snapshot(string $bin): array
{
    exec(escapeshellarg($bin), $lines, $code);
    if ($code !== 0) {
        throw new RuntimeException('bench_procstat failed');
    }
    $rows = [];
    foreach ($lines as $line) {
        $f = explode("\t", $line, 6);
        if (count($f) === 6) {
            $rows[(int) $f[0]] = [(int) $f[1], (int) $f[2], (int) $f[3], (int) $f[4], $f[5]];
        }
    }
    return $rows;
}

/** The bundle the browser whose app is $app runs from, from its main process (Safari's /Applications/Safari.app is a stub of the system volume's). */
function runningBundle(array $rows, string $app): ?string
{
    foreach ($rows as $pid => $r) {
        if ($r[1] === $pid && ($at = strpos($r[4], '/' . $app . '/Contents/MacOS/')) !== false) {
            return substr($r[4], 0, $at + 1 + strlen($app));
        }
    }
    return null;
}

/** A process that shows web pages: a Chromium renderer, a WebKit web content process. */
function isPageProcess(string $path): bool
{
    return str_contains($path, 'Renderer') || str_contains($path, 'com.apple.WebKit.WebContent');
}

/** The pids of the browser whose app is $app: its own processes, those accounted to them, and their descendants. @return list<int> */
function browserPids(array $rows, string $app): array
{
    $needle = '/' . $app . '/Contents/MacOS/';
    $roots = [];
    foreach ($rows as $pid => $r) {
        if ($r[1] === $pid && str_contains($r[4], $needle)) {
            $roots[$pid] = true;
        }
    }
    if ($roots === []) {
        return [];
    }
    $out = [];
    foreach ($rows as $pid => $r) {
        $in = isset($roots[$r[1]]);
        for ($p = $pid, $hops = 0; !$in && $p > 1 && $hops < 64; $p = $rows[$p][0] ?? 0, $hops++) {
            $in = isset($roots[$p]);
        }
        if ($in) {
            $out[] = $pid;
        }
    }
    return $out;
}

echo "=== Cross-Browser macOS Benchmark ===\n";
if (!$doRun) {
    $rows = snapshot(procstat());
    printf("%-16s | %-12s | %-8s | %s\n", 'Browser', 'Installed MB', 'Running', 'Path');
    echo str_repeat('-', 90) . "\n";
    foreach ($installed as $name => $path) {
        $mb = appSizeMb($path);
        printf(
            "%-16s | %-12s | %-8s | %s\n",
            $name,
            $mb !== null ? sprintf('%8.1f MB', $mb) : 'not found',
            browserPids($rows, $targets[$name]) !== [] ? 'yes' : 'no',
            $mb !== null ? $path : '-',
        );
    }
    echo "\nOpen the same tabs in the browsers to compare, then run with --run.\n";
    exit(0);
}

$bin = procstat();
$before = snapshot($bin);
$t0 = hrtime(true);
$running = array_filter(array_map(fn(string $app) => browserPids($before, $app), $targets), fn(array $p) => $p !== []);
if ($running === []) {
    fwrite(STDERR, "No browser to compare is running.\n");
    exit(1);
}
printf("Measuring %s over %d s; leave the windows untouched...\n", implode(', ', array_keys($running)), $seconds);
sleep($seconds);
$after = snapshot($bin);
$wallNs = hrtime(true) - $t0;

printf(
    "\n%-16s | %-6s | %-6s | %-12s | %-10s | %-12s\n",
    'Browser',
    'Procs',
    'Pages',
    'Memory',
    'Idle CPU',
    'Installed',
);
echo str_repeat('-', 77) . "\n";
$pageCounts = [];
foreach ($targets as $name => $app) {
    $pids = browserPids($after, $app);
    if ($pids === []) {
        continue;
    }
    $mem = 0;
    $cpuNs = 0;
    $lines = [];
    $pages = 0;
    foreach ($pids as $pid) {
        $r = $after[$pid];
        $mem += $r[2];
        if (isPageProcess($r[4])) {
            ++$pages;
        }
        $used = $r[3] - (isset($before[$pid]) ? $before[$pid][3] : 0); // a process started during the window: all of its time
        $cpuNs += max(0, $used);
        $lines[] = sprintf(
            '    %6d %8.1f MB %6.2f%%  %s',
            $pid,
            $r[2] / 1048576,
            (100 * max(0, $used)) / $wallNs,
            $r[4],
        );
    }
    $mb = appSizeMb(runningBundle($after, $app) ?? $installed[$name]);
    $pageCounts[$name] = $pages;
    printf(
        "%-16s | %6d | %6d | %9.1f MB | %8.2f%% | %s\n",
        $name,
        count($pids),
        $pages,
        $mem / 1048576,
        (100 * $cpuNs) / $wallNs,
        $mb !== null ? sprintf('%8.1f MB', $mb) : '-',
    );
    if ($detail) {
        echo implode("\n", $lines), "\n";
    }
}
echo
    "\nPages are the processes showing web pages (Chromium renderers, also for extensions; WebKit web content). Idle CPU is a share of one core\n"
        . "over the window. Memory is the physical footprint (Activity Monitor's Memory). A page that shows draws and one hidden or covered does not:\n"
        . "compare idle CPU with every window minimized, or one browser at a time with the others minimized.\n";
if (count(array_unique($pageCounts)) > 1) { // a fair comparison has the same pages loaded everywhere
    echo
        "\nThe browsers show different numbers of pages ("
            . implode(', ', array_map(fn($n, $c) => "$n $c", array_keys($pageCounts), $pageCounts))
            . "): open only the same tabs in each, and select each tab once so that it loads, before comparing.\n";
}
