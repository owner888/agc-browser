<?php

declare(strict_types=1);

// Explicit online fixture only. The sole external origin is https://example.com.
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
    $s = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    $s->window = $window;
    $check = static function (bool $pass, string $message): void {
        if (!$pass) {
            throw new RuntimeException($message);
        }
    };

    $check($s->allowsWebNavigation(), 'isolated browsing ready');
    $s->openTab();
    $view = $s->activeView() ?? throw new RuntimeException($s->error);
    $view->native()->place([0, 0, 900, 700], null, 700);
    $page = $view->page();
    $id = $s->tabs->selection;
    RunLoop::await(static fn() => $page->url() === 'about:blank' && !$page->isLoading(), 5);
    $mode = MyPHP\Native\iOS::isolatedURLMode();
    $check(
        str_contains(
            $page->eval('document.body.innerText'),
            $mode === 'scriptless' ? 'JavaScript is off' : 'temporary',
        ),
        'mode disclosed before navigation',
    );
    $s->address = 'example.com';
    $s->navigate();
    RunLoop::await(static fn() => $s->showError || $page->url() === 'https://example.com/' && !$page->isLoading(), 12);
    $check(!$s->showError && $page->url() === 'https://example.com/', 'address submission: ' . $s->error);
    $check(
        $s->activeView() === $view
        && $s->tabs->selection === $id
        && $s->tabs->displayAddress() === $page->url()
        && $s->tabs->active()['pendingUrl'] === null
        && !$page->trusts($page->url())
        && $page->eval('isSecureContext && !window.myphp && !window.webkit?.messageHandlers?.myphp') === true,
        'one committed page, secure context without application bridge',
    );
    echo "PASS: iPad $mode address submission, HTTPS commit, no PHP bridge\n";
    // Verify the actual submit path without sending the query to a provider.
    $deny = MyPHP\ContentRules::compile('agc.test.deny', '[{"trigger":{"url-filter":".*"},"action":{"type":"block"}}]');
    $page->setContentRules($deny);
    $attempt = new stdClass();
    $off = $page->on('didFailLoad', static function (MyPHP\LoadError $e) use ($attempt): void {
        $attempt->url = $e->url;
    });
    $s->address = 'hello 世界';
    $s->navigate();
    RunLoop::await(static fn() => isset($attempt->url), 5);
    $off();
    $check(
        $attempt->url === AgcBrowser\NavigationInput::resolve('hello 世界')
        && $s->tabs->displayAddress() === 'https://example.com/'
        && $page->url() === $s->tabs->displayAddress(),
        'search target and rollback to committed document',
    );
    echo "PASS: shared keyword search blocked locally, committed address preserved\n";
    $s->closeTab($id);
    App::later(static function () use ($s, $check, $window): void {
        $check($window->webViewList() === [], 'no surviving pages');
        $s->windowClosed();
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
