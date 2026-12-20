<?php

// Explicit signed scratch-app auth scenario, never real credentials.
declare(strict_types=1);

use AgcBrowser\BrowserApplication;
use AgcBrowser\BrowserProfiles;
use AgcBrowser\BrowserState;
use MyPHP\App;
use MyPHP\AuthRequest;
use MyPHP\AuthResponse;
use MyPHP\Logger;
use MyPHP\Menu;
use MyPHP\PathName;
use MyPHP\QuitEvent;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/bootstrap.php';
$root = realpath($argv[1] ?? '');
$url = $argv[2] ?? '';
if (
    !App::isDev()
    || $root === false
    || basename($root) !== 'data'
    || !preg_match('/^agc-browser-profile-smoke-[a-f0-9]{16}$/D', basename(dirname($root)))
    || !preg_match('~^http://127\.0\.0\.1:[0-9]+/$~D', $url)
    || ($argv[3] ?? '') !== 'auth'
) {
    throw new RuntimeException('Invalid isolated auth fixture');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Auth Lifecycle Probe');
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
App::whenReady(function () use ($browser, $profiles, $root, $url): void {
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
            $wait(static function () use ($state, $url, $path, $title): bool {
                $page = $state->activeView()?->page();
                return (
                    $page !== null
                    && $page->url() === $url . $path
                    && !$page->isLoading()
                    && ($state->tabs->active()['title'] ?? '') === $title
                );
            }, 'Unexpected product authentication fixture state');
        };
        $answer = static function (BrowserState $state, bool $allow) use ($url): void {
            // Test callback supplies only the known loopback fixture user's
            // synthetic credentials. The real app uses NSSecureTextField.
            $state
                ->activeView()
                ->page()
                ->setAuthHandler(static fn(AuthRequest $r) => $allow
                    && !$r->isProxy
                    && $r->scheme === 'basic'
                    && $r->realm === 'MyPHP fixture basic'
                    && rtrim($r->origin, '/') === rtrim($url, '/')
                        ? new AuthResponse('fixture-user', 'fixture-password')
                        : new AuthResponse());
        };
        $normal = $browser->openRegular();
        $work = $profiles->create('Work');
        file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
        $visit($normal, 'blank', 'Auth fixture blank');
        $hidden = $normal->activeView();
        $hiddenId = $normal->tabs->selection;
        $item = App::menu()->itemById('browser-new-tab');
        Menu::clicked($item->uid, $normal->window);
        $wait(fn() => $normal->draftNewTab && $normal->commandPalette->isVisible, 'Cannot start another tab draft');
        $visit($normal, 'blank', 'Auth fixture blank');
        $wait(fn() => $normal->tabs->selection !== $hiddenId, 'Cannot select another tab');
        // Actual unmodified product handler on the background tab: cancel.
        $hidden->page()->loadURL($url . 'basic');
        $wait(
            fn() => ($normal->tabs->items[$hiddenId]['title'] ?? '') === 'Auth required',
            'Hidden tab unexpectedly prompted for credentials',
        );
        Logger::info('AGC hidden tab HTTP authentication canceled without prompt', 'browser');
        $visit($normal, 'blank', 'Auth fixture blank');
        $answer($normal, true);
        $visit($normal, 'basic', 'Auth granted');
        $oldTab = $normal->tabs->selection;
        Menu::clicked($item->uid, $normal->window);
        $wait(fn() => $normal->draftNewTab && $normal->commandPalette->isVisible, 'Cannot begin same-context tab');
        $visit($normal, 'basic', 'Auth granted');
        if ($normal->tabs->selection === $oldTab) {
            throw new RuntimeException('Submitted URL did not create a new tab');
        } // native session cache, no app credentials
        $normal->switchProfile($work);
        $visit($normal, 'blank', 'Auth fixture blank');
        $answer($normal, false);
        $visit($normal, 'basic', 'Auth required');
        $answer($normal, true);
        $visit($normal, 'basic', 'Auth granted');
        $private = $browser->openPrivate();
        $visit($private, 'blank', 'Auth fixture blank');
        $answer($private, false);
        $visit($private, 'basic', 'Auth required');
        $private->window->close();
        $wait(fn() => $private->window === null, 'Private auth window did not close');
        Logger::info('AGC auth lifecycle auth passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC auth lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
