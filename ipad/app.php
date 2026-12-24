<?php

declare(strict_types=1);

use AgcBrowser\{BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, Device, DevTools, PageOptions, Window, WindowOptions};
use MyPHP\UI\Content;

if (!class_exists(App::class)) {
    require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with the MyPHP CLI.')) . '/src/autoload.php';
}
if (!App::isIOS() || !Device::isPad()) {
    throw new RuntimeException('This preview runs on iPadOS only.');
}

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/WebKitPreview.php';

$state = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
App::setName('AGC Browser Preview');
App::whenReady(static function () use ($state): void {
    $state->window = new Window(new WindowOptions(
        title: 'AGC Browser Preview',
        content: Content::file(__DIR__ . '/view.php', $state),
        page: new PageOptions(devTools: DevTools::Disabled),
    ));
    $state->window->on('closed', static fn() => $state->windowClosed());
    $state->openTab();
});
App::run();
