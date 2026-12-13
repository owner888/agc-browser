<?php
declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles};
use MyPHP\{App, CrashReporter, CrashReporterOptions, Logger, Page, PathName, QuitEvent, WebEngine};
use MyPHP\Plugins\Chromium\{PrivateProfile, Profile};

require __DIR__ . '/boot.php';
if (!class_exists(CrashReporter::class) || !method_exists(CrashReporter::class, 'shareLatest') || !enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true) || !in_array('addressChanged', Page::EVENTS, true) || !in_array('newTabRequested', Page::EVENTS, true) || !method_exists(Page::class, 'zoomIn') || !method_exists(Page::class, 'findInPageAsync') || !method_exists(Page::class, 'clearSiteData') || !method_exists(Page::class, 'sitePermissions') || !method_exists(Page::class, 'setFileSelectionHandler') || !class_exists(Profile::class) || !method_exists(Profile::class, 'prepare') || !method_exists(Profile::class, 'deleteNamedOnQuit') || !class_exists(PrivateProfile::class) || !in_array('downloadProgress', Page::EVENTS, true) || !in_array('faviconChanged', Page::EVENTS, true) || !function_exists('String') || !(new ReflectionParameter('Label', 'title'))->getType() instanceof ReflectionUnionType) {
    throw new RuntimeException('AGC Browser needs the current MyPHP source checkout with Chromium address/loading/tab/find/download/favicon/site-data/profile controls and CrashReporter; update the SDK before running.');
}
require __DIR__ . '/src/bootstrap.php';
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
$profiles = BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store');
App::setLocale($profiles->language()); // the language chosen in Settings; '' follows the system's
if (($extPaths = $profiles->activeExtensionPaths()) !== []) {
    putenv('MYPHP_CEF_LOAD_EXTENSIONS=' . implode(',', $extPaths));
}
// Chromium's own parallel downloading, off by default on the desktop: a large download goes over several connections
// when the server allows byte ranges.
putenv('MYPHP_CEF_ENABLE_FEATURES=ParallelDownloading');
// The browser's own PDF controls stand in for the toolbar of Chromium's PDF viewer, as Nook's replace WebKit's.
putenv('MYPHP_CEF_HIDE_PDF_TOOLBAR=1');
$browser = new BrowserApplication($profiles, $profileFixture);
// Developer preview: keep sanitized local crash evidence. Upload remains
// disabled until the app has explicit consent and a dedicated runtime token.
if (App::isDev()) { CrashReporter::start(new CrashReporterOptions(enabled: true, shareEndpoint: 'https://api.agccam.com/api/crash-report')); }
// Native Ed25519 + bsdiff updater plugin; dev builds never check in the background.
App::use(\MyPHP\Plugins\Updater\Native\Native::plugin());
// Native menu accelerators also work when the Chromium page has focus.
App::setMenu($browser->menu());
App::onLocaleChanged(static function () use ($browser): void { $browser->rebuildMenu(); }); // a menu item's label is said as the menu is built
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void {
    if (!$browser->mayQuit() || $browser->shouldConfirmQuit()) { $event->cancel(); }
});
// Standard macOS browser lifecycle (like Arc/Safari/Chrome): closing the last window keeps the app alive;
// clicking the Dock icon reopens a window, and only Cmd+Q quits.
App::onWindowAllClosed(static function (): void {});
App::onActivate(static function (bool $hasVisible) use ($browser): void {
    if (!$hasVisible && $browser->windows() === []) {
        $state = $browser->openRegular();
        if (!$state->onboardingVisible && !$state->isPrivate()) {
            App::later(static function () use ($state): void {
                if ($state->window === null || $state->window->isDestroyed() || $state->onboardingVisible) { return; }
                $state->tabs->selection = '';
                $state->selectionChanged();
                $state->address = '';
                $state->openTab();
            });
        }
    }
});
App::onDidBecomeActive(static fn() => Logger::debug('Browser application became active', 'browser'));
App::onDidResignActive(static fn() => Logger::debug('Browser application resigned active', 'browser'));
App::whenReady(static function () use ($browser, $profiles): void {
    $state = $browser->openRegular();
    if (($icon = $profiles->appIcon()) !== 'classic') { \AgcBrowser\BrowserAppIcons::apply($icon); }
    $openedExternal = false;
    foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
        if (str_starts_with($arg, 'agc-browser://')) {
            if ($browser->handleLauncherUrl($arg)) { $openedExternal = true; }
        } elseif (str_starts_with($arg, 'http://') || str_starts_with($arg, 'https://')) {
            $state->openTab($arg, true);
            $openedExternal = true;
        }
    }
    // Match Arc's reopen flow: keep restored tabs lazy in sidebar and present the centered Command Palette on launch.
    if (!$openedExternal && !$state->onboardingVisible && !$state->isPrivate()) {
        App::later(static function () use ($state): void {
            if ($state->window === null || $state->window->isDestroyed() || $state->onboardingVisible) { return; }
            $state->tabs->selection = '';
            $state->selectionChanged();
            $state->address = '';
            $state->openTab();
        });
    }
});
App::run();
