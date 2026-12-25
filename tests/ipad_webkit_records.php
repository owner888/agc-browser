<?php

declare(strict_types=1);

// Explicit online fixture only. The second website is a synthetic cookie, never a request.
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
    $s->address = 'example.com';
    $s->navigate();
    RunLoop::await(static fn() => $page->url() === 'https://example.com/' && !$page->isLoading(), 12);
    $page->eval("document.cookie='agc_groups=1; Secure; SameSite=Strict'; localStorage.agc_groups='1'; true");
    $fixture = FFI::cdef('int fixture_other_record(int page_id);');
    $check($fixture->fixture_other_record($view->native()->page->id) === 0, 'ephemeral fixture only');
    RunLoop::await(static fn() => $fixture->fixture_other_record(0) === 1, 3);
    $data = $s->websiteData;
    $data->open($s);
    $groups = array_column($data->filtered(), 'hasCookies', 'displayName');
    $check(
        $groups === ['example.com' => true, 'example.org' => true],
        'only two cookie groups: ' . json_encode($groups),
    );
    $summary = $page->websiteDataRecords();
    $check(count($summary) === 2, 'two groups in the native summary');
    foreach ($summary as $row) {
        $check(
            count($row) === 2 && isset($groups[$row['displayName']]) && $row['hasCookies'] === true,
            'even a Secure HttpOnly session exposes only group and cookie presence',
        );
    }
    $check(!$page->removeWebsiteDataRecord('sub.example.com'), 'no suffix matching');
    $data->select('other.invalid');
    $check(!$data->confirm, 'no confirmation for an unknown group');
    $data->query = 'EXAMPLE.C';
    $check(array_column($data->filtered(), 'displayName') === ['example.com'], 'case insensitive search');
    $data->query = '';
    $data->select('example.com');
    $s->openTab();
    $data->refresh($s, 'example.com');
    $check(
        $data->error !== '' && $page->eval("document.cookie.includes('agc_groups=1')") === true,
        'stale tab refused',
    );
    $s->closeTab($s->tabs->selection);
    $data->dismiss();
    $data->open($s);
    $data->select('example.com');
    $check($data->confirm && $data->selected === 'example.com', 'exact group confirmed');
    $data->refresh($s, 'example.com');
    $check($data->error === '' && !$data->busy, 'native removal completed');
    $check(
        $page->eval("!document.cookie.includes('agc_groups=1') && !localStorage.agc_groups") === true,
        'target cleared',
    );
    $groups = array_column($data->filtered(), 'hasCookies', 'displayName');
    $check(($groups['example.org'] ?? false) === true && !($groups['example.com'] ?? false), 'other site retained');
    $data->select('example.org');
    $check($data->confirm, 'confirm the isolated session group');
    $data->refresh($s, 'example.org');
    $check(
        $data->error === '' && !in_array('example.org', array_column($page->websiteDataRecords(), 'displayName'), true),
        'explicit group removal retires the HttpOnly session',
    );
    echo "PASS: Secure HttpOnly session summarized and removed without exposing values\n";
    $data->dismiss();
    $private = $s->startPrivateBrowsing();
    $private->websiteData->open($private);
    $check(
        !$private->websiteData->visible && !$data->visible && $data->filtered() === [],
        'no private or stale listing',
    );
    $private->endPrivateBrowsing();
    $s->closeTab($id);
    $s->windowClosed();
    echo
        "PASS: WebKit groups, exact deletion, cookie and localStorage cleared, second site retained until confirmation, stale and private refusal\n";
    echo "PASS: iOS WebKit Embed fixture\n";
    App::later(PhoneHost::stop(...));
});
App::run();
