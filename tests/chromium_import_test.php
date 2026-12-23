<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';

use AgcBrowser\{BrowserExtensions, BrowserImporter, BrowserProfiles, BrowserState};
use MyPHP\App;
use MyPHP\Plugins\Sqlite\Sqlite;
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

App::setLocale('en');
$dir = sys_get_temp_dir() . '/agc-chromium-import-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$source = $dir . '/source';
mkdir($source, 0700);
try {
    $bookmarks = [
        'roots' => [
            'bookmark_bar' => [
                'type' => 'folder',
                'name' => 'Imported Toolbar',
                'children' => [
                    ['type' => 'url', 'name' => 'Manual', 'url' => 'https://docs.example/manual'],
                    ['type' => 'url', 'name' => 'Unsafe', 'url' => 'javascript:alert(1)'],
                    [
                        'type' => 'folder',
                        'name' => 'Notes',
                        'children' => [
                            ['type' => 'url', 'name' => 'Local file', 'url' => 'file:///fixture'],
                            ['type' => 'url', 'name' => 'News', 'url' => 'https://news.example/'],
                        ],
                    ],
                ],
            ],
        ],
    ];
    file_put_contents($source . '/Bookmarks', json_encode($bookmarks, JSON_THROW_ON_ERROR));
    // Decoys: must not be read or copied. All paths and values are synthetic.
    file_put_contents($source . '/Login Data', 'not a database');
    file_put_contents($source . '/Preferences', '{invalid');
    mkdir($source . '/Extensions', 0700);
    file_put_contents($source . '/Extensions/not-an-extension', 'fixture');
    $itemId = str_repeat('a', 32);
    $listing = $source . '/Extensions/' . $itemId . '/1.2_0';
    mkdir($listing, 0700, true);
    $manifest = [
        'manifest_version' => 3,
        'name' => 'Example',
        'update_url' => 'https://clients2.google.com/service/update2/crx',
    ];
    file_put_contents($listing . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents($listing . '/background.js', 'must not be copied');
    symlink(dirname($listing), $source . '/Extensions/' . str_repeat('b', 32));
    $other = $source . '/Extensions/' . str_repeat('c', 32) . '/1_0';
    mkdir($other, 0700, true);
    file_put_contents($other . '/manifest.json', json_encode(['update_url' => 'https://other.invalid/'] + $manifest));
    same(
        [['id' => $itemId, 'name' => 'Example']],
        BrowserImporter::chromiumStoreListings($source),
        'only direct Store listings survive migration',
    );
    $db = Sqlite::open($source . '/History');
    $db->execute(
        'CREATE TABLE urls (id INTEGER PRIMARY KEY, url TEXT, title TEXT, visit_count INTEGER, last_visit_time INTEGER, hidden INTEGER)',
    );
    $epoch = 11_644_473_600_000_000;
    $originalMs = 1_700_000_000_001;
    foreach ([
        ['https://docs.example/manual', 'Older title', 2, $originalMs, 0],
        ['https://docs.example/manual', 'Imported title', 7, $originalMs + 100, 0],
        ['https://news.example/', 'Older local entry', 4, $originalMs + 50, 0],
        ['https://hidden.example/', 'Hidden', 1, $originalMs, 1],
        ['https://user:secret@unsafe.example/', 'Embedded credentials', 1, $originalMs, 0],
        ['chrome://settings', 'Chrome settings', 1, $originalMs, 0],
    ] as [$url, $title, $visits, $when, $hidden]) {
        $db->execute(
            'INSERT INTO urls (url, title, visit_count, last_visit_time, hidden) VALUES (?, ?, ?, ?, ?)',
            $url,
            $title,
            $visits,
            $epoch + ($when * 1000),
            $hidden,
        );
    }
    $db->close();
    $original = file_get_contents($source . '/History');

    $parsed = BrowserImporter::parseChromiumDirectory($source);
    same(
        ['Manual', 'Notes'],
        array_column($parsed['bookmarks'][0]['children'], 'title'),
        'retains nested folders and rejects non-Web bookmarks',
    );
    same(
        [
            'url' => 'https://docs.example/manual',
            'title' => 'Imported title',
            'visits' => 7,
            'visitedAt' => $originalMs + 100,
        ],
        $parsed['history'][0],
        'maps latest Chromium visit time and count without importing duplicates',
    );
    same(
        ['https://docs.example/manual', 'https://news.example/'],
        array_column($parsed['history'], 'url'),
        'never imports hidden or unsafe history URLs',
    );
    same($original, file_get_contents($source . '/History'), 'source database bytes are untouched');

    $profiles = BrowserProfiles::open($dir . '/destination.store');
    $work = $profiles->create('Work');
    $state = new BrowserState($profiles);
    $state->switchProfile($work);
    $state->history->recordVisit($work, 'https://news.example/', 'Keep newer local title', $originalMs + 700);
    $counts = $state->importFromChromium($source);
    same(
        [['id' => $itemId, 'name' => 'Example']],
        $state->webStoreRows(),
        'destination profile gets a review list, not an install',
    );
    same([], $profiles->extensions(), 'no local code was installed');
    $state->storeInventory[$work] = [[
        'id' => $itemId,
        'name' => 'Verified',
        'version' => '2.0',
        'manifestVersion' => 3,
        'enabled' => true,
    ]];
    same(
        ['Verified'],
        array_column($state->webStoreRows(), 'name'),
        'verified metadata supersedes the untrusted label',
    );
    $state->storeInventory = [];
    $state->switchProfile(null);
    same([], $state->webStoreRows(), 'suggested store listings do not bleed across profiles');
    $state->switchProfile($work);
    same(
        [2, 2, 1],
        [$counts['folders'], $counts['pinned'], $counts['history']],
        'imports only new or newer summaries and saved bookmarks into the selected Space',
    );
    same([], $state->history->search(null), 'history is not added to the Default profile');
    $rows = $state->history->search($work);
    same(
        ['Keep newer local title', 'Imported title'],
        array_column($rows, 'title'),
        'newer local visit is not overwritten',
    );
    same([1, 7], array_column($rows, 'visitCount'), 'does not count importing as a visit');
    same(
        0,
        $state->history->importSummaries($work, $parsed['history']),
        'reimporting the same history summaries is idempotent',
    );
    $state->openOnboarding(1);
    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1120, 760);
    $ui->frame(3);
    check($ui->byText('Chrome') !== null, 'import onboarding offers Chrome alongside the existing browsers');
    $ui->clickText('Chrome');
    $ui->frame(2);
    same('chrome', $state->importSource, 'Chrome tile selects the Chromium import route');
    unset($ui, $state, $profiles);
    $reopened = BrowserProfiles::open($dir . '/destination.store');
    same(
        [$originalMs + 700, $originalMs + 100],
        array_column($reopened->history()->search($work), 'lastVisited'),
        'imported source time persists in the destination profile',
    );

    rename($source . '/History', $dir . '/outside');
    symlink($dir . '/outside', $source . '/History');
    same(
        [],
        BrowserImporter::parseChromiumDirectory($source)['history'],
        'does not follow a history symlink outside the selected folder',
    );
} finally {
    BrowserExtensions::removeDirectory($dir);
}
