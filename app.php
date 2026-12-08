<?php
declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, Logger, Menu, MenuItem, Page, WebEngine, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
if (!enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true) || !in_array('addressChanged', Page::EVENTS, true) || !in_array('newTabRequested', Page::EVENTS, true) || !method_exists(Page::class, 'zoomIn')) {
    throw new RuntimeException('AGC Browser needs the current MyPHP source checkout with Chromium address/loading/tab events; update the SDK before running.');
}
require __DIR__ . '/src/BrowserTabs.php';
require __DIR__ . '/src/NavigationInput.php';
require __DIR__ . '/src/BrowserState.php';

$state = new BrowserState();
App::setName('AGC Browser');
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
        MenuItem::separator(),
        new MenuItem(role: 'resetZoom', click: fn() => App::later(fn() => $state->zoom(0))),
        new MenuItem(role: 'zoomIn', click: fn() => App::later(fn() => $state->zoom(1))), // native role also supplies Cmd+=
        new MenuItem(role: 'zoomOut', click: fn() => App::later(fn() => $state->zoom(-1))),
        MenuItem::separator(), new MenuItem(role: 'togglefullscreen'),
    ]),
    new MenuItem(role: 'windowMenu'),
]));
App::onDidBecomeActive(static fn() => Logger::debug('Browser application became active', 'browser'));
App::whenReady(function () use ($state): void {
    $state->window = new Window(new WindowOptions(title: 'AGC Browser', width: 1120, height: 760, minWidth: 640, minHeight: 420, hidden: true,
        content: Content::file(__DIR__ . '/view.php', $state)));
    $state->window->on('focus', static fn() => Logger::debug('Browser window became key', 'browser'));
    $state->window->on('readyToShow', static function (Window $window): void {
        // Do not activate from the launching delegate or Metal draw callback.
        // Show once the first UI frame is ready, on an ordinary AppKit turn.
        App::later(static function () use ($window): void {
            if ($window->isDestroyed()) { return; }
            $window->show();
            Logger::debug('Browser first frame ready; window shown, activation requested; active=' . (App::isActive() ? 'yes' : 'no') . ', key=' . ($window->isFocused() ? 'yes' : 'no'), 'browser');
        });
    });
    $state->openTab();
});
App::run();
