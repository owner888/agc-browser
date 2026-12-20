<?php

// Explicit packaged synthetic scenario; the product still uses native
// confirmation dialogs. No device, position or notification delivery.
declare(strict_types=1);

use AgcBrowser\BrowserApplication;
use AgcBrowser\BrowserProfiles;
use AgcBrowser\BrowserState;
use MyPHP\App;
use MyPHP\Logger;
use MyPHP\Menu;
use MyPHP\PathName;
use MyPHP\PermissionDecision;
use MyPHP\PermissionRequest;
use MyPHP\QuitEvent;
use MyPHP\SitePermissionState;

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
    || !in_array($phase, ['permission-seed', 'permission-restore'], true)
) {
    throw new RuntimeException('Invalid isolated permission lifecycle fixture arguments');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Permission Lifecycle Probe');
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
        $visit = static function (BrowserState $state, string $path, string $expected) use ($url, $wait): void {
            $state->address = $url . $path;
            $state->navigate();
            $wait(static function () use ($state, $url, $path, $expected): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . $path
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === $expected
                );
            }, 'Unexpected product permission fixture state');
        };
        $stateOf = static function (BrowserState $state, SitePermissionState $expected): void {
            $page = $state->activeView()->page();
            if ($page->sitePermissions($page->url())[PermissionRequest::NOTIFICATIONS] !== $expected) {
                throw new RuntimeException('Unexpected product notification site policy');
            }
        };
        $answer = static function (BrowserState $state, PermissionDecision $decision) use ($url): void {
            // Only this separate test app supplies explicit synthetic choices.
            // Never allow camera, microphone or position in the automated run.
            $state
                ->activeView()
                ->page()
                ->setPermissionHandler(static fn(PermissionRequest $r) => $r->permissions === [
                    PermissionRequest::NOTIFICATIONS,
                ]
                    && rtrim($r->origin, '/') === rtrim($url, '/')
                        ? $decision
                        : PermissionDecision::Deny);
        };
        $normal = $browser->openRegular();
        if (App::menu()?->itemById('site-permissions') === null) {
            throw new RuntimeException('Missing product permission menu');
        }
        if ($phase === 'permission-seed') {
            $work = $profiles->create('Work');
            file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
            $visit($normal, 'blank', 'Permission fixture blank');
            $background = $normal->activeView();
            $backgroundId = $normal->tabs->selection;
            $item = App::menu()->itemById('browser-new-tab');
            Menu::clicked($item->uid, $normal->window);
            $wait(fn() => $normal->draftNewTab && $normal->commandPalette->isVisible, 'Cannot begin another tab');
            $visit($normal, 'blank', 'Permission fixture blank');
            $wait(fn() => $normal->tabs->selection !== $backgroundId, 'Cannot select another tab');
            // Actual BrowserState handler on the now-hidden tab, not replaced.
            $background->page()->loadURL($url . 'notify');
            $wait(fn() => in_array(
                $normal->tabs->items[$backgroundId]['title'],
                ['Notification default', 'Notification denied'],
                true,
            ), 'Hidden tab permission did not dismiss');
            if (
                $background->page()->sitePermissions($background->page()->url())[PermissionRequest::NOTIFICATIONS]
                !== SitePermissionState::Ask
            ) {
                throw new RuntimeException('Hidden tab changed remembered permission');
            }
            Logger::info('AGC hidden tab permission dismissed without changing site policy', 'browser');
            $visit($normal, 'blank', 'Permission fixture blank');
            $answer($normal, PermissionDecision::Allow);
            $visit($normal, 'notify', 'Notification granted');
            $stateOf($normal, SitePermissionState::Allow);
            $normal->switchProfile($work);
            $visit($normal, 'blank', 'Permission fixture blank');
            $stateOf($normal, SitePermissionState::Ask);
            $answer($normal, PermissionDecision::Deny);
            $visit($normal, 'notify', 'Notification denied');
            $stateOf($normal, SitePermissionState::Block);
        } else {
            $work = json_decode(
                (string) file_get_contents($root . '/ids.json'),
                true,
                flags: JSON_THROW_ON_ERROR,
            )['work'];
            $normal->switchProfile(null);
            $visit($normal, 'check', 'Permissions prompt/granted');
            $stateOf($normal, SitePermissionState::Allow);
            $page = $normal->activeView()->page();
            $refused = false;
            try {
                $normal->resetConfirmedSitePermissions('not-selected', $page->url());
            } catch (RuntimeException) {
                $refused = true;
            }
            if (!$refused) {
                throw new RuntimeException('Wrong tab permission reset accepted');
            }
            $normal->resetConfirmedSitePermissions($normal->tabs->selection, $page->url());
            $stateOf($normal, SitePermissionState::Ask);
            $visit($normal, 'check', 'Permissions prompt/prompt');
            $normal->switchProfile($work);
            $visit($normal, 'check', 'Permissions prompt/denied');
            $stateOf($normal, SitePermissionState::Block);
        }
        $private = $browser->openPrivate();
        $visit($private, 'blank', 'Permission fixture blank');
        $stateOf($private, SitePermissionState::Ask);
        $private->window->close();
        $wait(fn() => $private->window === null, 'Private permission fixture did not close');
        Logger::info('AGC permission lifecycle ' . $phase . ' passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC permission lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
