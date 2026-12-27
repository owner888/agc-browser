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

$preview = new WebKitPreview(online: true);
App::setName('AGC Browser Preview');
try {
    $profiles = BrowserProfiles::iPad(App::path(MyPHP\PathName::UserData));
    $state = new BrowserState($profiles, preview: $preview);
    $state->claimWindowRecord();
} catch (Throwable) {
    // Do not overwrite an unreadable catalog or log its URLs and paths.
    MyPHP\Logger::error('Cannot open the iPad workspace. Using temporary storage.', 'browser');
    $state = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    $state->error = 'Cannot open the saved workspace. This session is temporary.';
    $state->showError = true;
}
App::onDidResignActive($state->resignWebKitWorkspace(...));
$ready = false;
$pendingAddress = null;
App::onOpenURL(static function (string $input) use ($state, &$ready, &$pendingAddress): void {
    $address = BrowserState::externalWebKitAddress($input);
    if ($address === null) {
        return;
    }
    if (!$ready) {
        $pendingAddress ??= $address;
        return;
    }
    $state->reviewWebKitAddress($address);
});
App::whenReady(static function () use ($state, $preview, &$ready, &$pendingAddress): void {
    try {
        $preview->prepare();
    } catch (Throwable $error) {
        // Still present the workspace. The factory refuses every native tab
        // without compiled rules, and openTab reports the failure in the UI.
        MyPHP\Logger::error('Cannot prepare preview rules: ' . $error->getMessage(), 'browser');
    }
    $state->window = new Window(new WindowOptions(
        title: 'AGC Browser Preview',
        content: Content::file(__DIR__ . '/view.php', $state),
        page: new PageOptions(devTools: DevTools::Disabled),
    ));
    $state->window->on('closed', static fn() => $state->windowClosed());
    $state->startWebKitWorkspace();
    $ready = true;
    if ($pendingAddress !== null) {
        $state->reviewWebKitAddress($pendingAddress);
        $pendingAddress = null;
    }
});
App::run();
