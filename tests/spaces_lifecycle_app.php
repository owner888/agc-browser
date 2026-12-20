<?php

// Explicit signed scratch-app Spaces scenario. Only synthetic loopback pages.
declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles, BrowserState};
use MyPHP\{App, Logger, Menu, PathName, QuitEvent};
use MyPHP\Plugins\Chromium\Profile;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/bootstrap.php';
$root = realpath($argv[1] ?? '');
$url = $argv[2] ?? '';
$phase = $argv[3] ?? '';
if (
    !App::isDev()
    || $root === false
    || basename($root) !== 'data'
    || !preg_match('/^agc-browser-profile-smoke-[a-f0-9]{16}$/D', basename(dirname($root)))
    || !preg_match('~^http://127\.0\.0\.1:[0-9]+/$~D', $url)
    || !in_array($phase, ['spaces-seed', 'spaces-restore'], true)
) {
    throw new RuntimeException('Invalid isolated Spaces fixture');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Spaces Lifecycle Probe');
foreach ([PathName::UserData, PathName::Cache, PathName::Logs] as $name) {
    $dir = $root . '/' . $name->value;
    if (is_link($dir) || !is_dir($dir) && !mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot make isolated fixture directory');
    }
    App::setPath($name, $dir);
}
Logger::console(true);
Logger::setLevel(Logger::INFO);
$profiles = BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store');
$browser = new BrowserApplication($profiles, true);
App::setMenu($browser->menu());
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void {
    if (!$browser->mayQuit()) {
        $event->cancel();
    }
});
App::whenReady(function () use ($browser, $profiles, $phase, $root, $url): void {
    try {
        $wait = static function (Closure $done, string $failure): void {
            $deadline = microtime(true) + 15;
            while (!$done()) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException($failure);
                }
                App::sleep(0.025);
            }
        };
        $visit = static function (BrowserState $state, string $path, string $title) use ($url, $wait): void {
            $state->address = $url . $path;
            $state->navigate();
            $wait(static function () use ($state, $url, $title): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === $title
                );
            }, 'Unexpected space data: ' . $state->spaceName());
            Logger::info('AGC ' . $state->spaceName() . ': ' . $title, 'browser');
        };
        $state = $browser->openRegular();
        $checkPeek = static function (BrowserState $state, string $title) use ($url, $wait): void {
            $windowTitle = $state->window->title();
            $state->openPeek($url . 'site-check');
            $wait(
                fn() => ($state->peek['title'] ?? null) === $title && ($state->peek['loading'] ?? true) === false,
                'Peek did not report the active profile page title and finish loading',
            );
            $view = $state->peek['view'];
            if ($state->window->title() !== $windowTitle) {
                throw new RuntimeException('Peek changed the browser window title');
            }
            $state->dismissPeek();
            if ($state->peek !== null || !$view->isDestroyed()) {
                throw new RuntimeException('Closing Peek did not destroy its WebView');
            }
            Logger::info('AGC Peek loaded and closed: ' . $title, 'browser');
        };
        $select = static function (string $name, string $id) use ($state, $wait): void {
            $menu = App::menu()->itemById('browser-spaces') ?? throw new RuntimeException(
                'Missing product Spaces menu',
            );
            Menu::willOpen($menu->uid);
            foreach ($menu->submenu as $item) {
                if ($item->label === $name) {
                    Menu::clicked($item->uid, $state->window);
                    $wait(fn() => $state->spaces->selection === $id, 'Space menu routed incorrectly');
                    return;
                }
            }
            throw new RuntimeException('Space missing from native menu');
        };
        if ($phase === 'spaces-seed') {
            $personal = $state->spaces->selection;
            if ($state->spaceName() !== 'Personal' || $state->activeProfile() !== null) {
                throw new RuntimeException('Invalid initial space');
            }
            $state->openThemeEditor();
            $state->moveThemePoint(0.8, 0.23);
            $state->themeDraft->colors = 2;
            $state->themeDraft->intensity = 0.72;
            $state->themeDraft->texture = 'denim';
            $state->setThemeGrain(0.45);
            $state->commitTheme();
            $state->closeThemeEditor();
            $state->resizeSidebar(80, 100);
            $state->finishSidebarResize();
            $personalStops = $state->activeTheme()->stops(true);
            $visit($state, 'storage-seed', 'Site 001111');
            $checkPeek($state, 'Site 001111');
            $personalTab = $state->tabs->selection;
            $research = $state->spaces->create('Research', null);
            $state->switchSpace($research);
            $visit($state, 'site-check', 'Site 001111');
            $researchTab = $state->tabs->selection;
            if ($researchTab === $personalTab || count($state->visibleTabs()) !== 1) {
                throw new RuntimeException('Shared profile space did not own separate tabs');
            }
            $select('Personal', $personal);
            if ($state->tabs->selection !== $personalTab || $state->address !== $url . 'site-check') {
                throw new RuntimeException('Original space selection/draft not restored');
            }
            $work = $profiles->create('Work');
            $state->switchProfile($work);
            $workSpace = $state->spaces->selection;
            $visit($state, 'site-check', 'Site 000000');
            $visit($state, 'local-seed', 'Site 001000');
            $checkPeek($state, 'Site 001000');
            $workTab = $state->tabs->selection;
            $workResearch = $state->spaces->create('Work Research', $work);
            $state->switchSpace($workResearch);
            $visit($state, 'site-check', 'Site 001000');
            $newTab = App::menu()->itemById('browser-new-tab');
            Menu::clicked($newTab->uid, $state->window);
            $wait(
                fn() => $state->draftNewTab && $state->commandPalette->isVisible,
                'New Tab did not start address draft',
            );
            if (count($state->visibleTabs()) !== 1) {
                throw new RuntimeException('Unsubmitted draft created a tab');
            }
            $visit($state, 'site-check', 'Site 001000');
            if (count($state->visibleTabs()) !== 2) {
                throw new RuntimeException('New URL did not create tab in active space');
            }
            if ($state->tabs->active()['spaceId'] !== $workResearch || $state->activeProfile() !== $work) {
                throw new RuntimeException('New tab context mismatch');
            }
            $select('Work', $workSpace);
            if ($state->tabs->selection !== $workTab || count($state->visibleTabs()) !== 1) {
                throw new RuntimeException('Work selected tab not restored');
            }
            $blocked = false;
            try {
                $state->requestNamedProfileAction($work, true);
            } catch (RuntimeException) {
                $blocked = true;
            }
            if (!$blocked || Profile::resetPending()) {
                throw new RuntimeException('Referenced profile deletion was not refused');
            }
            $state->removeConfirmedSpace($research);
            if (isset($state->spaces->items[$research]) || isset($state->tabs->items[$researchTab])) {
                throw new RuntimeException('Space deletion did not close only its tabs');
            }
            $select('Personal', $personal);
            $visit($state, 'site-check', 'Site 001111');
            $state->spaces->rename($workResearch, 'Work Research Renamed');
            $state->setSpaceIcon($workResearch, 'briefcase');
            $state->switchSpace($workResearch);
            if ($state->activeTheme() !== null || $state->sidebarWidth !== 340.0) {
                throw new RuntimeException('Theme leaked into another Space or width changed on switch');
            }
            $state->openThemeEditor();
            $state->changeThemePresetPage(2);
            $state->chooseThemePreset(4);
            $state->themeDraft->texture = 'tweed';
            $state->setThemeGrain(0.25);
            $state->commitTheme();
            $state->closeThemeEditor();
            file_put_contents($root . '/ids.json', json_encode([
                'work' => $work,
                'personalSpace' => $personal,
                'workSpace' => $workSpace,
                'selectedSpace' => $workResearch,
                'personalStops' => $personalStops,
                'selectedStops' => $state->activeTheme()->stops(true),
            ], JSON_THROW_ON_ERROR));
        } else {
            $ids = json_decode((string) file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR);
            if (
                $state->spaces->selection !== $ids['selectedSpace']
                || $state->spaceName() !== 'Work Research Renamed'
                || $state->spaceIcon() !== 'briefcase'
                || $state->activeProfile() !== $ids['work']
                || count($state->spaces->items) !== 3
                || count($state->tabs->items) !== 4
                || $state->activeView() !== null
            ) {
                throw new RuntimeException('Saved space/selection or lazy session tabs did not restore cleanly');
            }
            if (
                $state->sidebarWidth !== 340.0
                || $state->activeTheme()?->stops(true) !== $ids['selectedStops']
                || $state->activeTheme()?->tone !== 0.5
                || $state->activeTheme()?->texture !== 'tweed'
                || $state->activeTheme()?->grain !== 0.25
            ) {
                throw new RuntimeException('Window width/selected theme did not persist across launch');
            }
            // Active restored tab loads lazily once the window is ready; background tabs stay unloaded.
            $state->ensureActiveLoaded();
            $wait(static function () use ($state, $url): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'Site 001000'
                );
            }, 'Restored active tab did not lazily load in Work profile');
            // Closing an ordinary tab pushes onto closed stack; Reopen Closed Tab menu restores it.
            $closing = $state->tabs->selection;
            $state->closeTab($closing);
            $reopen = App::menu()->itemById('browser-reopen-tab') ?? throw new RuntimeException(
                'Missing Reopen Closed Tab menu',
            );
            if (!$state->canReopenClosedTab() || !$reopen->isEnabled()) {
                throw new RuntimeException('Reopen Closed Tab did not enable after closing ordinary tab');
            }
            Menu::clicked($reopen->uid, $state->window);
            $wait(static function () use ($state, $url, $closing): bool {
                $page = $state->activeView()?->page();
                return (
                    $state->tabs->selection !== $closing
                    && $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'Site 001000'
                );
            }, 'Reopen Closed Tab menu did not restore live page');
            $select('Personal', $ids['personalSpace']);
            $wait(static function () use ($state, $url): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'Site 001111'
                );
            }, 'Personal restored tab did not lazily load with Default profile storage');
            if (
                $state->activeTheme()?->stops(true) !== $ids['personalStops']
                || $state->activeTheme()?->texture !== 'denim'
                || $state->activeTheme()?->grain !== 0.45
            ) {
                throw new RuntimeException('Personal theme did not survive named Space selection');
            }
            $select('Work', $ids['workSpace']);
            $wait(static function () use ($state, $url): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'Site 001000'
                );
            }, 'Work restored tab did not lazily load with Work profile storage');
            if ($state->liveViewCount() < 2) {
                throw new RuntimeException('Expected multiple live CEF views before unloading inactive tabs');
            }
            $unloadMenu = App::menu()->itemById('browser-unload-inactive') ?? throw new RuntimeException(
                'Missing Unload Inactive Tabs menu',
            );
            Menu::clicked($unloadMenu->uid, $state->window);
            $wait(
                fn() => $state->liveViewCount() === 1,
                'Unload Inactive Tabs menu did not release background CEF views',
            );
            // Re-selecting Personal lazily recreates its CEF view with preserved Default profile storage.
            $select('Personal', $ids['personalSpace']);
            $wait(static function () use ($state, $url): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'Site 001111'
                );
            }, 'Unloaded Personal tab did not lazily reload on re-selection');
            $select('Work', $ids['workSpace']);
            if ($state->activeTheme() !== null || $state->sidebarWidth !== 340.0) {
                throw new RuntimeException('Unmodified Space inherited theme or lost width');
            }
            $private = $browser->openPrivate();
            if (
                !$private->isPrivate()
                || $private->spaceName() !== 'Private'
                || $private->tabs->items !== []
                || count($private->spaces->items) !== 1
                || count($state->spaces->items) !== 3
                || $private->activeTheme() !== null
                || $private->sidebarWidth !== 260.0
            ) {
                throw new RuntimeException('Private space entered persisted catalog or loaded regular session');
            }
            $defaultHistBefore = count($state->history->search(null, '', 50));
            $workHistBefore = count($state->history->search($ids['work'], '', 50));
            if ($defaultHistBefore < 1 || $workHistBefore < 1) {
                throw new RuntimeException('Real CEF visits did not persist per-profile history');
            }
            $visit($private, 'site-check', 'Site 000000');
            $checkPeek($private, 'Site 000000');
            if (
                $private->historyEntries() !== []
                || count($state->history->search(null, '', 50)) !== $defaultHistBefore
                || count($state->history->search($ids['work'], '', 50)) !== $workHistBefore
            ) {
                throw new RuntimeException('Private visit leaked into persistent browsing history');
            }
            $private->window->close();
            $wait(fn() => $private->window === null, 'Private space close not acknowledged');
        }
        Logger::info('AGC spaces lifecycle ' . $phase . ' passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC spaces lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
