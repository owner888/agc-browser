<?php

declare(strict_types=1);

use AgcBrowser\{BrowserApplication, BrowserProfiles, BrowserState};
use MyPHP\{App, Logger, Menu, PathName, QuitEvent};

// Exercise the browser's request handling, not a Settings list or extension ID.
if (PHP_SAPI === 'cli-server') {
    header('Cache-Control: no-store');
    if (isset($_GET['probe'])) {
        header('Content-Type: text/plain');
        echo 'probe response';
        return;
    }
    echo <<<'HTML'
    <!doctype html><title>Extension fixture waiting</title><script>
    (async () => {
        async function probe(name) {
            try {
                const response = await fetch('/?probe=' + name, { cache: 'no-store' });
                return response.ok && await response.text() === 'probe response' ? 'allowed' : 'invalid';
            } catch {
                return 'blocked';
            }
        }
        // Allow startup time for extension registration; verify the last pass.
        for (let i = 0; i < 5; ++i) {
            await new Promise(resolve => setTimeout(resolve, 500));
            const results = await Promise.all(['control', 'mv2', 'mv3'].map(probe));
            if (i === 4) document.title = 'Extension fixture: ' + results.join(' ');
        }
    })().catch(() => document.title = 'Extension fixture error');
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
    || !in_array($phase, ['extension-baseline', 'extension-mv2', 'extension-mv3', 'extension-policy'], true)
) {
    throw new RuntimeException('Invalid isolated extension fixture');
}
$_SERVER['argv'] = [$argv[0]];
App::setName('AGC Extension Lifecycle Probe');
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
if ($phase === 'extension-baseline' || $phase === 'extension-mv2') {
    $profiles->setRestoreSession(false);
    $work = $profiles->create('Work');
    file_put_contents($root . '/ids.json', json_encode(['work' => $work], JSON_THROW_ON_ERROR));
    $entries = [];
    foreach ([2, 3] as $version) {
        $id = 'mv' . $version;
        $path = $root . '/' . $id;
        if (!mkdir($path, 0700)) {
            throw new RuntimeException('Cannot make synthetic extension directory');
        }
        $name = 'Loopback filter probe ' . $id;
        $manifest = ['name' => $name, 'manifest_version' => $version, 'version' => '1.0'];
        if ($version === 2) {
            $manifest['permissions'] = ['webRequest', 'webRequestBlocking', 'http://127.0.0.1/*'];
            $manifest['background'] = ['scripts' => ['background.js']];
            file_put_contents($path . '/background.js', <<<JS
            chrome.webRequest.onBeforeRequest.addListener(
                details => ({ cancel: details.url === '$url?probe=mv2' }),
                { urls: ['http://127.0.0.1/*'], types: ['xmlhttprequest'] }, ['blocking']
            );
            JS);
        } else {
            $manifest['permissions'] = ['declarativeNetRequest'];
            $manifest['declarative_net_request'] = [
                'rule_resources' => [['id' => 'probe', 'enabled' => true, 'path' => 'rules.json']],
            ];
            file_put_contents($path . '/rules.json', json_encode([[
                'id' => 1,
                'priority' => 1,
                'action' => ['type' => 'block'],
                'condition' => ['urlFilter' => '|' . $url . '?probe=mv3|', 'resourceTypes' => ['xmlhttprequest']],
            ]], JSON_THROW_ON_ERROR));
        }
        file_put_contents($path . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        // Install metadata for Work only. Check the actual request in other contexts too.
        $entries[] = [
            'id' => $id,
            'name' => $name,
            'path' => $path,
            'manifestVersion' => $version,
            'profileId' => $work,
            'shared' => false,
        ];
    }
    $profiles->setExtensions($entries);
} else {
    $work = json_decode((string) file_get_contents($root . '/ids.json'), true, flags: JSON_THROW_ON_ERROR)['work'];
}
// Compatibility phases exercise the raw flag on synthetic packages only.
$paths = match ($phase) {
    'extension-mv2' => [$root . '/mv2'],
    'extension-mv3' => [$root . '/mv3'],
    'extension-policy' => $profiles->activeExtensionPaths(),
    default => [],
};
putenv($paths === [] ? 'MYPHP_CEF_LOAD_EXTENSIONS' : 'MYPHP_CEF_LOAD_EXTENSIONS=' . implode(',', $paths));
$browser = new BrowserApplication($profiles, true);
App::setMenu($browser->menu());
App::onBeforeQuit(static function (QuitEvent $event) use ($browser): void {
    if (!$browser->mayQuit()) {
        $event->cancel();
    }
});
App::whenReady(function () use ($browser, $phase, $url, $work): void {
    try {
        $wait = static function (Closure $done, string $failure): void {
            $deadline = hrtime(true) + 15_000_000_000;
            while (!$done()) {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException($failure);
                }
                App::sleep(0.025);
            }
        };
        $visit = static function (BrowserState $state, string $label) use ($url, $wait, $phase): void {
            $state->openTab($url);
            $result = [];
            $wait(static function () use ($state, &$result): bool {
                return (
                    preg_match(
                        '/^Extension fixture: (allowed|blocked|invalid) (allowed|blocked|invalid) (allowed|blocked|invalid)$/D',
                        $state->tabs->active()['title'] ?? '',
                        $result,
                    ) === 1
                );
            }, 'No fixture response in ' . $label);
            [, $control, $mv2, $mv3] = $result;
            if (
                $control !== 'allowed'
                || $mv2 === 'invalid'
                || $mv3 === 'invalid'
                || $phase !== 'extension-mv2' && $mv2 !== 'allowed'
                || $phase !== 'extension-mv3' && $mv3 !== 'allowed'
                || $phase === 'extension-mv3' && $label === 'Work' && $mv3 !== 'blocked'
                || $phase === 'extension-mv3' && $label === 'Private' && $mv3 !== 'allowed'
                || $phase === 'extension-mv2' && $label === 'Work' && $mv2 !== 'blocked'
            ) {
                throw new RuntimeException('Invalid extension probe control: ' . implode(' ', $result));
            }
            Logger::info("AGC extension request result $label: control=$control MV2=$mv2 MV3=$mv3", 'browser');
        };
        $normal = $browser->openRegular();
        $normal->switchProfile(null);
        $visit($normal, 'Default');
        $normal->switchProfile($work);
        if ($normal->activeProfile() !== $work) {
            throw new RuntimeException('Cannot switch to Work');
        }
        $visit($normal, 'Work');
        $item = App::menu()?->itemById('browser-new-private') ?? throw new RuntimeException('Missing Private menu');
        Menu::clicked($item->uid, $normal->window);
        $private = null;
        $wait(static function () use ($browser, &$private): bool {
            foreach ($browser->windows() as $window) {
                if ($window->isPrivate()) {
                    $private = $window;
                    return true;
                }
            }
            return false;
        }, 'Private menu did not create a private window');
        $visit($private, 'Private');
        // The compatibility matrix is evidence for this fixture, not general store support.
        Logger::info('AGC extension lifecycle ' . $phase . ' passed', 'browser');
        App::quit();
    } catch (Throwable $e) {
        Logger::error('AGC extension lifecycle failed: ' . $e->getMessage(), 'browser');
        App::quit();
    }
});
App::run();
