<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../ipad/WebKitPreview.php';

use AgcBrowser\{BrowserProfiles, BrowserSidebarMenuDownloadsTab, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, Device, DeviceType};
use MyPHP\Tests\Headless;

use function MyPHP\Tests\{check, same};

Device::setType(DeviceType::Pad);
$dir = sys_get_temp_dir() . '/agc-receipts-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    $open = static fn() => new BrowserState(BrowserProfiles::iPad($dir), preview: new WebKitPreview());
    $s = $open();
    $seed = static fn(BrowserState $s, int $i) => $s->profiles->downloadHistory()->record(
        'Download.pdf',
        '',
        $i,
        'completed',
        false,
        'https://source' . $i . '.example',
        (int) (microtime(true) * 1000),
        'default',
    );
    $first = $seed($s, 1);
    $second = $seed($s, 268435456);
    $s = $open();
    check($s->downloadDragData($second) === null, 'no drag or file handle for Files exports');
    $s->openTab();
    $shell = new Headless(MyPHP\UI\Content::file(__DIR__ . '/../view.php', $s)->view, 1032, 1376);
    $shell->rt->touch = true;
    $shell->theme = MyPHP\UI\Theme::phone(false);
    $now = 1_000_000_000;
    $shell->rt->clock = static function () use (&$now): int {
        return $now;
    };
    $shell->frame(3);
    $tab = $s->tabs->selection;
    $s->webKitTransfers[$tab] = new MyPHP\DownloadProgress(13, MyPHP\DownloadStatus::Downloading, '');
    $shell->frame(3);
    check($shell->byText('Downloading') !== null && $shell->byLabel('Cancel') !== null, 'unknown size and cancel');
    $s->webKitTransfers[$tab] = new MyPHP\DownloadProgress(
        13,
        MyPHP\DownloadStatus::Downloading,
        '',
        received: 128,
        total: 512,
    );
    $shell->frame(3);
    check($shell->byText('128 B / 512 B') !== null, 'current tab shows partial progress');
    check(!$s->controlWebKitDownload($tab, 12, 'cancel'), 'stale control cannot cancel a newer export');
    check($shell->byLabel('Pause') === null, 'no pause for non-range response');
    $s->webKitTransfers[$tab] = new MyPHP\DownloadProgress(
        14,
        MyPHP\DownloadStatus::Downloading,
        '',
        received: 134217728,
        total: 268435456,
        canPause: true,
    );
    $shell->frame(3);
    check($shell->byText('128.0 MiB / 256.0 MiB') !== null, 'large transfer uses MiB with no integer truncation');
    $shell->clickLabel('Pause');
    App::dispatch();
    $shell->frame(2);
    check($shell->byText('Paused') === null, 'wait for native checkpoint');
    $s->webKitTransfers[$tab] = new MyPHP\DownloadProgress(
        14,
        MyPHP\DownloadStatus::Paused,
        '',
        received: 134217728,
        total: 268435456,
    );
    $shell->frame(3);
    check($shell->byText('Paused') !== null && $shell->byLabel('Pause') === null, 'paused UI');
    check($shell->byLabel('Resume later') === null, 'no persistent checkpoint button in an ephemeral profile');
    $shell->clickLabel('Resume');
    App::dispatch();
    $shell->frame(2);
    check(
        $shell->byText('Paused') !== null && !$s->controlWebKitDownload($tab, 12, 'resume'),
        'resume requires live token',
    );
    $shell->clickLabel('Cancel');
    App::dispatch();
    $shell->frame(2);
    check(isset($s->webKitTransfers[$tab]), 'a missing host cannot pretend a cancellation completed');
    $s->webKitTransfers[$tab] = new MyPHP\DownloadProgress(
        14,
        MyPHP\DownloadStatus::Downloading,
        '',
        received: 268435456,
        total: 268435456,
    );
    $shell->frame(3);
    check($shell->byText('Choose destination') !== null, 'download alone is not a completed export');
    $s->closeTab($tab);
    $s->openTab();
    $shell->frame(3);
    check($s->webKitTransfers === [] && $shell->byText('Choose destination') === null, 'closing retires progress');
    foreach (['Library', 'Downloads'] as $label) {
        $shell->clickLabel($label);
        App::dispatch();
        $shell->frame(2);
        $now += 300_000_000;
        $shell->frame(2);
    }
    check(
        $s->libraryTab === 'downloads' && $shell->byText('Download.pdf') !== null,
        'shared library shows saved receipts',
    );
    $s->libraryQuery = 'source268435456';
    same(268435456, $s->profiles->downloadHistory()->items[$second]->size, '256 MiB receipt survives restart');
    same([$second], array_column(BrowserSidebarMenuDownloadsTab::downloads($s), 'id'), 'search by source on restart');
    $ui = new Headless(fn() => BrowserSidebarMenuDownloadsTab::body($s), 460, 660);
    $ui->rt->touch = true;
    $ui->theme = MyPHP\UI\Theme::phone(false);
    $ui->frame(3);
    check($ui->byText('Download.pdf') !== null && $ui->byLabel('Show in Finder') === null, 'file receipt only');
    $ui->clickLabel('Remove from History');
    App::dispatch();
    $ui->frame(3);
    same([$first], array_keys($open()->profiles->downloadHistory()->items), 'remove a receipt only');
    $s->libraryQuery = '';
    $ui->frame(2);
    $ui->clickLabel('Clear Download History');
    App::dispatch();
    $ui->frame(3);
    same([], $open()->pastDownloads(), 'clear persists');
    for ($i = 1; $i <= 201; ++$i) {
        $seed($s, $i);
    }
    $s = $open();
    same(200, count($s->pastDownloads()), 'bounded download history on restart');
    $ui = new Headless(fn() => BrowserSidebarMenuDownloadsTab::body($s), 460, 660);
    $ui->rt->touch = true;
    $ui->theme = MyPHP\UI\Theme::phone(false);
    $ui->frame(3);
    $t = hrtime(true);
    $ui->frame(60);
    printf("iPad receipts: 200 rows, %.2f ms/frame\n", (hrtime(true) - $t) / 60e6);
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
