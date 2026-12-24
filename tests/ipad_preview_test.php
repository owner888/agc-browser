<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/BrowserTabs.php';
require __DIR__ . '/../ipad/PreviewState.php';

use AgcBrowser\IPad\PreviewState;
use MyPHP\{App, Device, DeviceType};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

Device::setType(DeviceType::Pad);
$preview = new PreviewState();
$preview->openTab();
$tabs = $preview->tabs;
$view = Content::file(__DIR__ . '/../view.php', $preview)->view;
$ui = new Headless($view, 1032, 1376);
$ui->rt->touch = true;
$now = 1_000_000_000;
$ui->rt->clock = static function () use (&$now): int {
    return $now;
};
$settle = static function () use ($ui, &$now): void {
    $ui->frame(2);
    $now += 300_000_000;
    $ui->frame(2);
};
$tap = static function (string $label) use ($ui, $settle): void {
    $ui->clickLabel($label);
    App::dispatch();
    $settle();
};
$settle();
same('tab-1', $tabs->selection, 'first preview tab selected');
check($ui->byLabel('Hide Sidebar') !== null, 'regular portrait is a split');
$tap('New Tab');
same(['tab-1', 'tab-2'], array_keys($tabs->items), 'toolbar adds a tab in the shared browser model');
same('tab-2', $tabs->selection, 'new tab selected');
[$ui->w, $ui->h] = [1376, 1032];
$settle();
check($ui->byLabel('Hide Sidebar') !== null, 'regular landscape stays a split');
same('tab-2', $tabs->selection, 'rotation preserves selection');
$tap('Hide Sidebar');
[$ui->w, $ui->h] = [1032, 1376];
$settle();
check($ui->byLabel('Show Sidebar') !== null, 'rotation preserves sidebar preference');
$tap('Show Sidebar');
check($ui->byLabel('Hide Sidebar') !== null, 'built-in toggle reopens sidebar');
$tap('Preview 1');
same('tab-1', $tabs->selection, 'sidebar selects an existing tab');
[$ui->w, $ui->h] = [480, 800];
$settle();
check($ui->byLabel('Back') !== null && $ui->byLabel('Hide Sidebar') === null, 'compact resize pushes detail');
$tap('Back');
same('', $tabs->selection, 'compact Back clears selection without passing null into BrowserTabs');
same(2, count($tabs->items), 'Back does not close tabs');
$tap('Preview 1');
$tap('Close Tab');
same(['tab-2'], array_keys($tabs->items), 'close only the selected tab');
same('tab-2', $tabs->selection, 'closing selects adjacent tab');
$tap('Close Tab');
same([], $tabs->items, 'compact detail closes last tab');
check($ui->byLabel('New Tab') !== null, 'empty compact list still offers New Tab');
[$ui->w, $ui->h] = [820, 420];
$settle();
check($ui->byLabel('Hide Sidebar') === null && $ui->byLabel('New Tab') !== null, 'short touch window stays compact');
$tap('New Tab');
same('tab-3', $tabs->selection, 'new tabs do not recycle IDs');
[$ui->w, $ui->h] = [1032, 1376];
$settle();
same('tab-3', $tabs->selection, 'widening shows the active tab');
$tap('Close Tab');
same(null, $tabs->active(), 'empty regular split has no active document');
$tap('New Tab');
for ($i = 0; $i < PreviewState::TAB_LIMIT; ++$i) {
    $preview->openTab();
}
same(PreviewState::TAB_LIMIT, count($tabs->items), 'fixture limit applies to direct opens');
$preview->closeTab($tabs->selection);
same(PreviewState::TAB_LIMIT - 1, count($tabs->items), 'closing last row removes only that tab');
same(array_key_last($tabs->items), $tabs->selection, 'closing last row selects previous tab');
check(!class_exists(MyPHP\Plugins\Chromium\Profile::class, false), 'WebKit session never loads Chromium profiles');
Device::setType(DeviceType::Desktop);
$desktop = new Headless($view, 1100, 760);
$desktop->frame(2);
check($desktop->byLabel('Hide Sidebar') !== null && $desktop->byLabel('New Tab') !== null, 'same shell on desktop');
Device::setType(null);
