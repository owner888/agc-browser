<?php

declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserBundledBlocker, BrowserProfiles, BrowserState};
use MyPHP\{App, Logger, PathName, QuitEvent};
use MyPHP\Plugins\Chromium\{Profile, Runtime};

if (PHP_SAPI === 'cli-server') {
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_URI'] === '/ad-scroll.js') {
        header('Content-Type: application/javascript');
        echo 'window.fixtureAdScript = true;';
        return;
    }
    echo <<<'HTML'
    <!doctype html><title>Cosmetic probe</title><div class="ad--300">Advert</div>
    <div class="aff-content-col">Promoted</div><div id="control">Control</div>
    <script>
    const request = document.createElement('script');
    request.src = `http://ads.localhost:${location.port}/ad-scroll.js`;
    document.head.append(request);
    setTimeout(() => {
        const ads = [...document.querySelectorAll('.ad--300, .aff-content-col')];
        const ad = ads.some(element => getComputedStyle(element).display === 'none') ? 'none' : 'block';
        const control = getComputedStyle(document.querySelector('#control')).display;
        document.title = `Probe ${ad} ${control} ${window.fixtureAdScript ? 'allowed' : 'blocked'}`;
    }, 3000);
    </script>
    HTML;
    return;
}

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
    || !in_array($phase, ['native-extensions', 'native-store', 'native-product', 'native-restart'], true)
) {
    throw new RuntimeException('Invalid isolated native extension fixture');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Native Extensions Probe');
foreach ([PathName::UserData, PathName::Cache, PathName::Logs] as $name) {
    $dir = $root . '/' . $name->value;
    if (!is_dir($dir) && !mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot make isolated fixture directory');
    }
    App::setPath($name, $dir);
}
Logger::console(true);
Logger::setLevel(Logger::INFO);
$profiles = BrowserProfiles::open(App::path(PathName::UserData) . '/profiles.store');
$profiles->setRestoreSession(false);
$work = $phase === 'native-restart'
    ? json_decode(file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR)['work']
    : $profiles->create('Work');
file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
$product = in_array($phase, ['native-product', 'native-restart'], true);
$browser = new BrowserApplication($profiles, true, $product ? BrowserBundledBlocker::fromBundle() : null);
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void {
    if (!$browser->mayQuit()) {
        $event->cancel();
    }
});
App::whenReady(static function () use ($browser, $work, $url, $phase): void {
    try {
        $wait = static function (Closure $ready, string $error): void {
            $end = hrtime(true) + 15_000_000_000;
            while (!$ready()) {
                if (hrtime(true) >= $end) {
                    throw new RuntimeException($error);
                }
                App::sleep(0.025);
            }
        };
        $expectRules = static function (BrowserState $state, string $label) use ($url, $wait): string {
            $state->openTab(str_replace('127.0.0.1', 'probe.localhost', $url));
            $wait(
                fn() => preg_match('/^Probe \w+ \w+ \w+$/D', $state->tabs->active()['title'] ?? '') === 1,
                'No fixture result in ' . $label,
            );
            $actual = $state->tabs->active()['title'];
            Logger::info($label . ': ' . $actual, 'browser');
            return $actual;
        };
        if (!Runtime::webStoreSupported()) {
            throw new RuntimeException('Native Web Store capability is missing');
        }
        $state = $browser->openRegular();
        if (
            Runtime::webStoreItems() !== []
            || Runtime::manageWebStoreItem(null, 'fkgkibajhfbepljeaefdnfnegdcjomkh', 'remove')
        ) {
            throw new RuntimeException('Unexpected store inventory or mutable built-in extension');
        }
        if (in_array($phase, ['native-product', 'native-restart'], true)) {
            $state->switchProfile(null);
            $blocked = 'Probe none block blocked';
            $allowed = 'Probe block block allowed';
            if ($expectRules($state, 'Default ' . $phase) !== $blocked) {
                throw new RuntimeException('First product navigation was not protected');
            }
            if (
                Runtime::webStoreItems() !== []
                || Runtime::manageWebStoreItem(null, 'fkgkibajhfbepljeaefdnfnegdcjomkh', 'disable')
            ) {
                throw new RuntimeException('Store management reached the component');
            }
            if ($phase === 'native-product') {
                $state->setAdBlockerEnabled(false);
                if ($expectRules($state, 'Disabled') !== $allowed) {
                    throw new RuntimeException('Global pause was not applied');
                }
                $state->setAdBlockerEnabled(true);
                $state->setHostBlockingAds('probe.localhost', false);
                if ($expectRules($state, 'Site paused') !== $allowed) {
                    throw new RuntimeException('Site pause was not applied');
                }
                $state->setHostBlockingAds('probe.localhost', true);
                if ($expectRules($state, 'Site resumed') !== $blocked) {
                    throw new RuntimeException('Site protection did not resume');
                }
            }
            $state->switchProfile($work);
            if ($expectRules($state, 'Work ' . $phase) !== $blocked || Runtime::webStoreItems($work) !== []) {
                throw new RuntimeException('Named product navigation did not use its own engine');
            }
            $private = $browser->openPrivate();
            if ($private->canInstallWebStoreExtension() || $expectRules($private, 'Private isolated') !== $allowed) {
                throw new RuntimeException('Regular component leaked to Private');
            }
            Logger::info('AGC native extensions lifecycle ' . $phase . ' passed', 'browser');
            App::quit();
            return;
        }
        if ($phase === 'native-store') {
            Profile::prepare($work);
            $id = 'ddkjiahejlhfcafbddmgiahcphecmpfh';
            $listing = 'https://chromewebstore.google.com/detail/ublock-origin-lite/' . $id;
            $state->openTab($listing);
            $wait(
                fn() => $state->canInstallWebStoreExtension() && !$state->activeView()->page()->isLoading(),
                'Store listing did not finish loading',
            );
            $result = 'pending';
            $page = $state->activeView()->page();
            if ($page->installWebStoreExtension(str_repeat('a', 32), static fn() => null)) {
                throw new RuntimeException('Store accepted an ID different from its active listing');
            }
            if (!$page->installWebStoreExtension($id, static function (?bool $outcome) use (&$result): void {
                $result = $outcome;
            })) {
                throw new RuntimeException('Native store did not accept its active item');
            }
            // Never answer the real install dialog in automation. Closing the
            // isolated source tab must leave the profile without this package.
            App::sleep(5);
            if ($result !== 'pending') {
                throw new RuntimeException(
                    $result === true
                        ? 'Store installed the extension without user consent'
                        : 'Store request finished before the user could act',
                );
            }
            Logger::info('Native public Store request pending explicit consent before closing tab', 'browser');
            $state->closeTab($state->tabs->selection);
            Logger::info('AGC native extensions lifecycle native-store passed', 'browser');
            App::quit();
            return;
        }
        $sync = static function (?string $profile, bool $enabled = true, array $hosts = []) use ($wait): void {
            $token = bin2hex(random_bytes(16));
            $start = hrtime(true);
            $wait(static function () use ($profile, $token, $enabled, $hosts): bool {
                $status = Runtime::bundledBlockerPolicy($profile, $token, $enabled, $hosts);
                if ($status === false) {
                    throw new RuntimeException('Rejected component or policy');
                }
                return $status === true;
            }, 'No acknowledgement from uBO');
            Logger::info('uBO policy applied in ' . round((hrtime(true) - $start) / 1e6) . 'ms', 'browser');
        };
        if (!Runtime::loadBundledBlocker()) {
            throw new RuntimeException('Signed bundled component did not activate in Default');
        }
        $sync(null);
        $defaultFirst = $expectRules($state, 'Default first navigation');
        $sync(null, true, ['probe.localhost']);
        $paused = $expectRules($state, 'Default paused');
        $sync(null);
        $defaultWarm = $expectRules($state, 'Default resumed');
        // An ordinary page must not be able to start a native install, even with a real store ID.
        $id = 'ddkjiahejlhfcafbddmgiahcphecmpfh';
        if ($state->activeView()->page()->installWebStoreExtension($id, static fn() => null)) {
            throw new RuntimeException('Native store accepted a non-store page');
        }
        Logger::info('Native Web Store refused an unrelated page', 'browser');
        $state->switchProfile($work);
        $workCSS = $expectRules($state, 'Work before load');
        if (!Runtime::loadBundledBlocker($work)) {
            throw new RuntimeException('Signed bundled component did not activate in Work');
        }
        $sync($work);
        $workLoadedCSS = $expectRules($state, 'Work after load');
        if (
            [$defaultFirst, $paused, $defaultWarm, $workCSS, $workLoadedCSS] !== [
                'Probe none block blocked',
                'Probe block block allowed',
                'Probe none block blocked',
                'Probe block block allowed',
                'Probe none block blocked',
            ]
        ) {
            throw new RuntimeException('Stock uBlock network/cosmetic rules did not match the isolated fixture matrix');
        }
        Logger::info('AGC native extensions lifecycle native-extensions passed', 'browser');
    } catch (Throwable $e) {
        Logger::error('AGC native extensions lifecycle failed: ' . $e->getMessage(), 'browser');
    }
    App::quit();
});
App::run();
