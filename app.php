<?php
declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles};
use MyPHP\{App, CrashReporter, CrashReporterOptions, Logger, Page, PathName, QuitEvent, WebEngine};
use MyPHP\Plugins\Chromium\{PrivateProfile, Profile};

require __DIR__ . '/boot.php';
if (!class_exists(CrashReporter::class) || !method_exists(CrashReporter::class, 'shareLatest') || !enum_exists(WebEngine::class) || !in_array('loadingChanged', Page::EVENTS, true) || !in_array('addressChanged', Page::EVENTS, true) || !in_array('newTabRequested', Page::EVENTS, true) || !method_exists(Page::class, 'zoomIn') || !method_exists(Page::class, 'findInPageAsync') || !method_exists(Page::class, 'clearSiteData') || !method_exists(Page::class, 'sitePermissions') || !method_exists(Page::class, 'setFileSelectionHandler') || !class_exists(Profile::class) || !method_exists(Profile::class, 'prepare') || !method_exists(Profile::class, 'deleteNamedOnQuit') || !class_exists(PrivateProfile::class) || !in_array('downloadProgress', Page::EVENTS, true) || !in_array('faviconChanged', Page::EVENTS, true)) {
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
require __DIR__ . '/src/BrowserApplication.php';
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
$browser = new BrowserApplication(BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store'), $profileFixture);
// Developer preview: keep sanitized local crash evidence. Upload remains
// disabled until the app has explicit consent and a dedicated runtime token.
if (App::isDev()) { CrashReporter::start(new CrashReporterOptions(enabled: true, shareEndpoint: 'https://api.agccam.com/api/crash-report')); }
// Native menu accelerators also work when the Chromium page has focus.
App::setMenu($browser->menu());
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void { if (!$browser->mayQuit()) { $event->cancel(); } });
App::onDidBecomeActive(static fn() => Logger::debug('Browser application became active', 'browser'));
App::onDidResignActive(static fn() => Logger::debug('Browser application resigned active', 'browser'));
App::whenReady($browser->openRegular(...));
App::run();
