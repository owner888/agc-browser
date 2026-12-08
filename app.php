<?php
declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, Menu, MenuItem, Page, WebEngine, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
if (!enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true)) {
    throw new RuntimeException('AGC Browser needs the current MyPHP source checkout with Chromium loading controls; update the SDK before running.');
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
        new MenuItem('Actual Size', fn() => App::later(fn() => $state->zoom(0)), 'CmdOrCtrl+0'),
        new MenuItem('Zoom In', fn() => App::later(fn() => $state->zoom(1)), 'CmdOrCtrl+Plus'),
        new MenuItem('Zoom Out', fn() => App::later(fn() => $state->zoom(-1)), 'CmdOrCtrl+-'),
        MenuItem::separator(), new MenuItem(role: 'togglefullscreen'),
    ]),
    new MenuItem(role: 'windowMenu'),
]));
App::whenReady(function () use ($state): void {
    $state->window = new Window(new WindowOptions(title: 'AGC Browser', width: 1120, height: 760, minWidth: 640, minHeight: 420,
        content: Content::file(__DIR__ . '/view.php', $state)));
    $state->openTab();
});
App::run();
