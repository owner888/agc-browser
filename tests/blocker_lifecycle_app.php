<?php

declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles, BrowserState};
use MyPHP\{App, Logger, Menu, PathName, QuitEvent};

if (PHP_SAPI === 'cli-server') {
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_URI'] === '/asset') {
        header('Access-Control-Allow-Origin: *');
        echo 'asset';
        return;
    }
    echo <<<'HTML'
    <!doctype html><title>Blocker waiting</title><div class="promo">An ad</div>
    <script>
    (async () => {
        const load = Number(sessionStorage.getItem('load') || 0) + 1;
        sessionStorage.setItem('load', load);
        async function resource(host) {
            try {
                const res = await fetch(`http://${host}:${location.port}/asset`);
                return res.ok && await res.text() === 'asset' ? 'ok' : 'bad';
            } catch { return 'blocked'; }
        }
        const results = await Promise.all(['ads.localhost', 'kept.ads.localhost', 'scoped.localhost', 'clean.localhost'].map(resource));
        // Cosmetic CSS is applied by the app on the native load-finished callback.
        setTimeout(() => {
            const css = getComputedStyle(document.querySelector('.promo')).display === 'none' ? 'hidden' : 'visible';
            document.title = `Blocker ${load}: ${results.join(' ')} ${css}`;
        }, 900);
    })().catch(() => document.title = 'Blocker error');
    </script>
    HTML;
    return;
}

require __DIR__ . '/boot.php';
require __DIR__ . '/src/bootstrap.php';
$root = realpath($argv[1] ?? '');
$phase = $argv[3] ?? '';
if (
    !App::isDev()
    || $root === false
    || basename($root) !== 'data'
    || !preg_match('/^agc-browser-profile-smoke-[a-f0-9]{16}$/D', basename(dirname($root)))
    || !preg_match('~^http://127\.0\.0\.1:([0-9]+)/$~D', $argv[2] ?? '', $matched)
    || !in_array($phase, ['blocker-seed', 'blocker-restart'], true)
) {
    throw new RuntimeException('Invalid isolated content blocker fixture');
}
$port = $matched[1];
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Blocker Lifecycle Probe');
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
if ($phase === 'blocker-seed') {
    $profiles->setRestoreSession(false);
    $profiles->setEnabledFilterLists(['easylist', 'easyprivacy']);
    $work = $profiles->create('Work');
    file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
    $cache = App::path(PathName::UserData) . '/FilterLists';
    if (!mkdir($cache, 0700)) {
        throw new RuntimeException('Cannot make filter fixture cache');
    }
    file_put_contents($cache . '/easylist.txt', "||ads.localhost^\n||scoped.localhost^\$third-party\n##.promo\n");
    file_put_contents($cache . '/easyprivacy.txt', "@@||kept.ads.localhost^\n");
} else {
    $work = json_decode((string) file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR)['work'];
}
$browser = new BrowserApplication($profiles, true);
App::setMenu($browser->menu());
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void {
    if (!$browser->mayQuit()) {
        $event->cancel();
    }
});
App::whenReady(static function () use ($browser, $phase, $port, $work): void {
    try {
        $wait = static function (Closure $condition, string $failure): void {
            $deadline = hrtime(true) + 15_000_000_000;
            while (!$condition()) {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException($failure);
                }
                App::sleep(0.02);
            }
        };
        $expect = static function (BrowserState $state, int $load, bool $blocked) use ($wait): void {
            $expected = 'Blocker ' . $load . ': ' . ($blocked ? 'blocked ok ok ok hidden' : 'ok ok ok ok visible');
            $wait(
                fn() => preg_match('/^Blocker ' . $load . ':/D', $state->tabs->active()['title'] ?? '') === 1,
                'Probe did not finish load ' . $load,
            );
            $actual = $state->tabs->active()['title'] ?? '';
            if ($actual !== $expected) {
                throw new RuntimeException("Expected '$expected', got '$actual'");
            }
            Logger::info($actual, 'browser');
        };
        $visit = static function (BrowserState $state, string $host) use ($port): void {
            $state->openTab("http://$host:$port/");
        };
        $click = static function (BrowserState $state, string $id): void {
            $item = App::menu()?->itemById($id) ?? throw new RuntimeException('Missing fixture menu ' . $id);
            Menu::clicked($item->uid, $state->window);
        };
        $normal = $browser->openRegular();
        $normal->switchProfile(null);
        if ($normal->filterLists->ruleCount() !== 3) {
            throw new RuntimeException('Cached subscription rule count is not 3');
        }
        $visit($normal, 'site.localhost');
        if ($phase === 'blocker-seed') {
            $expect($normal, 1, true);
            $normal->switchProfile($work);
            $visit($normal, 'site.localhost');
            $expect($normal, 1, true);
            $click($normal, 'browser-reload-no-blocker');
            $expect($normal, 2, false);
            $click($normal, 'browser-new-private');
            $private = null;
            $wait(static function () use ($browser, &$private): bool {
                foreach ($browser->windows() as $state) {
                    if ($state->isPrivate()) {
                        $private = $state;
                        return true;
                    }
                }
                return false;
            }, 'Private fixture window not created');
            $visit($private, 'site.localhost');
            $expect($private, 1, true);
            $private->window->close();
            $normal->reloadIgnoringCache();
            $expect($normal, 3, false); // opening Private did not clobber regular settings
            $normal->setHostBlockingAds('site.localhost', true); // the Site Settings toggle's handler
            $expect($normal, 4, true);
            $normal->toggleFilterList('easylist', false);
            $normal->reloadIgnoringCache();
            $expect($normal, 5, false);
            $normal->toggleFilterList('easylist', true);
            $normal->reloadIgnoringCache();
            $expect($normal, 6, true);
            $normal->setHostBlockingAds('site.localhost', false);
            $expect($normal, 7, false);
        } else {
            $expect($normal, 1, false);
            $visit($normal, 'other.localhost');
            $expect($normal, 1, true);
        }
        Logger::info('AGC blocker lifecycle ' . $phase . ' passed', 'browser');
    } catch (Throwable $e) {
        Logger::error('AGC blocker lifecycle failed: ' . $e->getMessage(), 'browser');
    }
    App::quit();
});
App::run();
