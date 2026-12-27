<?php

declare(strict_types=1);

// Explicit online restore test. Only the synthetic example.com URLs below are loaded.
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
    $dir = sys_get_temp_dir() . '/agc-restore-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $open = static function () use ($window, $preview, $dir): BrowserState {
        $s = new BrowserState(BrowserProfiles::iPad($dir), preview: $preview);
        $s->claimWindowRecord();
        $s->window = $window;
        return $s;
    };
    $check = static function (bool $pass, string $message): void {
        if (!$pass) {
            throw new RuntimeException($message);
        }
    };

    $uploads = FFI::cdef('int fixture_uploads(int page_id);');
    $checkRegularTabs = static function (int $count) use ($window, $uploads, $check): void {
        $pages = $window->webViewList();
        $check(count($pages) === $count, 'only mounted regular tabs');
        foreach ($pages as $view) {
            $check($uploads->fixture_uploads($view->native()->page->id) === 1, 'restored regular file input opt-in');
        }
    };
    $s = $open();
    $s->setRestoreSession(true);
    $urls = ['https://example.com/', 'https://example.com/?second', 'https://example.com/?background'];
    foreach ($urls as $url) {
        $s->openTab($url);
        $page = $s->activeView()->page();
        RunLoop::await(static fn() => $page->url() === $url && !$page->isLoading(), 10);
    }
    [$first, $second, $third] = array_keys($s->tabs->items);
    $keys = array_column($s->tabs->items, 'sessionKey');
    $s->tabs->selection = $first;
    $s->selectionChanged();
    $s->enterSplit($second);
    $s->splitFraction = 0.6;
    $page->eval("localStorage.restoreProbe='temporary'; true");
    $check($s->unloadTab($third) && !$s->unloadTab($second), 'direct HTTPS visit can sleep, split pane cannot');
    $s->saveWebKitWorkspace();
    foreach ($window->webViewList() as $view) {
        $view->destroy();
    }
    $s->windowClosed();
    $s = $open();
    $check($window->webViewList() === [] && $s->isSplit() && $s->splitFraction === 0.6, 'lazy split metadata');
    $check($keys === array_column($s->tabs->items, 'sessionKey'), 'stable session keys after reopening');
    [$left, $right, $background] = array_keys($s->tabs->items);
    $check($first !== $left && $second !== $right, 'fresh scene-local callback identifiers');
    $s->startWebKitWorkspace();
    RunLoop::await(
        static fn() => (
            count($window->webViewList()) === 2
            && $s->tabs->items[$left]['loadCommitted']
            && $s->tabs->items[$right]['loadCommitted']
            && !$s->tabs->items[$left]['loading']
            && !$s->tabs->items[$right]['loading']
        ),
        10,
    );
    $check(
        $s->activeView()->page()->url() === $urls[0] && !$s->tabs->items[$background]['showWeb'],
        'only visible pair restored',
    );
    $check(
        $s->activeView()->page()->eval("localStorage.getItem('restoreProbe') === null && !window.myphp") === true,
        'no website data restored',
    );
    $checkRegularTabs(2);
    $s->tabs->selection = $background;
    $s->selectionChanged();
    RunLoop::await(
        static fn() => $s->tabs->items[$background]['loadCommitted'] && !$s->tabs->items[$background]['loading'],
        10,
    );
    $check(count($window->webViewList()) === 3 && $s->activeView()->page()->url() === $urls[2], 'lazy background tab');
    $checkRegularTabs(3);
    echo "PASS: upload eligibility on restored split panes and lazy regular tab\n";
    $s->setRestoreSession(false);
    foreach ($window->webViewList() as $view) {
        $view->destroy();
    }
    $s->windowClosed();
    $check($open()->tabs->items === [], 'opt-out persisted');
    if (getenv('AGC_TEST_VISITS') === '1') {
        (require __DIR__ . '/ipad_webkit_visits.php')($open, $window, $check);
    }
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
    echo "PASS: regular split and lazy third tab recovered without restoring website data; opt-out cleared records\n";
    echo "PASS: iOS WebKit Embed fixture\n";
    // Drain queued close notifications before ending the launcher loop.
    App::later(PhoneHost::stop(...));
});
App::run();
