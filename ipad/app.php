<?php

declare(strict_types=1);

use AgcBrowser\IPad\PreviewState;
use MyPHP\{App, Device, DevTools, PageOptions, Window, WindowOptions};
use MyPHP\UI\Content;

if (!class_exists(App::class)) {
    require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with the MyPHP CLI.')) . '/src/autoload.php';
}
require __DIR__ . '/src/BrowserTabs.php';
require __DIR__ . '/PreviewState.php';

if (!App::isIOS() || !Device::isPad()) {
    throw new RuntimeException('This preview runs on iPadOS only.');
}

$state = new PreviewState();
App::setName('AGC Browser Preview');
App::whenReady(static function () use ($state): void {
    $state->window = new Window(new WindowOptions(
        title: 'AGC Browser Preview',
        content: Content::file(__DIR__ . '/view.php', $state),
        page: new PageOptions(devTools: DevTools::Disabled),
    ));
    $state->openTab();
});
App::run();
