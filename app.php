<?php
declare(strict_types=1);

use AgcBrowser\{BrowserProfiles, BrowserState};
use MyPHP\{App, CloseEvent, CrashReporter, CrashReporterOptions, Logger, Menu, MenuItem, Page, PathName, QuitEvent, WebEngine, Window, WindowOptions};
use MyPHP\UI\Content;
use MyPHP\Plugins\Chromium\Profile;

require __DIR__ . '/boot.php';
if (!class_exists(CrashReporter::class) || !method_exists(CrashReporter::class, 'shareLatest') || !enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true) || !in_array('addressChanged', Page::EVENTS, true) || !in_array('newTabRequested', Page::EVENTS, true) || !method_exists(Page::class, 'zoomIn') || !method_exists(Page::class, 'findInPageAsync') || !method_exists(Page::class, 'clearSiteData') || !class_exists(Profile::class) || !method_exists(Profile::class, 'prepare') || !method_exists(Profile::class, 'deleteNamedOnQuit') || !in_array('downloadProgress', Page::EVENTS, true) || !in_array('faviconChanged', Page::EVENTS, true)) {
    throw new RuntimeException('AGC Browser needs the current MyPHP source checkout with Chromium address/loading/tab/find/download/favicon/site-data/profile controls and CrashReporter; update the SDK before running.');
}
require __DIR__ . '/src/BrowserTabs.php';
require __DIR__ . '/src/FindState.php';
require __DIR__ . '/src/DownloadStore.php';
require __DIR__ . '/src/FaviconCache.php';
require __DIR__ . '/src/NavigationInput.php';
require __DIR__ . '/src/BrowserProfileRecord.php';
require __DIR__ . '/src/BrowserProfiles.php';
require __DIR__ . '/src/BrowserState.php';
App::setName('AGC Browser');
// Explicit synthetic-data UI test mode: never reset the regular user's
// profile to test the destructive menu. The same random token reopens the
// same isolated fixture; no caller-supplied directory or production use.
$profileFixture = false;
foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
    if (!str_starts_with($arg, '--profile-fixture')) { continue; }
    if ($profileFixture || !App::isDev() || !preg_match('/^--profile-fixture=([a-f0-9]{16})$/D', $arg, $m)) {
        throw new RuntimeException('Invalid development profile fixture token.');
    }
    $profileFixture = true;
    $fixture = rtrim(sys_get_temp_dir(), '/') . '/agc-browser-profile-fixture-' . $m[1];
    foreach ([$fixture, "$fixture/UserData", "$fixture/Cache", "$fixture/Logs"] as $dir) {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700))) { throw new RuntimeException('Cannot create isolated profile fixture.'); }
    }
    App::setPath(PathName::UserData, "$fixture/UserData");
    App::setPath(PathName::Cache, "$fixture/Cache");
    App::setPath(PathName::Logs, "$fixture/Logs");
    $_SERVER['argv'] = array_values(array_filter($_SERVER['argv'], static fn(string $value) => $value !== $arg));
    Logger::info('Browser isolated profile fixture active', 'browser');
}
$state = new BrowserState(BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store'));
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
    new MenuItem('Profiles', submenu: $state->profileMenu(), onOpen: fn(MenuItem $item) => $item->setSubmenu($state->profileMenu())),
    new MenuItem('Privacy', submenu: [
        new MenuItem('Clear Current Site Data…', fn() => App::later(fn() => App::go($state->clearCurrentSiteData(...)))),
        MenuItem::separator(),
        new MenuItem('Reset All Browser Profiles and Quit…', fn() => App::later(fn() => App::go($state->resetProfileAndQuit(...)))),
        new MenuItem('Cancel Pending Profile Reset', fn() => $state->cancelProfileReset(), disabled: true, id: 'profile-reset-cancel'),
    ]),
    new MenuItem(role: 'windowMenu'),
    new MenuItem(role: 'helpMenu', submenu: [
        new MenuItem('Share Crash Report…', fn() => App::later(fn() => App::go($state->shareCrashReport(...)))),
    ]),
]));
App::onBeforeQuit(static function (QuitEvent $event) use ($state): void { if (!$state->mayCloseDownloads()) { $event->cancel(); } });
App::onDidBecomeActive(static fn() => Logger::debug('Browser application became active', 'browser'));
App::onDidResignActive(static fn() => Logger::debug('Browser application resigned active', 'browser'));
App::whenReady(function () use ($state, $profileFixture): void {
    // Prepare only the logical New Tab before displaying the normal window.
    // Creating its CEF browser would unnecessarily touch the profile during launch.
    $state->openTab();
    $state->window = new Window(new WindowOptions(title: $profileFixture ? 'AGC Browser — Profile Fixture' : 'AGC Browser', width: 1120, height: 760, minWidth: 640, minHeight: 420,
        content: Content::file(__DIR__ . '/view.php', $state)));
    $state->window->on('close', static function (CloseEvent $event) use ($state): void { if (!$state->mayCloseDownloads()) { $event->cancel(); } });
    $state->window->on('focus', static fn() => Logger::debug('Browser window became key', 'browser'));
    $state->window->on('readyToShow', static function (Window $window) use ($state): void {
        Logger::debug('Browser first frame ready; active=' . (App::isActive() ? 'yes' : 'no') . ', key=' . ($window->isFocused() ? 'yes' : 'no'), 'browser');
        App::later(static fn() => App::go($state->showProfileResetResult(...)));
    });
});
App::run();
