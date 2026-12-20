<?php

// Packaged only by profile_lifecycle_smoke.php in an isolated scratch project.
declare(strict_types=1);

use AgcBrowser\BrowserProfiles;
use AgcBrowser\BrowserState;
use MyPHP\App;
use MyPHP\CloseEvent;
use MyPHP\Logger;
use MyPHP\Menu;
use MyPHP\MenuItem;
use MyPHP\PathName;
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\QuitEvent;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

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
    || !in_array($phase, ['seed-reset', 'verify-reset-delete', 'verify-delete'], true)
) {
    throw new RuntimeException('Invalid isolated lifecycle fixture arguments');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Profile Lifecycle Probe');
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
$state = new BrowserState($profiles);
App::setMenu(new Menu([
    new MenuItem(role: 'appMenu'),
    new MenuItem('Profiles', submenu: $state->profileMenu(), onOpen: fn(MenuItem $item) => $item->setSubmenu(
        $state->profileMenu(),
    )),
]));
App::onBeforeQuit(static function (QuitEvent $event) use ($state): void {
    if (!$state->mayCloseDownloads()) {
        $event->cancel();
    }
});

App::whenReady(function () use ($state, $profiles, $phase, $root, $url): void {
    try {
        $state->openTab();
        $state->window = new Window(new WindowOptions(
            title: 'AGC Profile Lifecycle Probe',
            width: 1120,
            height: 760,
            content: Content::file(__DIR__ . '/view.php', $state),
        ));
        $state->window->on('close', static function (CloseEvent $event) use ($state): void {
            if (!$state->mayCloseDownloads()) {
                $event->cancel();
            }
        });
        if ($phase === 'seed-reset') {
            $work = $profiles->create('Work');
            $personal = $profiles->create('Personal');
            file_put_contents($root . '/ids.json', json_encode([
                'work' => $work,
                'personal' => $personal,
            ], JSON_THROW_ON_ERROR));
        } else {
            $ids = json_decode((string) file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR);
            $work = $ids['work'];
            $personal = $ids['personal'];
            if ($profiles->name($work) !== 'Work' || $profiles->name($personal) !== 'Personal') {
                throw new RuntimeException('Catalog changed before disk acknowledgement');
            }
            $result = $state->consumeNamedProfileResetResult();
            if (
                $result === null
                || !$result->completed
                || $result->id !== $work
                || $result->deleteIdentity !== ($phase === 'verify-delete')
                || Profile::namedResetResult() !== null
            ) {
                throw new RuntimeException('Unexpected named profile result');
            }
            $reopened = BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store');
            if (
                $reopened->name($personal) !== 'Personal'
                || isset($reopened->items[$work]) !== ($phase === 'verify-reset-delete')
            ) {
                throw new RuntimeException('Catalog did not persist only the intended change');
            }
            Logger::info('AGC catalog acknowledgement persisted; other identity kept', 'browser');
        }
        $visit = function (?string $id, string $path, string $expected) use ($state, $url): void {
            $state->switchProfile($id);
            if ($state->activeProfile() !== $id) {
                throw new RuntimeException('Profile selection failed');
            }
            $state->address = $url . $path;
            $state->navigate();
            $deadline = microtime(true) + 15;
            do {
                App::sleep(0.05);
                $page = $state->activeView()?->page();
                $title = $state->tabs->active()['title'] ?? '';
                if (
                    $page !== null
                    && $page->url() === $url . 'site-check'
                    && !$page->isLoading()
                    && $title === $expected
                ) {
                    Logger::info('AGC ' . $state->profiles->name($id) . ': ' . $title, 'browser');
                    return;
                }
            } while (microtime(true) < $deadline);
            throw new RuntimeException('Unexpected fixture state for ' . $state->profiles->name($id) . ': ' . $title);
        };
        if ($phase === 'seed-reset') {
            $visit(null, 'storage-seed', 'Site 001111');
            $visit($work, 'storage-seed', 'Site 001111');
            $visit($personal, 'local-seed', 'Site 001000');
            Profile::resetNamedOnQuit($work);
            $state->cancelProfileReset();
            if (Profile::resetPending()) {
                throw new RuntimeException('Cancellation failed');
            }
            Logger::info('AGC profile lifecycle seed-reset passed', 'browser');
            $state->requestNamedProfileAction($work, false);
        } elseif ($phase === 'verify-reset-delete') {
            $visit(null, 'site-check', 'Site 001111');
            $visit($work, 'site-check', 'Site 000000');
            $visit($personal, 'site-check', 'Site 001000');
            $visit($work, 'local-seed', 'Site 001000');
            $blocked = false;
            try {
                $state->requestNamedProfileAction($work, true);
            } catch (RuntimeException) {
                $blocked = true;
            }
            if (!$blocked) {
                throw new RuntimeException('Profile delete accepted while a space uses it');
            }
            foreach ($state->spaces->items as $space) {
                if ($space->profileId === $work) {
                    $state->removeConfirmedSpace($space->spaceId);
                }
            }
            Logger::info('AGC profile lifecycle verify-reset-delete passed', 'browser');
            $state->requestNamedProfileAction($work, true);
        } else {
            $visit(null, 'site-check', 'Site 001111');
            $visit($personal, 'site-check', 'Site 001000');
            Logger::info('AGC profile lifecycle verify-delete passed', 'browser');
            App::quit();
        }
    } catch (Throwable $e) {
        Logger::error('AGC profile lifecycle failed: ' . $e->getMessage(), 'browser');
        if (Profile::resetPending()) {
            Profile::cancelResetOnQuit();
        }
        App::quit();
    }
});
App::run();
