<?php

// Only the explicit isolated lifecycle runner packages this test entry.
declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles, BrowserState};
use MyPHP\{App, Logger, Menu, PathName, QuitEvent};
use MyPHP\Plugins\Chromium\{Profile, Runtime};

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
    || !in_array($phase, ['private-in-session', 'private-restart'], true)
) {
    throw new RuntimeException('Invalid isolated private lifecycle fixture arguments');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Private Lifecycle Probe');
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
        $runtime = Runtime::current();
        $wait = static function (Closure $done, string|Closure $failure): void {
            $deadline = microtime(true) + 15;
            while (!$done()) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException($failure instanceof Closure ? $failure() : $failure);
                }
                App::sleep(0.025);
            }
        };
        $click = static function (string $id, BrowserState $state): void {
            $item = App::menu()?->itemById($id) ?? throw new RuntimeException('Missing menu fixture ' . $id);
            Menu::clicked($item->uid, $state->window); // the real product menu handler, not a physical click
        };
        $visit = static function (BrowserState $state, string $path, string $expected) use ($url, $wait): void {
            $state->address = $url . $path;
            $state->navigate();
            App::sleep(0.05);
            $wait(
                static function () use ($state, $url, $expected): bool {
                    $page = $state->activeView()?->page();
                    return (
                        $page !== null
                        && $page->url() === $url . 'site-check'
                        && !$page->isLoading()
                        && ($state->tabs->active()['title'] ?? '') === $expected
                    );
                },
                static function () use ($state, $path, $expected, $url): string {
                    $page = $state->activeView()?->page();
                    $title = $state->tabs->active()['title'] ?? '';
                    return sprintf(
                        'Timed out visiting %s: expected %s, result=%s, at-check=%d, loading=%d',
                        $path,
                        $expected,
                        preg_match('/^Site [01]{6}$/D', $title) ? $title : 'unavailable',
                        $page?->url() === $url . 'site-check',
                        $page?->isLoading() ?? false,
                    );
                },
            );
            Logger::info(
                'AGC '
                . ($state->isPrivate() ? 'Private' : $state->profiles->name($state->activeProfile()))
                . ': '
                . $expected,
                'browser',
            );
        };
        $newPrivate = static function (BrowserState $source) use ($browser, $click, $wait): BrowserState {
            $old = $browser->windows();
            $click('browser-new-private', $source);
            $wait(fn() => count($browser->windows()) === (count($old) + 1), 'Private menu did not open a new window');
            foreach ($browser->windows() as $state) {
                if (
                    !in_array($state, $old, true)
                    && $state->isPrivate()
                    && $browser->active($state->window) === $state
                ) {
                    return $state;
                }
            }
            throw new RuntimeException('Private window owner not registered');
        };
        $normal = $browser->openRegular();
        if ($phase === 'private-in-session') {
            $work = $profiles->create('Work');
            file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
            $visit($normal, 'storage-seed', 'Site 001111');
            $normal->switchProfile($work);
            $visit($normal, 'local-seed', 'Site 001000');
            $normal->switchProfile(null);
            $baseline = $runtime->liveRuntimeHandlers();
            $a = $newPrivate($normal);
            if (
                count($a->profileMenu()) !== 1
                || !$a->profileMenu()[0]->disabled
                || $a->tabs->items !== []
                || $a->spaceName() !== 'Private'
                || $a->profiles->items !== []
            ) {
                throw new RuntimeException('Private window exposes persistent profile state');
            }
            $visit($a, 'site-check', 'Site 000000');
            $visit($a, 'site-seed', 'Site 111111');

            // Exercise the singleton while both kinds of browser window are open.
            $click('browser-settings', $normal);
            $settings = $browser->settings();
            $wait(fn() => $settings->window?->isVisible() === true, 'Settings window did not open');
            $panel = $settings->window;
            $panel->minimize();
            $wait(fn() => $panel->isMinimized(), 'Settings did not minimize');
            $normal->window->focus();
            $click('browser-settings', $normal);
            $wait(fn() => $panel->isVisible() && !$panel->isMinimized(), 'Settings did not return from the Dock');
            if (
                $settings->window !== $panel
                || $settings->target() !== $normal
                || $normal->settingsPresented
                || $a->settingsPresented
            ) {
                throw new RuntimeException('Repeated Settings lost its owner or presented a second surface');
            }
            if (App::isActive() || getenv('AGC_TEST_SETTINGS_FOCUS') === '1') {
                $wait(
                    fn() => App::isActive() && $panel->isFocused() && MyPHP\Window::focused() === $panel,
                    'Settings did not become the key window',
                );
                Logger::info('AGC Settings key window verified', 'browser');
            } else {
                Logger::info('AGC Settings restored; app inactive, keyboard focus unverified', 'browser');
            }
            $panel->close();
            $wait(fn() => $settings->window === null, 'Settings singleton kept its closed window');
            $workItem = $normal->profileMenu()[1]; // an earlier regular submenu cannot act from private window
            ($workItem->click)($workItem, $a->window);
            App::sleep(0.05);
            if ($normal->activeProfile() !== null) {
                throw new RuntimeException('Stale persistent profile menu crossed private window ownership');
            }
            ($workItem->click)($workItem, $normal->window);
            $wait(fn() => $normal->activeProfile() === $work, 'Regular profile menu stopped routing');
            $normal->switchProfile(null);
            $b = $newPrivate($a);
            $visit($b, 'site-check', 'Site 000000');
            $visit($b, 'local-seed', 'Site 001000');
            $countNormal = count($normal->tabs->items);
            $countB = count($b->tabs->items);
            $click('browser-new-tab', $a);
            $wait(
                fn() => $a->draftNewTab && $a->commandPalette->isVisible,
                'Private New Tab command routed to wrong window',
            );
            if (
                count($normal->tabs->items) !== $countNormal
                || count($b->tabs->items) !== $countB
                || count($a->tabs->items) !== 1
            ) {
                throw new RuntimeException('Private draft changed tab rows');
            }
            $owner = $a->tabs->selection;
            $page = WeakReference::create($a->activeView() ?? throw new RuntimeException('Missing private page'));
            $click('browser-close-tab', $a);
            $wait(fn() => !$a->commandPalette->isVisible, 'Close Tab did not cancel the new-tab draft');
            if (
                $a->draftNewTab
                || $a->tabs->selection !== $owner
                || $page->get() === null
                || $a->activeView() !== $page->get()
            ) {
                throw new RuntimeException('Cancelling a draft removed its private page');
            }
            $click('browser-new-tab', $a);
            $wait(fn() => $a->draftNewTab && $a->commandPalette->isVisible, 'Draft did not reopen');
            $visit($a, 'site-check', 'Site 111111');
            if (count($a->tabs->items) !== 2) {
                throw new RuntimeException('Submitted private URL did not create its own tab');
            }
            $a->dismissAddress();
            $b->dismissAddress();
            $click('browser-address', $a);
            $wait(fn() => $a->commandPalette->isVisible, 'Address command did not reach private owner');
            if ($b->commandPalette->isVisible) {
                throw new RuntimeException('Address command leaked into other private window');
            }
            $click('browser-close-tab', $a);
            $wait(fn() => count($a->tabs->items) === 1, 'Close Tab routed incorrectly');
            $a->window->close();
            $wait(
                fn() => $a->window === null && $runtime->privateProfileCount() === 1,
                'Private window A did not acknowledge close',
            );
            if ($a->tabs->items !== [] || $a->address !== '') {
                throw new RuntimeException('Private closed state retained browsing data');
            }
            $visit($b, 'site-check', 'Site 001000');
            $visit($normal, 'site-check', 'Site 001111');
            $c = $newPrivate($normal);
            $visit($c, 'site-check', 'Site 000000');
            $b->window->close();
            $c->window->close();
            $wait(
                fn() => (
                    $runtime->privateProfileCount() === 0
                    && count($browser->windows()) === 1
                    && $runtime->liveRuntimeHandlers() === $baseline
                ),
                'Private teardown while normal window stays open did not release all private handlers',
            );
            $normal->switchProfile($work);
            $visit($normal, 'site-check', 'Site 001000');
            // Close the only regular window while a private one remains, then
            // open a regular window through the real New Window menu.
            $d = $newPrivate($normal);
            $visit($d, 'site-check', 'Site 000000');
            $normal->window->close();
            $wait(
                fn() => $normal->window === null && count($browser->windows()) === 1,
                'Regular close affected private window',
            );
            if ($runtime->privateProfileCount() !== 1) {
                throw new RuntimeException('Private context was disposed by regular window close');
            }
            $click('browser-new-window', $d);
            $wait(fn() => count($browser->windows()) === 2, 'Regular window did not reopen');
            $regular = array_values(array_filter(
                $browser->windows(),
                fn(BrowserState $s) => !$s->isPrivate(),
            ))[0] ?? throw new RuntimeException('Missing reopened regular window');
            $regular->switchProfile(null);
            $visit($regular, 'site-check', 'Site 001111');
            $d->window->close();
            $wait(fn() => $runtime->privateProfileCount() === 0, 'Last private context not released');
            Logger::info('AGC private lifecycle menu ownership and independent close verified', 'browser');
        } else {
            $work = json_decode(
                (string) file_get_contents($root . '/ids.json'),
                true,
                flags: JSON_THROW_ON_ERROR,
            )['work'];
            if (count($profiles->items) !== 1 || $profiles->name($work) !== 'Work') {
                throw new RuntimeException('Private state entered persistent catalog');
            }
            $normal->switchProfile(null);
            $visit($normal, 'site-check', 'Site 001111');
            $normal->switchProfile($work);
            $visit($normal, 'site-check', 'Site 001000');
            $fresh = $newPrivate($normal);
            $visit($fresh, 'site-check', 'Site 000000');

            // App::quit itself closes both windows and releases the context.
        }
        Logger::info('AGC private lifecycle ' . $phase . ' passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC private lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
