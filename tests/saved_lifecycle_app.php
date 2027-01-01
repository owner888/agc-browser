<?php

// Explicit sealed scratch-app favorites/pinned fixture, no real browsing data.
declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles, BrowserSavedItems, BrowserState};
use MyPHP\{App, Logger, Menu, PathName, QuitEvent};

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
    || !in_array($phase, ['saved-seed', 'saved-restore'], true)
) {
    throw new RuntimeException('Invalid isolated saved destination fixture');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Saved Lifecycle Probe');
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
$profiles->setRestoreSession(false);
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
        $awaitPage = static function (BrowserState $state, string $target) use ($wait): void {
            $wait(static function () use ($state, $target): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $target
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === 'MyPHP navigation fixture'
                );
            }, 'Saved destination page did not load');
        };
        $visit = static function (BrowserState $state, string $target) use ($awaitPage): void {
            $state->address = $target;
            $state->navigate();
            $awaitPage($state, $target);
        };
        $state = $browser->openRegular();
        if ($phase === 'saved-seed') {
            if ($state->tabs->items !== [] || $state->addressFocused) {
                throw new RuntimeException('Empty space starts with phantom tab or edit');
            }
            $personal = $state->spaces->selection;
            $visit($state, $url);
            $first = $state->tabs->selection;
            $wait(
                fn() => ($state->tabs->items[$first]['faviconPng'] ?? null) !== null,
                'First actual icon not delivered',
            );
            $state->pinTab($first, BrowserSavedItems::FAVORITE);
            $favorite = $state->tabs->items[$first]['savedId'];
            if ($favorite === null || $state->visibleTabs() !== [] || $state->saved->get($favorite)->favicon === null) {
                throw new RuntimeException('Favorite did not retain live identity/icon');
            }
            $icon1 = $state->saved->get($favorite)->favicon->bytes;
            $state->openSaved($favorite);
            if ($state->tabs->selection !== $first || count($state->tabs->items) !== 1) {
                throw new RuntimeException('Favorite reopened duplicate live tab');
            }
            $state->openTab();
            if (!$state->draftNewTab || count($state->tabs->items) !== 1) {
                throw new RuntimeException('New draft created placeholder');
            }
            $visit($state, $url . 'favicon-second');
            $second = $state->tabs->selection;
            $wait(
                fn() => ($png = $state->tabs->items[$second]['faviconPng'] ?? null) !== null && $png !== $icon1,
                'Second distinct icon not delivered',
            );
            $command = App::menu()->itemById('browser-address') ?? throw new RuntimeException(
                'Missing Open Command Bar menu',
            );
            Menu::clicked($command->uid, $state->window);
            $wait(
                fn() => (
                    $state->commandPalette->isVisible
                    && $state->commandPalette->shouldNavigateCurrentTab
                    && !$state->draftNewTab
                    && $state->address === $url . 'favicon-second'
                ),
                'Cmd+L did not open prefilled global command bar',
            );
            $state->dismissAddress();
            $newTab = App::menu()->itemById('browser-new-tab') ?? throw new RuntimeException('Missing New Tab menu');
            Menu::clicked($newTab->uid, $state->window);
            $wait(
                fn() => $state->commandPalette->isVisible && $state->draftNewTab,
                'New Tab menu did not open the address panel',
            );
            App::sleep(0.15);
            if (!in_array($first, array_column($state->addressSuggestions(), 'id'), true)) {
                throw new RuntimeException('Live page not suggested');
            }
            $state->chooseAddressSuggestion($first);
            $awaitPage($state, $url);
            if ($state->commandPalette->isVisible || count($state->tabs->items) !== 2) {
                throw new RuntimeException('Choosing palette result did not reuse live page');
            }
            $state->openTab();
            $wait(fn() => $state->commandPalette->isVisible, 'New Tab did not open the Command Palette');
            $state->chooseAddressSuggestion($second);
            $awaitPage($state, $url . 'favicon-second');
            $pin = App::menu()->itemById('browser-pin-tab') ?? throw new RuntimeException('Missing Pin Tab menu');
            Menu::clicked($pin->uid, $state->window);
            $wait(
                fn() => ($state->tabs->items[$second]['savedId'] ?? null) !== null,
                'Cmd+D pin did not reach selected tab',
            );
            $pinned = $state->tabs->items[$second]['savedId'];
            $icon2 = $state->saved->get($pinned)->favicon->bytes;
            $visit($state, $url);
            $wait(
                fn() => ($state->tabs->items[$second]['faviconPng'] ?? null) === $icon1,
                'Navigated live icon did not update',
            );
            if (
                $state->saved->get($pinned)->url !== $url . 'favicon-second'
                || $state->saved->get($pinned)->favicon->bytes !== $icon2
            ) {
                throw new RuntimeException('Pinned original URL/icon changed when live page navigated');
            }
            if (!$state->savedHasLeftHome($pinned)) {
                throw new RuntimeException('Pinned drift not detected');
            }
            $state->resetSavedHome($pinned);
            $awaitPage($state, $url . 'favicon-second');
            if (
                $state->savedHasLeftHome($pinned)
                || $state->tabs->selection !== $second
                || count($state->tabs->items) !== 2
            ) {
                throw new RuntimeException('Pinned home reset failed or duplicated page');
            }
            $state->closeSavedRow($pinned);
            if ($state->savedTag($pinned) !== 'saved:' . $pinned || !isset($state->saved->items[$pinned])) {
                throw new RuntimeException('Hover unload removed destination');
            }
            $state->openSaved($pinned);
            $awaitPage($state, $url . 'favicon-second');
            if ($state->tabs->selection === $second || $state->tabs->active()['savedId'] !== $pinned) {
                throw new RuntimeException('Pinned reopen did not get new live handle');
            }
            $folder = $state->createFolder(null, true, 'Docs');
            $nested = $state->createFolder($folder, null, 'Specs');
            if ($folder === null || $nested === null) {
                throw new RuntimeException('Failed to create nested folders');
            }
            $state->moveSaved($pinned, BrowserSavedItems::PINNED, $nested);
            $work = $profiles->create('Work');
            $state->switchProfile($work);
            $workSpace = $state->spaces->selection;
            $visit($state, $url);
            $state->pinTab($state->tabs->selection, BrowserSavedItems::FAVORITE);
            $workFavorite = $state->tabs->active()['savedId'];
            if (
                count($state->saved->inSpace($workSpace, BrowserSavedItems::FAVORITE)) !== 1
                || $state->saved->get($favorite)->spaceId === $workSpace
            ) {
                throw new RuntimeException('Saved destinations crossed space ownership');
            }
            $state->switchSpace($personal);
            file_put_contents($root . '/ids.json', json_encode([
                'work' => $work,
                'personalSpace' => $personal,
                'workSpace' => $workSpace,
                'favorite' => $favorite,
                'pinned' => $pinned,
                'folder' => $folder,
                'nested' => $nested,
                'workFavorite' => $workFavorite,
                'icon1' => hash('sha256', $icon1),
                'icon2' => hash('sha256', $icon2),
            ], JSON_THROW_ON_ERROR));
            Logger::info(
                'AGC real favorite/pinned identity, nested folders, original URLs and distinct icons verified',
                'browser',
            );
        } else {
            $ids = json_decode((string) file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR);
            $favorite = $ids['favorite'];
            $pinned = $ids['pinned'];
            $folder = $ids['folder'];
            $nested = $ids['nested'];
            if (
                $state->tabs->items !== []
                || count($state->saved->items) !== 5
                || $state->spaces->selection !== $ids['personalSpace']
                || $state->saved->get($nested)->parentId !== $folder
                || $state->saved->get($pinned)->parentId !== $nested
                || hash('sha256', $state->saved->get($favorite)->favicon->bytes) !== $ids['icon1']
                || hash('sha256', $state->saved->get($pinned)->favicon->bytes) !== $ids['icon2']
            ) {
                throw new RuntimeException('Saved destination/folder metadata or icon did not persist');
            }
            $wait(
                fn() => $state->savedIcon($favorite) !== null && $state->savedIcon($pinned) !== null,
                'Saved icons not decoded after restart',
            );
            $state->openSaved($favorite);
            $awaitPage($state, $url);
            $tab = $state->tabs->selection;
            $state->openSaved($favorite);
            if ($state->tabs->selection !== $tab || count($state->tabs->items) !== 1) {
                throw new RuntimeException('Saved favorite duplicated after restart');
            }
            $favoritePage = $state->activeView()->page();
            $visit($state, $url . 'favicon-second');
            if (!$state->savedHasLeftHome($favorite)) {
                throw new RuntimeException('Navigated Favorite did not expose its home reset');
            }
            $state->resetSavedHome($favorite);
            $awaitPage($state, $url);
            if ($state->activeView()?->page() !== $favoritePage || count($state->tabs->items) !== 1) {
                throw new RuntimeException('Favorite reset duplicated the page');
            }
            $state->tabs->selection = 'saved:' . $pinned;
            $state->selectionChanged();
            $awaitPage($state, $url . 'favicon-second');
            $active = $state->tabs->selection;
            $state->moveSaved($pinned, BrowserSavedItems::FAVORITE);
            $state->removeSaved($pinned);
            if (
                isset($state->saved->items[$pinned])
                || ($state->tabs->items[$active]['savedId'] ?? null) !== null
                || count($state->visibleTabs()) !== 1
            ) {
                throw new RuntimeException('Unpin did not preserve ordinary live tab');
            }
            // The same close affordance removes metadata only once a
            // saved page has been unloaded. Exercise both actual handlers.
            $state->pinTab($active, BrowserSavedItems::PINNED, $nested);
            $extra = $state->tabs->items[$active]['savedId'];
            $state->closeSavedRow($extra);
            if (isset($state->tabs->items[$active]) || !isset($state->saved->items[$extra])) {
                throw new RuntimeException('Loaded hover close did not unload');
            }
            $state->openSaved($extra);
            $awaitPage($state, $url . 'favicon-second');
            $liveInsideFolder = $state->tabs->selection;
            $state->removeSaved($folder);
            if (
                isset($state->saved->items[$folder])
                || isset($state->saved->items[$nested])
                || isset($state->saved->items[$extra])
                || isset($state->tabs->items[$liveInsideFolder])
            ) {
                throw new RuntimeException('Deleting folder did not remove subtree and close live CEF tab');
            }
            $state->openSaved($favorite);
            $awaitPage($state, $url);
            $source = $state->activeView()->page();
            $viewingSpace = $state->spaces->create('Shared Favorites', $state->activeProfile());
            $state->switchSpace($viewingSpace);
            $state->openSaved($favorite);
            $awaitPage($state, $url);
            if (
                $state->spaces->selection !== $viewingSpace
                || $state->tabs->selection !== $tab
                || $state->activeView()?->page() !== $source
                || $state->tabs->items[$tab]['spaceId'] !== $ids['personalSpace']
            ) {
                throw new RuntimeException('Opening a shared Favorite changed its page identity or the viewing Space');
            }
            // Inject the native event at Page's listener boundary; the product
            // still opens, loads and selects a real Chromium WebView.
            $emit = new ReflectionMethod($source, 'emit');
            $preview = $url . '?shared-favorite-peek';
            $tabCount = count($state->tabs->items);
            $retiredPeek = null;
            for ($attempt = 1; $attempt <= 2; ++$attempt) {
                $emit->invoke($source, 'newTabRequested', $preview, false, true);
                $wait(
                    fn() => (
                        ($state->peek['view'] ?? null)?->page()->url() === $preview
                        && !$state->peek['loading']
                        && $state->peek['opening'] === null
                    ),
                    "Plain link did not finish opening and loading Peek $attempt",
                );
                $peekView = $state->peek['view'];
                if (
                    $peekView === $retiredPeek
                    || count($state->tabs->items) !== $tabCount
                    || $state->activeView()?->page() !== $source
                ) {
                    throw new RuntimeException(
                        "Peek $attempt reused a closed view, added a tab or replaced the Favorite",
                    );
                }
                $state->dismissPeek();
                if ($state->peek !== null || !$peekView->isDestroyed() || $state->activeView()?->page() !== $source) {
                    throw new RuntimeException("Closing Peek $attempt did not restore the same Favorite");
                }
                $retiredPeek = $peekView;
            }
            $emit->invoke($source, 'newTabRequested', $preview, false, true);
            $wait(
                fn() => (
                    ($state->peek['view'] ?? null)?->page()->url() === $preview
                    && !$state->peek['loading']
                    && $state->peek['opening'] === null
                ),
                'Peek did not settle before testing tab switching',
            );
            $parkedView = $state->peek['view'];
            $retainedUrl = $url . '?peek-retained-navigation';
            $parkedView->page()->loadURL($retainedUrl);
            $wait(
                fn() => $parkedView->page()->url() === $retainedUrl && !$state->peek['loading'],
                'Peek did not finish its in-preview navigation',
            );
            $unexpectedReloads = 0;
            $parkedView->page()->on('didNavigate', static function () use (&$unexpectedReloads): void {
                ++$unexpectedReloads;
            });
            $switchTarget = $url . '?peek-switch-target';
            $state->openTab($switchTarget);
            $awaitPage($state, $switchTarget);
            $switchTab = $state->tabs->selection;
            if ($state->peek !== null || $parkedView->isDestroyed() || !$parkedView->page()->isAudioMuted()) {
                throw new RuntimeException('Switching tabs did not park and mute the same Peek');
            }
            $state->openSaved($favorite);
            if (
                ($state->peek['view'] ?? null) !== $parkedView
                || $state->peek['opening'] !== null
                || $parkedView->page()->url() !== $retainedUrl
                || $parkedView->page()->isAudioMuted()
                || $state->activeView()?->page() !== $source
            ) {
                throw new RuntimeException('Selecting the Favorite did not resume its Peek in place');
            }
            $state->tabs->selection = $switchTab;
            $state->selectionChanged();
            if ($unexpectedReloads !== 0 || $parkedView->isDestroyed()) {
                throw new RuntimeException('Re-selecting the Favorite reloaded the parked document');
            }
            App::memoryPressureChanged(\MyPHP\MemoryPressure::Warning);
            if (!$parkedView->isDestroyed()) {
                throw new RuntimeException('Memory pressure did not release the parked page');
            }
            App::memoryPressureChanged(\MyPHP\MemoryPressure::Normal);
            $state->openSaved($favorite);
            if ($state->peek !== null) {
                throw new RuntimeException('Released Peek was shown again');
            }
            $state->closeTab($switchTab);
            Logger::info('AGC same Peek document resumed and parked page reclaimed on memory pressure', 'browser');
            $foreground = $url . '?shared-favorite-foreground';
            $emit->invoke($source, 'newTabRequested', $foreground, false, false);
            $wait(
                fn() => array_any($state->tabs->items, fn($row) => $row['url'] === $foreground && !$row['loading']),
                'Link from shared Favorite did not finish loading',
            );
            if (
                ($state->tabs->active()['spaceId'] ?? null) !== $viewingSpace
                || $state->activeView()?->page()->url() !== $foreground
            ) {
                throw new RuntimeException('Foreground link loaded but was not selected in the viewing Space');
            }
            $state->openSaved($favorite);
            $background = $url . '?shared-favorite-background';
            $emit->invoke($source, 'newTabRequested', $background, true, false);
            $wait(
                fn() => array_any($state->visibleTabs(), fn($row) => $row['url'] === $background && !$row['loading']),
                'Background link did not finish loading in the viewing Space',
            );
            if ($state->tabs->selection !== $tab || $state->activeView()?->page() !== $source) {
                throw new RuntimeException('Background link changed the selected shared Favorite');
            }
            $originalTitle = $state->tabs->items[$tab]['title'];
            $state->openPeek($preview);
            $wait(
                fn() => ($state->peek['view'] ?? null)?->page()->url() === $preview && !$state->peek['loading'],
                'Peek did not reopen for Expand to Tab',
            );
            $promoted = $url . '?peek-navigated';
            $state->peek['view']->page()->loadURL($promoted);
            $wait(
                fn() => $state->peek['view']->page()->url() === $promoted && !$state->peek['loading'],
                'Peek did not navigate before Expand to Tab',
            );
            $state->expandPeekToTab();
            $awaitPage($state, $promoted);
            if (
                $state->peek !== null
                || $state->tabs->selection === $tab
                || $state->tabs->items[$tab]['title'] !== $originalTitle
            ) {
                throw new RuntimeException(
                    'Expand to Tab did not select the preview URL without changing the Favorite',
                );
            }
            Logger::info('AGC shared Favorite Peek, foreground and background links verified', 'browser');
            $state->switchSpace($ids['workSpace']);
            if (count($state->saved->inSpace($ids['workSpace'], BrowserSavedItems::FAVORITE)) !== 1) {
                throw new RuntimeException('Wrong Work favorites');
            }
            $state->openSaved($ids['workFavorite']);
            $awaitPage($state, $url);
            if ($state->tabs->active()['profileId'] !== $ids['work']) {
                throw new RuntimeException('Saved destination opened in wrong profile');
            }
            Logger::info('AGC saved metadata/icons restored and lazy reopen/Unpin verified', 'browser');
        }
        Logger::info('AGC saved lifecycle ' . $phase . ' passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC saved lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
