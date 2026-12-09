<?php
declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, CloseEvent, CrashReporter, CrashReporterOptions, Logger, Menu, MenuItem, Page, QuitEvent, WebEngine, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
if (!class_exists(CrashReporter::class) || !method_exists(CrashReporter::class, 'shareLatest') || !enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true) || !in_array('addressChanged', Page::EVENTS, true) || !in_array('newTabRequested', Page::EVENTS, true) || !method_exists(Page::class, 'zoomIn') || !method_exists(Page::class, 'findInPageAsync') || !method_exists(Page::class, 'clearSiteData') || !in_array('downloadProgress', Page::EVENTS, true) || !in_array('faviconChanged', Page::EVENTS, true)) {
    throw new RuntimeException('AGC Browser needs the current MyPHP source checkout with Chromium address/loading/tab/find/download/favicon/site-data controls and CrashReporter; update the SDK before running.');
}
require __DIR__ . '/src/BrowserTabs.php';
require __DIR__ . '/src/FindState.php';
require __DIR__ . '/src/DownloadStore.php';
require __DIR__ . '/src/FaviconCache.php';
require __DIR__ . '/src/NavigationInput.php';
require __DIR__ . '/src/BrowserState.php';

$state = new BrowserState();
App::setName('AGC Browser');
// Developer preview: keep sanitized local crash evidence. Upload remains
// disabled until the app has explicit consent and a dedicated runtime token.
if (App::isDev()) { CrashReporter::start(new CrashReporterOptions(enabled: true, shareEndpoint: 'https://api.agccam.com/api/crash-report')); }
// Native menu accelerators also work when the Chromium page has focus.
App::setMenu(new Menu([
    new MenuItem(role: 'appMenu'),
    new MenuItem(role: 'fileMenu', submenu: [
        new MenuItem('New Tab', fn() => App::later(fn() => $state->openTab()), 'CmdOrCtrl+T'),
        new MenuItem('Close Tab', fn() => App::later(fn() => $state->closeTab($state->tabs->selection)), 'CmdOrCtrl+W'),
        MenuItem::separator(), new MenuItem(role: 'close', accelerator: 'CmdOrCtrl+Shift+W'),
    ]),
    new MenuItem(role: 'editMenu'),
    new MenuItem(role: 'viewMenu', submenu: [
        new MenuItem('Enter Address', fn() => $state->focusAddress(), 'CmdOrCtrl+L'),
        new MenuItem('Back', fn() => App::later(fn() => $state->back()), 'CmdOrCtrl+['),
        new MenuItem('Forward', fn() => App::later(fn() => $state->forward()), 'CmdOrCtrl+]'),
        new MenuItem('Reload', fn() => App::later(fn() => $state->reload()), 'CmdOrCtrl+R'),
        new MenuItem('Reload Ignoring Cache', fn() => App::later(fn() => $state->reloadIgnoringCache()), 'CmdOrCtrl+Shift+R'),
        new MenuItem('Stop Loading', fn() => App::later(fn() => $state->stop())),
        new MenuItem('Downloads', fn() => $state->showDownloads(), 'CmdOrCtrl+Shift+J'),
        MenuItem::separator(),
        new MenuItem('Find in Page…', fn() => App::later(fn() => $state->showFind()), 'CmdOrCtrl+F', disabled: true, id: 'find-open'),
        new MenuItem('Find Next', fn() => App::later(fn() => $state->searchFind(true)), 'CmdOrCtrl+G', disabled: true, id: 'find-next'),
        new MenuItem('Find Previous', fn() => App::later(fn() => $state->searchFind(true, true)), 'CmdOrCtrl+Shift+G', disabled: true, id: 'find-previous'),
        new MenuItem('Close Find Bar', fn() => App::later(fn() => $state->closeFind()), 'Escape', disabled: true, id: 'find-close'),
        MenuItem::separator(),
        new MenuItem(role: 'resetZoom', click: fn() => App::later(fn() => $state->zoom(0))),
        new MenuItem(role: 'zoomIn', click: fn() => App::later(fn() => $state->zoom(1))), // native role also supplies Cmd+=
        new MenuItem(role: 'zoomOut', click: fn() => App::later(fn() => $state->zoom(-1))),
        MenuItem::separator(), new MenuItem(role: 'togglefullscreen'),
    ]),
    new MenuItem('Privacy', submenu: [
        new MenuItem('Clear Current Site Data…', fn() => App::later(fn() => App::go($state->clearCurrentSiteData(...)))),
    ]),
    new MenuItem(role: 'windowMenu'),
    new MenuItem(role: 'helpMenu', submenu: [
        new MenuItem('Share Crash Report…', fn() => App::later(fn() => App::go($state->shareCrashReport(...)))),
    ]),
]));
App::onBeforeQuit(static function (QuitEvent $event) use ($state): void { if (!$state->mayCloseDownloads()) { $event->cancel(); } });
App::onDidBecomeActive(static fn() => Logger::debug('Browser application became active', 'browser'));
App::onDidResignActive(static fn() => Logger::debug('Browser application resigned active', 'browser'));
App::whenReady(function () use ($state): void {
    // Prepare only the logical New Tab before displaying the normal window.
    // Creating its CEF browser would unnecessarily touch the profile during launch.
    $state->openTab();
    $state->window = new Window(new WindowOptions(title: 'AGC Browser', width: 1120, height: 760, minWidth: 640, minHeight: 420,
        content: Content::file(__DIR__ . '/view.php', $state)));
    $state->window->on('close', static function (CloseEvent $event) use ($state): void { if (!$state->mayCloseDownloads()) { $event->cancel(); } });
    $state->window->on('focus', static fn() => Logger::debug('Browser window became key', 'browser'));
    $state->window->on('readyToShow', static function (Window $window): void {
        Logger::debug('Browser first frame ready; active=' . (App::isActive() ? 'yes' : 'no') . ', key=' . ($window->isFocused() ? 'yes' : 'no'), 'browser');
    });
});
App::run();
