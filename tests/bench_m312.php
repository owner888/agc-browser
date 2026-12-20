<?php

declare(strict_types=1);

// M3.12 reproducible benchmark: 1/10/50/100 tab UI/state latency, PHP memory,
// and real macOS arm64 bundle size (installed + compressed ZIP).
// Usage: php tests/bench_m312.php [../myphp]

$myphp = realpath($argv[1] ?? __DIR__ . '/../../myphp');
if ($myphp === false || !is_file("$myphp/tests/Headless.php")) {
    fwrite(STDERR, "Usage: php tests/bench_m312.php <myphp-checkout>\n");
    exit(2);
}

putenv("MYPHP_HOME=$myphp");
$_ENV['MYPHP_HOME'] = $_SERVER['MYPHP_HOME'] = $myphp;
require __DIR__ . '/../boot.php';
require "$myphp/tests/Headless.php";
require __DIR__ . '/../src/bootstrap.php';

use AgcBrowser\BrowserProfiles;
use AgcBrowser\BrowserState;
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

function percentile(array $samples, float $p): float
{
    sort($samples);
    if ($samples === []) {
        return 0.0;
    }
    $idx = min(count($samples) - 1, max(0, (int) floor((count($samples) - 1) * $p)));
    return $samples[$idx];
}

echo "=== M3.12 UI & State Scaling Benchmark (1 / 10 / 50 / 100 tabs) ===\n";
printf(
    "%-6s | %-10s | %-10s | %-10s | %-10s | %-10s | %-10s\n",
    'Tabs',
    'Seed ms',
    'Frame p50',
    'Frame p95',
    'Switch p50',
    'Search ms',
    'PHP Mem MB',
);
echo str_repeat('-', 84) . "\n";

$results = [];
foreach ([1, 10, 50, 100] as $count) {
    gc_collect_cycles();
    $memBefore = memory_get_usage(true);
    $t0 = hrtime(true);
    $profiles = BrowserProfiles::memory();
    $state = new BrowserState($profiles);
    $sp1 = $state->spaces->selection;
    $sp2 = $state->spaces->create('Work', null);
    $tabIds = [];
    for ($i = 1; $i <= $count; ++$i) {
        $sp = ($i % 5) === 0 ? $sp2 : $sp1;
        $id = $state->tabs->add(
            "https://site{$i}.example/article/{$i}",
            $i === 1,
            null,
            $sp,
            null,
            null,
            $i > 1,
            "Article {$i} — Engineering Notes",
        );
        $tabIds[] = $id;
        if ($i <= 50) {
            $state->history->recordVisit(null, "https://hist{$i}.example/doc/{$i}", "History Doc {$i}");
        }
    }
    $state->selectionChanged();
    $seedMs = (hrtime(true) - $t0) / 1e6;

    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1200, 760);
    $ui->frame(3); // warm up

    // Measure 25 full layout+paint UI frames.
    $frameSamples = [];
    for ($f = 0; $f < 25; ++$f) {
        $ft0 = hrtime(true);
        $ui->frame(1);
        $frameSamples[] = (hrtime(true) - $ft0) / 1e6;
    }

    // Measure tab switching latency across tabs + 1 UI frame each.
    $switchSamples = [];
    $steps = min(20, max(1, count($tabIds)));
    for ($s = 0; $s < $steps; ++$s) {
        $target = $tabIds[($s * 7) % count($tabIds)];
        $st0 = hrtime(true);
        $sp = $state->tabs->items[$target]['spaceId'];
        if ($sp !== null && $sp !== $state->spaces->selection) {
            $state->switchSpace($sp);
        }
        $state->tabs->selection = $target;
        $state->selectionChanged();
        $ui->frame(1);
        $switchSamples[] = (hrtime(true) - $st0) / 1e6;
    }

    // Measure Command Palette local tab + history suggestion latency.
    $state->openCommandBar();
    $state->address = 'Article';
    $qt0 = hrtime(true);
    for ($q = 0; $q < 20; ++$q) {
        $state->addressSuggestions();
    }
    $searchMs = ((hrtime(true) - $qt0) / 1e6) / 20.0;
    $state->dismissAddress();

    $memMb = max(0.0, (memory_get_usage(true) - $memBefore) / (1024 * 1024));
    $p50 = percentile($frameSamples, 0.50);
    $p95 = percentile($frameSamples, 0.95);
    $sw50 = percentile($switchSamples, 0.50);
    $results[$count] = [
        'seed' => $seedMs,
        'p50' => $p50,
        'p95' => $p95,
        'switch' => $sw50,
        'search' => $searchMs,
        'mem' => $memMb,
    ];
    printf(
        "%-6d | %7.2f ms | %7.2f ms | %7.2f ms | %7.2f ms | %7.3f ms | %7.2f MB\n",
        $count,
        $seedMs,
        $p50,
        $p95,
        $sw50,
        $searchMs,
        $memMb,
    );
    unset($ui, $state, $profiles);
}
echo "\n";
