<?php

declare(strict_types=1);

// Local-only feasibility test. Seed disposable stores, never open a user catalog.
require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';

use AgcBrowser\{BrowserProfiles, BrowserSavedItems};

use function MyPHP\Tests\{check, same};

$root = sys_get_temp_dir() . '/agc-offline-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir("$root/a", 0700);
mkdir("$root/b", 0700);
try {
    $a = BrowserProfiles::iPad("$root/a");
    $space = $a->spaces()->selection;
    $url = 'https://example.invalid/guide';
    $key = $a->savedItems()->create($space, BrowserSavedItems::FAVORITE, $url, 'Guide');
    $a->savedItems()->setHistory($key, 'synthetic-local-back-list');
    $a->changeWebsiteStorage(true);
    unset($a);
    gc_collect_cycles();
    // A closed, checkpointed synthetic seed represents two replicas of the same revision.
    $file = "$root/a/ipad-workspace.store";
    if (is_file("$file-wal") && filesize("$file-wal") > 0) {
        throw new RuntimeException('Seed did not close');
    }
    check(copy($file, "$root/b/ipad-workspace.store"), 'create isolated test replica');
    $a = BrowserProfiles::iPad("$root/a");
    $b = BrowserProfiles::iPad("$root/b");
    same($space, $b->spaces()->selection, 'space identity survives a snapshot');
    same($url, $b->savedItems()->items[$key]->url, 'item identity survives a snapshot');
    same('synthetic-local-back-list', $b->savedItems()->items[$key]->history, 'raw copy leaks local history');
    check($b->websiteStorage() !== null, 'raw copy incorrectly transports local website-data consent');
    $a->savedItems()->rename($key, 'Edited offline');
    $b->savedItems()->remove($key);
    unset($a, $b);
    $a = BrowserProfiles::iPad("$root/a");
    $b = BrowserProfiles::iPad("$root/b");
    same('Edited offline', $a->savedItems()->items[$key]->title, 'local edit survives');
    check(!isset($b->savedItems()->items[$key]), 'blind union would resurrect the deleted favorite');
    $replacement = $b->savedItems()->create($space, BrowserSavedItems::FAVORITE, $url, 'Guide');
    check($replacement !== $key, 're-created URL is not the deleted identity');
    $first = $a->spaces()->create('Trips', null);
    $second = $b->spaces()->create('Trips', null);
    check($first !== $second, 'same name is not a merge key');
    check(BrowserProfiles::memory()->savedItems()->items === [], 'private store never joins the replicas');
} finally {
    unset($a, $b);
    foreach (["$root/a", "$root/b"] as $dir) {
        foreach (glob("$dir/*") as $path)
            unlink($path);
        rmdir($dir);
    }
    rmdir($root);
}
