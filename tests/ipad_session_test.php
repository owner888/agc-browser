<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../ipad/WebKitPreview.php';

use AgcBrowser\{BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, Device, DeviceType};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

Device::setType(DeviceType::Pad);
$dir = sys_get_temp_dir() . '/agc-session-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$open = static function () use ($dir): BrowserState {
    $state = new BrowserState(BrowserProfiles::iPad($dir), preview: new WebKitPreview());
    $state->claimWindowRecord();
    return $state;
};
try {
    $s = $open();
    check(!$s->restoreSession && !$s->isPrivate(), 'fresh regular catalog does not opt into restoring addresses');
    try {
        new BrowserState(BrowserProfiles::open($dir . '/desktop.store'), preview: new WebKitPreview());
        check(false, 'desktop catalog must not be accepted');
    } catch (LogicException) {
        check(true, 'desktop profile rejected');
    }
    $s->openTab();
    $s->tabs->commit('tab-1', 'https://example.com/first');
    $s->saveWebKitWorkspace();
    same([], $open()->tabs->items, 'no session without opt-in');

    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1032, 1376);
    $ui->rt->touch = true;
    $ui->theme = MyPHP\UI\Theme::phone(false);
    $ui->frame(3);
    $ui->clickLabel('Actions');
    $ui->frame(3);
    $ui->clickLabel('Restore tabs on startup');
    $ui->frame(2);
    App::dispatch();
    check($s->restoreSession, 'iPad Actions switch enables restore');
    $s->openTab();
    $s->tabs->commit('tab-2', 'https://example.com/second#section');
    $s->tabs->beginNavigation('tab-2', 'https://example.com/pending');
    $s->openTab(background: true);
    $s->tabs->beginNavigation('tab-3', 'https://example.com/unfinished');
    $s->openTab(background: true);
    $s->tabs->commit('tab-4', 'http://localhost/unsafe');
    $s->enterSplit('tab-1');
    $s->splitFraction = 0.65;
    $transfer = new MyPHP\DownloadProgress(77, MyPHP\DownloadStatus::Downloading, '', received: 1024, total: 4096);
    $s->webKitTransfers['tab-1'] = $transfer;
    $s->webKitMedia = $oldPolicy = ['tab' => 'tab-1', 'context' => 27, 'microphone' => true];
    $s->webKitMediaVisible = true;
    $save = App::onDidResignActive($s->resignWebKitWorkspace(...));
    App::activeChanged(false);
    App::activeChanged(true);
    $save();
    $s->chooseWebKitMedia($oldPolicy, 'microphone', 'ask');
    check(!$s->webKitMediaVisible && $s->webKitMedia === [], 'resign retires the permission sheet and late replies');
    same($transfer, $s->webKitTransfers['tab-1'], 'resign/activate does not synthesize a download result');
    $reopened = $open();
    check(
        $reopened->webKitTransfers === [] && $reopened->pastDownloads() === [],
        'no transfer replay or receipt on relaunch',
    );
    unset($s->webKitTransfers['tab-1']);
    $private = $s->startPrivateBrowsing();
    $private->tabs->commit('tab-1', 'https://example.com/private');
    $private->saveWebKitWorkspace();
    $off = App::onDidResignActive($s->resignWebKitWorkspace(...));
    App::activeChanged(false);
    $off();
    $r = $open();
    same(
        ['https://example.com/first', 'https://example.com/second#section'],
        array_column($r->tabs->items, 'url'),
        'only regular committed and admissible destinations',
    );
    same('tab-2', $r->tabs->selection, 'active tab recovered by stable key');
    same(['tab-2', 'tab-1', 0.65], [$r->splitLeftId, $r->splitRightId, $r->splitFraction], 'paired window metadata');
    check($r->activeView() === null && !$r->tabs->active()['showWeb'], 'no renderer from opening the database');
    check(
        !str_contains(serialize($r->tabs->items), 'https://example.com/pending'),
        'pending URL not kept as title',
    );
    same(null, $r->tabs->active()['pendingUrl'], 'pending navigation not replayed');
    $private->endPrivateBrowsing();
    $primary = $r->spaces->selection;
    $second = $r->spaces->create('Second', null);
    $r->switchSpace($second);
    $r->openTab();
    $r->tabs->commit('tab-3', 'https://example.com/other-space');
    $otherWindow = $r->spaces->forWindow();
    $r->moveCurrentSpace($primary, $second);
    $r->moveCurrentSpace($second, 'removed');
    same([$primary, $second], array_keys($r->spaces->items), 'ignore stale moves');
    $r->moveCurrentSpace($second, $primary);
    same([$second, $primary], array_keys($otherWindow->items), 'space order shared by ID');
    same('tab-3', $r->tabs->selection, 'reorder preserves the active tab');
    $r->saveWebKitWorkspace();
    $r = $open();
    same([$second, $primary], array_keys($r->spaces->items), 'persist space order');
    same($second, $r->spaces->selection, 'preserve selected space');
    same('https://example.com/other-space', $r->tabs->displayAddress(), 'restore active tab in other space');
    $r->switchSpace($primary);
    same('https://example.com/second#section', $r->tabs->displayAddress(), 'previous space selection retained');
    $r->closeTab($r->tabs->selection);
    same([], $r->archive->items, 'closing a restored page does not archive it to disk');
    $r->setRestoreSession(false);
    $r->saveWebKitWorkspace();
    $disabled = $open();
    check(
        !$disabled->restoreSession
        && $disabled->tabs->items === []
        && $disabled->profiles->sessionWindows()->items === [],
        'opt-out removes both tab and window rows',
    );
    $disabled->setRestoreSession(true);
    $disabled->openTab();
    $disabled->tabs->commit($disabled->tabs->selection, 'https://example.com/reset');
    $disabled->openTab();
    $disabled->tabs->commit($disabled->tabs->selection, 'https://example.com/paired');
    $disabled->enterSplit('tab-1');
    $disabled->saveWebKitWorkspace();
    $reset = $open();
    $before = $reset->tabs->items;
    check($reset->isSplit() && count($before) === 2, 'reset starts with a restored split');
    $panel = new Headless(Content::file(__DIR__ . '/../view.php', $reset)->view, 1032, 1376);
    $panel->rt->touch = true;
    $panel->theme = MyPHP\UI\Theme::phone(false);
    $panel->frame(3);
    foreach (['Cancel', 'Clear'] as $action) {
        $panel->clickLabel('Actions');
        $panel->frame(3);
        $panel->clickLabel('Clear Site Data…');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmClearWebKit && $reset->tabs->items === $before, 'confirmation before closing tabs');
        $panel->clickText($action);
        $panel->frame(3);
        if ($action === 'Cancel') {
            same($before, $reset->tabs->items, 'cancel preserves the visible split and saved tabs');
        }
    }
    same(['about:blank'], array_column($reset->tabs->items, 'url'), 'reset replaces tabs with one local page');
    check(!$reset->isSplit() && $reset->restoreSession && $open()->tabs->items === [], 'no split or restore replay');
    check(!$reset->keepsWebsiteData(), 'tab restoration does not retain sign-ins');
    foreach (['Cancel', 'Save'] as $action) {
        $panel->clickLabel('Actions');
        $panel->frame(3);
        $panel->clickLabel('Keep website data');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmKeepWebKit && !$reset->keepsWebsiteData(), 'explicit website storage consent');
        $panel->clickText($action);
        $panel->frame(3);
        same($action === 'Save', $open()->keepsWebsiteData(), 'only Save persists the storage choice');
    }
    $reset->dismissToast();
    $active = $reset->tabs->selection;
    $reset->webKitTransfers[$active] = new MyPHP\DownloadProgress(
        81,
        MyPHP\DownloadStatus::Paused,
        '',
        received: 100,
        total: 200,
    );
    foreach ([[1032, 1376], [480, 800]] as [$panel->w, $panel->h]) {
        $panel->frame(3);
        foreach (['Resume later', 'Resume', 'Cancel'] as $label) {
            $control = $panel->byLabel($label);
            same($control->id, $panel->rt->pressTarget(...$panel->middle($control)), "$label clear of Actions overlay");
        }
        $panel->clickLabel('Resume later');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmDeferDownload && $reset->deferDownloadToken === 81, 'confirm replacing checkpoint');
        $panel->clickText('Cancel');
        $panel->frame(3);
        check(!$reset->confirmDeferDownload && isset($reset->webKitTransfers[$active]), 'cancel keeps download paused');
    }
    [$panel->w, $panel->h] = [1032, 1376];
    check(!$reset->controlWebKitDownload($active, 80, 'defer'), 'no stale checkpoint');
    unset($reset->webKitTransfers[$active]);
    $panel->frame(3);
    $panel->clickLabel('Actions');
    $panel->frame(3);
    $panel->clickLabel('Keep website data');
    App::dispatch();
    $panel->frame(3);
    check($reset->confirmClearWebKit && $reset->keepsWebsiteData(), 'turning off asks before clearing');
    $panel->clickText('Cancel');
    $panel->frame(3);
    $private = $reset->startPrivateBrowsing();
    check($private->isPrivate() && !$private->keepsWebsiteData(), 'private ignores the saved preference');
    $private->endPrivateBrowsing();
    $record = $reset->profiles->websiteStorage();
    check(strlen($record->token) === 32, 'opaque per-catalog store name');
    $reset->profiles->changeWebsiteStorage(false, clearing: true);
    $pending = $open();
    check(!$pending->keepsWebsiteData() && !$pending->canOpenTab(), 'interrupted deletion blocks stale startup pages');
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
