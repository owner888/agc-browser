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
    $s->deleteHistoryEntry($first);
    same([], $history->search(null, 'latest'), 'remove by identity');
    $s->clearCurrentProfileHistory();
    same([], $history->search(null), 'empty after clear');
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
