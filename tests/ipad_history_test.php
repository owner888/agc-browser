<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../ipad/WebKitPreview.php';

use AgcBrowser\{BrowserProfiles, BrowserSidebarMenuHistoryTab, BrowserState, IPad\WebKitPreview};
use MyPHP\{Device, DeviceType};
use MyPHP\Tests\Headless;

use function MyPHP\Tests\{check, same};

Device::setType(DeviceType::Pad);
$dir = sys_get_temp_dir() . '/agc-visits-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    $s = new BrowserState(BrowserProfiles::iPad($dir), preview: new WebKitPreview());
    $history = $s->history;
    foreach (['one', 'two', 'bad#access_token=test', 'pending', 'error'] as $path) {
        $s->openTab();
        $id = $s->tabs->selection;
        $s->tabs->commit($id, 'https://example.com/' . $path);
        $s->tabs->update($id, ['loadCommitted' => true, 'loading' => false]);
        if ($path === 'pending') {
            $s->tabs->beginNavigation($id, 'https://example.com/other');
        }
        if ($path === 'error') {
            $s->tabs->update($id, ['blockedUrl' => 'https://example.com/blocked']);
        }
        $s->closeTab($id);
    }
    same(
        ['https://example.com/two', 'https://example.com/one'],
        array_column($s->recentWebKitTabs(), 'url'),
        'only finished non-callback pages, newest first',
    );
    check(BrowserSidebarMenuHistoryTab::body($s) instanceof MyPHP\UI\Declarative\View, 'closed pages build as a menu');
    $s->reopenClosedTab();
    same(2, count($s->recentWebKitTabs()), 'offline refusal retains entries');
    $s->clearCurrentProfileHistory();
    same([], $s->recentWebKitTabs(), 'clear also forgets closed pages');
    $now = (int) (microtime(true) * 1000);
    for ($i = 1; $i <= 201; ++$i) {
        $history->recordVisit(null, "https://site$i.example/", "Title $i", $now + $i);
    }
    $first = $history->recordVisit(null, 'https://site2.example/', 'Latest', $now + 202);
    $again = $history->recordVisit(null, 'https://site2.example/', 'Latest', $now + 203);
    same($first, $again, 'revisit preserves identity');
    same(3, $history->items[$again]->visitCount, 'revisit counts');
    $s->libraryQuery = 'latest';
    same([$first], array_column(BrowserSidebarMenuHistoryTab::entries($s)[0], 'id'), 'search title');
    $s->libraryQuery = '';
    $ui = new Headless(
        static fn(MyPHP\UI\Context $c) => MyPHP\UI\Content::render(
            fn() => BrowserSidebarMenuHistoryTab::body($s),
            $c,
        ),
        320,
        800,
    );
    $ui->rt->touch = true;
    $ui->theme = MyPHP\UI\Theme::phone(false);
    $ui->frame(4);
    $t = hrtime(true);
    $ui->frame(60);
    printf("iPad visits: %.2f ms/frame\n", (hrtime(true) - $t) / 60e6);
    same(0, count(BrowserProfiles::iPad($dir)->history()->items), 'no disk history');
    same(200, count($history->items), 'bounded regular visit list');
    same([], $history->search(null, 'site1.example'), 'prune oldest');
    $s->addressFocused = true;
    $s->address = 'site2';
    $matches = $s->addressSuggestions();
    same('typed', $matches[0]['id'], 'typing still leads');
    same('host:' . $first, $matches[1]['id'], 'frequent host prefix');
    same('site2.example', $matches[1]['title'], 'complete hostname without path');
    $bookmark = $s->saved->create($s->spaces->selection, 'pinned', 'https://site2.example/', 'Reference');
    same('saved:' . $bookmark, $s->addressSuggestions()[1]['id'], 'saved wins against identical visit');
    $s->saved->rename($bookmark, 'New Name');
    same('New Name', $s->addressSuggestions()[1]['title'], 'rename invalidates matches');
    $s->address = 'site';
    $s->chooseAddressSuggestion('host:' . $first);
    same('site', $s->address, 'stale completion ignored');
    $s->address = 'Latest';
    $s->deleteHistoryEntry($first);
    same(['typed'], array_column($s->addressSuggestions(), 'id'), 'deletion invalidates query');
    same([], $history->search(null, 'latest'), 'remove by identity');
    $s->clearCurrentProfileHistory();
    same([], $history->search(null), 'empty after clear');
    $history->recordVisit(null, 'https://temporary.example/');
    $disk = $s->profiles->changeVisitStorage(true);
    same([], $disk->items, 'no retrospective recording');
    $disk->recordVisit(null, 'https://regular.example/');
    $other = AgcBrowser\BrowserId::make();
    $disk->recordVisit($other, 'https://work.example/');
    $next = BrowserProfiles::iPad($dir);
    $saved = $next->history();
    check($next->savesVisits(), 'consent survives restart');
    same(['https://regular.example/'], array_column($saved->search(null), 'url'), 'regular only after restart');
    $saved->clearProfile(null);
    same(1, count($saved->search($other)), 'profile clear preserves work');
    $next->changeVisitStorage(false)->recordVisit(null, 'https://temporary.example/');
    $last = BrowserProfiles::iPad($dir);
    same([], $last->history()->items, 'off after restart');
    check(!$last->savesVisits(), 'choice revoked');
    same([], $last->changeVisitStorage(true)->items, 'other profiles removed and no memory backfill');
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
