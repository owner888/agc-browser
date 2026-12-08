<?php
declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/BrowserTabs.php';
require __DIR__ . '/src/NavigationInput.php';
require __DIR__ . '/src/BrowserState.php';

$state = new BrowserState();
App::setName('AGC Browser');
App::whenReady(function () use ($state): void {
    $state->window = new Window(new WindowOptions(title: 'AGC Browser', width: 1120, height: 760, minWidth: 640, minHeight: 420,
        content: Content::file(__DIR__ . '/view.php', $state)));
    $state->openTab();
});
App::run();
