<?php

declare(strict_types=1);

// Four distinct simulator hosts and one disposable catalog. Never send fixture cookies over the network.
// Only the host window/surface is headless. The phone loop, BrowserState, SQLite,
// native WebViews, IPC boundary and document events are the production paths.
use AgcBrowser\{BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, RunLoop, Window};
use MyPHP\Platform\PhoneHost;

if (!App::isIOS() || getenv('AGC_TEST_IPAD_HTTPS') !== '1') {
    throw new RuntimeException('Requires the iOS simulator WebKit test host.');
}
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../ipad/WebKitPreview.php';

$window = new ReflectionClass(Window::class)->newInstanceWithoutConstructor();
foreach ([
    'id' => 1,
    'native' => new ReflectionClass(MyPHP\Platform\iOS\Window::class)->newInstanceWithoutConstructor(),
    'runtime' => new ReflectionClass(MyPHP\UI\Runtime::class)->newInstanceWithoutConstructor(),
] as $field => $value) {
    new ReflectionProperty($window, $field)->setValue($window, $value);
}
App::whenReady(static function () use ($window): void {
    $preview = new WebKitPreview(online: true);
    $preview->prepare();
    $id = getenv('AGC_TEST_STORAGE');
    $phase = getenv('MYPHP_TEST_STORE_PHASE');
    if (
        !is_string($id)
        || !preg_match('/^[a-f0-9]{32}$/D', $id)
        || !in_array($phase, ['seed', 'restart', 'empty', 'recover'], true)
    ) {
        throw new RuntimeException('Use a fresh simulator test ID and seed, restart, empty, recover in order');
    }
    $dir = sys_get_temp_dir() . '/agc-storage-' . $id;
    if ($phase === 'seed' && !mkdir($dir, 0700)) {
        throw new RuntimeException('New fixture directory required');
    }
    $check = static function (bool $ok, string $label): void {
        if (!$ok) {
            throw new RuntimeException($label);
        }
    };
    $s = new BrowserState(BrowserProfiles::iPad($dir), preview: $preview);
    $s->claimWindowRecord();
    $s->window = $window;
    $visit = static function (BrowserState $state) use ($check) {
        if ($state->tabs->items === []) {
            $state->openTab();
        }
        $page = $state->activeView()->page();
        RunLoop::await(static fn() => $page->url() === 'about:blank' && !$page->isLoading(), 5);
        $state->address = 'example.com';
        $state->navigate();
        RunLoop::await(static fn() => $page->url() === 'https://example.com/' && !$page->isLoading(), 10);
        $check($page->eval('!window.myphp && !window.webkit?.messageHandlers?.myphp') === true, 'isolated page');
        return $page;
    };
    $cookie = static function ($view): int {
        $ffi = FFI::cdef('int fixture_storage(int page_id);');
        if ($ffi->fixture_storage($view->native()->page->id) !== 0) {
            throw new RuntimeException('invalid fixture view');
        }
        RunLoop::await(static fn() => $ffi->fixture_storage(0) > 0, 4);
        return $ffi->fixture_storage(0);
    };
    $has = "localStorage.agc_storage==='saved'";
    $empty = '!localStorage.agc_storage';
    if ($phase === 'recover') {
        $check(!$s->canOpenTab() && $s->profiles->websiteStorage()?->clearing, 'interrupted opt-out');
    }
    $s->startWebKitWorkspace();
    if ($phase === 'seed') {
        $check(!$s->keepsWebsiteData(), 'default temporary');
        $s->clearWebKitData(enable: true);
        $check($s->keepsWebsiteData(), 'enabled');
        $page = $visit($s);
        $check($page->eval($empty) === true && $cookie($s->activeView()) === 2, 'new data store');
        $check(
            $page->eval(
                "document.cookie='agc_storage=1; Path=/agc-storage-fixture/; Secure; Max-Age=3600'; localStorage.agc_storage='saved'; return $has",
            ) === true,
            'seeded',
        );
        $s->openTab();
        $check($visit($s)->eval($has) === true && $cookie($s->activeView()) === 6, 'same regular profile');
        $private = $s->startPrivateBrowsing();
        $check(
            !$private->keepsWebsiteData()
            && $visit($private)->eval($empty) === true
            && $cookie($private->activeView()) === 1,
            'private has no persistent website data',
        );
        $private->endPrivateBrowsing();
        echo "PASS: seed, same profile and isolated private view\n";
    } elseif ($phase === 'restart') {
        $check($s->keepsWebsiteData() && !$s->restoreSession, 'storage independent of tab restore');
        $visit($s);
        $check($cookie($s->activeView()) === 6, 'persistent cookie on restart');
        $check($s->activeView()->page()->eval($has) === true, 'persistent localStorage on restart');
        $s->websiteData->open($s);
        $check(
            array_column($s->websiteData->filtered(), 'hasCookies', 'displayName') === ['example.com' => true],
            'persistent WebKit record visible',
        );
        $s->websiteData->select('example.com');
        $s->websiteData->refresh($s, 'example.com');
        $s->websiteData->dismiss();
        $check(
            $s->keepsWebsiteData()
            && $s->activeView()->page()->eval($empty) === true
            && $cookie($s->activeView()) === 2,
            'per-site clear without withdrawing persistence',
        );
        echo "PASS: named partition website group cleared without disabling retention\n";
        $s
            ->activeView()
            ->page()
            ->eval(
                "document.cookie='agc_storage=1; Path=/agc-storage-fixture/; Secure; Max-Age=3600'; localStorage.agc_storage='saved'; true",
            );
        $check($cookie($s->activeView()) === 6 && $s->activeView()->page()->eval($has) === true, 'reseed global reset');
        $record = $s->profiles->websiteStorage();
        $old = MyPHP\Session::newSession('agc-ipad:' . $record->token . ':default');
        try {
            $old->clearData(MyPHP\SiteData::ALL);
            throw new RuntimeException('live store accepted clear');
        } catch (LogicException) {
        }
        $s->clearWebKitData();
        $check(!$s->keepsWebsiteData() && $s->profiles->websiteStorage() === null, 'confirmed removal');
        $check($visit($s)->eval($empty) === true && $cookie($s->activeView()) === 1, 'new temporary store');
        // Reopen the exact old WebKit partition to prove deletion, not just a switch.
        [, $probe] = $preview->create($window, $old);
        $page = $probe->page();
        RunLoop::await(static fn() => $page->url() === 'about:blank' && !$page->isLoading(), 5);
        $page->loadURL('https://example.com/');
        RunLoop::await(static fn() => $page->url() === 'https://example.com/' && !$page->isLoading(), 10);
        $check($page->eval($empty) === true && $cookie($probe) === 2, 'original store cleared');
        $probe->destroy();
        $old->clearData(MyPHP\SiteData::ALL);
        echo "PASS: persisted cookie and localStorage, refused live clear, cleared original store\n";
    } else {
        $check(
            !$s->keepsWebsiteData() && $visit($s)->eval($empty) === true && $cookie($s->activeView()) === 1,
            'opt-out across restart',
        );
        if ($phase === 'empty') {
            echo "PASS: temporary again after relaunch\n";
            // Simulate a kill between saving consent withdrawal and WebKit's completion.
            $s->clearWebKitData(enable: true);
            $s->profiles->changeWebsiteStorage(false, clearing: true);
        } else {
            $check($s->profiles->websiteStorage() === null, 'pending removal finished');
            echo "PASS: deletion recovered before first navigation\n";
        }
    }
    foreach ($window->webViewList() as $view) {
        $view->destroy();
    }
    $s->windowClosed();
    if ($phase === 'recover') {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
    echo "PASS: iOS WebKit Embed fixture\n";
    App::later(PhoneHost::stop(...));
});
App::run();
