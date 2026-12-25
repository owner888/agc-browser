<?php

declare(strict_types=1);

// Pass this file to MyPHP's scripts/check-ios-webkit.sh as the optional Embed fixture.
// Only the host window/surface is headless. The phone loop, BrowserState, SQLite,
// native WebViews, IPC boundary and document events are the production paths.
use AgcBrowser\{BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, RunLoop, Window};
use MyPHP\Platform\PhoneHost;

if (!App::isIOS()) {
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
    // Use the production shared ephemeral profile for the capacity test.
    // It opens only the bundled New Tab documents, never a network address.
    $cycles = getenv('AGC_TEST_IPAD_TAB_CYCLES') === '1';
    $preview = new WebKitPreview(online: $cycles);
    $preview->prepare();
    $s = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    $s->window = $window;
    $check = static function (bool $pass, string $message): void {
        if (!$pass) {
            throw new RuntimeException($message);
        }
    };
    if ($cycles) {
        $check($preview->browsing(), 'capacity test requires the real shared-profile factory');
        (require __DIR__ . '/ipad_webkit_cycles.php')($s, $window, $check);
        return;
    }
    $load = static function (string $action = 'open', bool $replace = false) use ($s, $check) {
        if ($action === 'open') {
            $s->openTab();
        }
        $view = $s->activeView() ?? throw new RuntimeException($s->error);
        $view->native()->place([0, 0, 900, 700], null, 700);
        $page = $view->page();
        $events = new class {
            public array $loads = [];
            public int $commits = 0;
            public bool $finished = false;
            public bool $replaced = false;
        };
        // A stopped first request can still be loading when the retry
        // replaces it. WebKit need not toggle its loading bit in between.
        $events->loads[] = $page->isLoading();
        $off = [
            $page->on('loadingChanged', static function (bool $loading) use ($events, $replace, $s): void {
                $events->loads[] = $loading;
                if ($replace && $loading && !$events->replaced) {
                    $events->replaced = true;
                    $s->reloadIgnoringCache();
                }
            }),
            $page->on('didNavigate', static fn() => $events->commits++),
            $page->on('didFinishLoad', static fn() => $events->finished = true),
        ];
        match ($action) {
            'open' => null,
            'reload' => $s->reload(),
            'retry' => $s->retryFailedLoad(),
            'force' => $s->reloadIgnoringCache(),
        };
        if ($action === 'retry') {
            $check($s->tabs->active()['loading'], 'a retry starts loading before the first KVO snapshot');
            $s->retryFailedLoad(); // A second tap cannot queue another load before the first commits.
        }
        RunLoop::await(static fn() => $events->finished || $s->showError, 4);
        foreach ($off as $remove) {
            $remove();
        }
        $check($events->replaced === $replace, 'replacement command issued during provisional loading');
        $check($events->finished && !$s->showError && $events->commits === 1, 'expected one committed fixture');
        $check(in_array(true, $events->loads, true) && end($events->loads) === false, 'loading did not settle');
        $check(
            $page->url() === 'about:blank' && $s->tabs->active()['loadCommitted'] && !$s->tabs->active()['loading'],
            'tab state after commit',
        );
        $check(
            $page->eval(
                "typeof window.myphp === 'undefined' && typeof window.webkit?.messageHandlers?.myphp === 'undefined'",
            ) === true,
            'unexpected app bridge',
        );
        return $view;
    };
    $checkResources = static function (MyPHP\Page $page) use ($check): void {
        // Observe CSP on the real built-in document. Only a newly allocated
        // loopback listener is used, never a device service or external site.
        $sink = stream_socket_server('tcp://127.0.0.1:0');
        $check(is_resource($sink), 'bind loopback test listener');
        try {
            $address = stream_socket_get_name($sink, false);
            $check(str_starts_with($address, '127.0.0.1:'), 'loopback-only test');
            $readable = static function (int $timeout = 0) use ($sink): bool {
                $read = [$sink];
                $write = $except = null;
                return match (stream_select($read, $write, $except, $timeout)) {
                    0 => false,
                    1 => true,
                    default => throw new RuntimeException('loopback listener polling failed'),
                };
            };
            // Prove this listener can observe a connection before testing denials.
            $client = stream_socket_client("tcp://$address", timeout: 1);
            $check(is_resource($client) && $readable(1), 'loopback positive control');
            fclose(stream_socket_accept($sink, 0));
            fclose($client);
            $violations = $page->eval(<<<JS
            (async () => {
                const reports = [];
                const received = new Promise(resolve => {
                    document.addEventListener('securitypolicyviolation', function record(event) {
                        reports.push(event.effectiveDirective);
                        if (reports.length === 6) {
                            document.removeEventListener('securitypolicyviolation', record);
                            resolve(reports.sort());
                        }
                    });
                });
                const nodes = [];
                for (const tag of ['img', 'script', 'iframe']) {
                    const node = document.createElement(tag);
                    node.src = 'http://$address/' + tag;
                    node.hidden = true;
                    document.body.append(node);
                    nodes.push(node);
                }
                fetch('http://$address/fetch').catch(() => {});
                const xhr = new XMLHttpRequest();
                xhr.open('GET', 'http://$address/xhr');
                xhr.send();
                try { new WebSocket('ws://$address/socket'); }
                catch (e) { if (e.name !== 'SecurityError') throw e; }
                const blocked = await received;
                for (const node of nodes) node.remove();
                return blocked;
            })()
            JS);
            $check(!$readable(), 'no subresource reached the listener');
            $check(
                $violations === [
                    'connect-src',
                    'connect-src',
                    'connect-src',
                    'frame-src',
                    'img-src',
                    'script-src-elem',
                ],
                'the built-in document blocks frame, image, script, Fetch, XHR and WebSocket',
            );
            echo "PASS: preview CSP reported six blocked attempts; no pending loopback connection\n";
        } finally {
            fclose($sink);
        }
    };
    $first = $load();
    $checkResources($first->page());
    $id = $s->tabs->selection;
    foreach (['setPermissionHandler', 'setWindowOpenHandler'] as $method) {
        try {
            $first->page()->$method(static fn() => true);
            throw new RuntimeException("Isolated preview accepted $method");
        } catch (MyPHP\Platform\Unsupported) {
            $first->page()->$method(null);
        }
    }
    $check(
        $first->page()->eval("window.open('about:blank', '_blank') === null") === true
        && $first->page()->eval("!confirm('Test') && prompt('Test', 'value') === null") === true
        && count($window->webViewList()) === 1
        && $s->tabs->selection === $id
        && count($s->tabs->items) === 1
        && !$s->showError
        && $first->page()->eval('document.title') === 'Preview 1',
        'popup and dialog requests cannot replace the page or create another window or tab',
    );
    $check($first->page()->eval("document.querySelector('details').open = true") === true, 'open local details');
    $first->page()->eval("location.hash = 'blocked'");
    $check(
        $first->page()->eval('location.href') === 'about:blank' && $first->page()->url() === 'about:blank',
        'local fragment must be stopped before the document address changes',
    );
    // The shared command reads zoomFactor() on every step, including bursts
    // before WebKit has had a chance to lay out the previous step.
    $zoomed = static function (float $factor) use ($s, $first, $check): void {
        $page = $first->page();
        $check(
            abs($page->zoomFactor() - $factor) < 0.001 && abs($s->tabs->active()['zoom'] - $factor) < 0.001,
            "browser and page zoom must agree at $factor, got {$s->tabs->active()['zoom']} and {$page->zoomFactor()}",
        );
        $deadline = microtime(true) + 2;
        do {
            $width = $page->eval('document.documentElement.clientWidth');
            if (abs(($width * $factor) - 900) < 2) {
                break;
            }
        } while (microtime(true) < $deadline);
        $check(abs(($width * $factor) - 900) < 2, "rendered CSS width $width at $factor");
        $check(abs($page->zoomFactor() - $factor) < 0.001, 'zoom after layout');
    };
    $zoomed(1.0);
    $s->zoom(1);
    $s->zoom(1);
    $s->zoom(1);
    $zoomed(1.5);
    $found = static function (int $matches, int $active) use ($s, $check): void {
        RunLoop::await(static fn() => $s->find->tab === $s->tabs->selection && !$s->find->searching, 3);
        $check(
            $s->find->visible
            && $s->find->tab === $s->tabs->selection
            && !$s->find->searching
            && $s->find->matches === $matches
            && $s->find->active === $active
            && $s->find->canAdvance() === $matches > 0,
            "expected find $active/$matches, got {$s->find->active}/{$s->find->matches}",
        );
    };
    $s->showFind();
    $s->find->query = 'page';
    $s->searchFind();
    $found(2, 1);
    $s->searchFind(next: true);
    $found(2, 2);
    $s->searchFind(next: true);
    $found(2, 1);
    $s->searchFind(next: true, backward: true);
    $found(2, 2);
    $s->find->query = 'PAGE';
    $s->find->matchCase = true;
    $s->searchFind();
    $found(0, 0);
    $s->find->matchCase = false;
    $s->searchFind();
    $s->find->query = 'Preview 1';
    $s->searchFind();
    $found(1, 1);
    $second = $load();
    $found(0, 0);
    $otherId = $s->tabs->selection;
    $check($second !== $first && count($window->webViewList()) === 2, 'two live views');
    $background = (object) ['domain' => null];
    $remove = $first->page()->on('didFailLoad', static fn(MyPHP\LoadError $e) => $background->domain = $e->domain);
    $first->page()->loadURL('file:///not-a-preview');
    RunLoop::await(static fn() => $background->domain !== null, 3);
    $remove();
    $check(
        $background->domain === 'NSURLErrorDomain'
        && $s->tabs->selection === $otherId
        && $s->tabs->items[$id]['loadError'] === null
        && !$s->showError
        && $s->toast === null,
        'background refusal does not interrupt the active page or replace a committed document',
    );
    $check(
        $second->page()->eval("[document.title, document.querySelector('details').open]") === ['Preview 2', false],
        'separate DOM',
    );
    $check(
        $second->page()->zoomFactor() === 1.0 && $second->page()->eval('document.documentElement.clientWidth') === 900,
        'zoom is local to the first view',
    );
    $s->tabs->selection = $id;
    $s->selectionChanged();
    $found(1, 1);
    $check(
        $s->activeView() === $first && $first->page()->eval("document.querySelector('details').open") === true,
        'DOM retained on return',
    );
    $zoomed(1.5);
    $s->zoom(-1);
    $zoomed(1.25);
    // Stop while the reload decision is still in flight, not after didFinishLoad.
    $page = $first->page();
    $stopped = new class {
        public bool $requested = false;
        public int $commits = 0;
        public int $finishes = 0;
        public int $failures = 0;
    };
    $listeners = [
        $page->on('loadingChanged', static function (bool $loading) use ($s, $stopped): void {
            if ($loading && !$stopped->requested) {
                $stopped->requested = true;
                $s->stop();
            }
        }),
        $page->on('didNavigate', static fn() => $stopped->commits++),
        $page->on('didFinishLoad', static fn() => $stopped->finishes++),
        $page->on('didFailLoad', static fn() => $stopped->failures++),
    ];
    $s->reload();
    RunLoop::await(static fn() => $stopped->requested && !$page->isLoading(), 4);
    $check($second->page()->eval('document.title') === 'Preview 2', 'stop stays scoped to the selected tab');
    $check(
        $page->eval("[document.title, document.querySelector('details').open]") === ['Preview 1', true]
        && $s->activeView() === $first
        && $page->url() === 'about:blank'
        && !$s->tabs->active()['loading']
        && !$s->showError
        && $stopped->requested
        && !$stopped->commits
        && !$stopped->finishes
        && !$stopped->failures,
        'stop preserves the committed document with no late reload, finish or failure',
    );
    foreach ($listeners as $remove) {
        $remove();
    }
    // Unlike a link, replaceState changes the existing document's address.
    // iOS 26's NSURL.absoluteString encodes the delimiter itself as %23.
    $fragment = (object) ['addresses' => [], 'commits' => 0];
    $offAddress = $page->on('addressChanged', static fn(string $url) => $fragment->addresses[] = $url);
    $offCommit = $page->on('didNavigate', static fn() => $fragment->commits++);
    $page->eval("history.replaceState(null, '', '#part%23two')");
    RunLoop::await(static fn() => $fragment->addresses !== [], 3);
    $offAddress();
    $offCommit();
    $check(
        $fragment->addresses === ['about:blank#part%23two']
        && !$fragment->commits
        && $page->url() === $page->eval('location.href')
        && $page->eval("document.querySelector('details').open") === true,
        'history fragment preserves its delimiter, escaped content and original document',
    );
    $check(
        $load('reload') === $first && $first->page()->eval("document.querySelector('details').open") === false,
        'reload reissues fixture without replacing WebView',
    );
    echo "PASS: same-document fragment preserved, one local reload in the same view\n";
    $check($first->page()->eval("document.querySelector('details').open = true") === true, 'mark current DOM');
    $check(
        $load('reload', replace: true) === $first
        && $first->page()->eval("[document.title, document.querySelector('details').open]") === ['Preview 1', false],
        'a second reload replaces the pending request with one fresh copy of the original HTML',
    );
    $found(1, 1);
    $s->find->query = 'page';
    $s->searchFind();
    $s->closeFind(false);
    $check(
        $first->page()->eval("typeof window.__myphp === 'undefined' && !document.querySelector('mark')")
        && !$s->find->visible
        && !$s->find->searching
        && $s->find->matches === 0,
        'closing find cancels its result without injecting a bridge or marks',
    );
    // Two independent views, one pending evaluation. The simulator host invokes
    // the delegate without killing a process, then resolves the old promise.
    $host = FFI::cdef('
        int fixture_ios_major(void);
        int fixture_isolated_urls(void);
        int fixture_page_press(int page_id);
        int fixture_process_loss(int page_id);
        void fixture_before_commit(int page_id);
    ');
    $loss = (object) ['reasons' => [], 'commits' => 0, 'results' => []];
    $gone = $page->on('renderProcessGone', static fn(string $reason) => $loss->reasons[] = $reason);
    $commit = $page->on('didNavigate', static fn() => $loss->commits++);
    $second->page()->eval("document.querySelector('details').open = true");
    $s->showFind();
    $s->find->query = 'Preview 1';
    $s->searchFind();
    $found(1, 1);
    App::go(static function () use ($page, $loss): void {
        try {
            $loss->results[] = $page->eval('new Promise(resolve => window.finishOldCall = resolve)');
        } catch (RuntimeException $e) {
            $loss->results[] = $e->getMessage();
        }
    });
    $check($page->eval('typeof window.finishOldCall') === 'function', 'evaluation pending before loss');
    $check($host->fixture_process_loss($first->native()->page->id) === 1, 'native loss cleanup');
    RunLoop::await(static fn() => $loss->reasons !== [] && $loss->results !== [], 3);
    $check(
        $loss->reasons === ['terminated']
        && $loss->results === ['myphp: the web content process terminated']
        && !$s->find->visible
        && !$s->find->searching
        && !$s->showError
        && !$s->tabs->active()['loading']
        && !$s->tabs->active()['loadCommitted']
        && $s->tabs->active()['loadError']['kind'] === 'terminated'
        && $s->activeView() === $first,
        'process loss cancels pending work and presents a tab-local retry',
    );
    $check(
        $second->page()->eval("[document.title, document.querySelector('details').open]") === ['Preview 2', true]
        && $loss->commits === 0
        && count($window->webViewList()) === 2,
        'no automatic reload or disturbance of the adjacent document',
    );
    $check(
        $load('retry') === $first
        && $loss->commits === 1
        && $s->tabs->active()['showWeb']
        && $s->tabs->active()['loadError'] === null
        && $page->eval('[document.title, typeof window.finishOldCall]') === ['Preview 1', 'undefined']
        && $loss->results === ['myphp: the web content process terminated'],
        'one explicit retry restores the original HTML and rejects the old completion',
    );
    $gone();
    $commit();
    $checkResources($page);
    $s->showFind();
    $s->find->query = 'Preview 1';
    $s->searchFind();
    $found(1, 1);
    $check($host->fixture_process_loss($second->native()->page->id) === 1, 'background loss');
    RunLoop::await(static fn() => $s->tabs->items[$otherId]['loadError'] !== null, 3);
    $check(
        $s->tabs->items[$otherId]['loadError']['kind'] === 'terminated'
        && $s->activeView() === $first
        && !$s->showError
        && $s->tabs->active()['loadError'] === null
        && $s->find->visible
        && $s->find->matches === 1
        && $page->eval('document.title') === 'Preview 1',
        'a background process ending preserves the selected tab and find session',
    );
    $s->closeFind(false);
    $zoomed(1.25);
    $s->zoom(0);
    $zoomed(1.0);
    $s->zoom(-1);
    $zoomed(0.9);
    $s->setSiteZoomFactor(0.25);
    $s->zoom(-1);
    $zoomed(0.5);
    $s->setSiteZoomFactor(3.0);
    $s->zoom(1);
    $zoomed(2.0);
    $check(
        $first->page()->eval('!window.myphp && !window.webkit?.messageHandlers?.myphp') === true,
        'zoom does not enable the page bridge',
    );
    $s->zoom(0);
    $zoomed(1.0);
    $s->openTab('https://example.invalid/');
    $check(
        $s->showError && $s->error === WebKitPreview::LOCAL_ONLY && count($window->webViewList()) === 2,
        'external navigation gate',
    );
    $s->showError = false;
    $pending = new class {
        public bool $cancelled = false;
    };
    App::go(static function () use ($first, $pending): void {
        try {
            $first->page()->eval('document.title');
        } catch (RuntimeException $error) {
            $pending->cancelled = $error->getMessage() === 'myphp: the page is gone';
        }
    });
    $s->closeTab($id);
    $check($first->isDestroyed() && $s->activeView() === $second, 'adjacent selection');
    $check(
        $s->tabs->active()['loadError']['kind'] === 'terminated'
        && $load('force') === $second
        && $second->page()->eval('document.title') === 'Preview 2',
        'selection does not auto-retry; force reload recovers the background page',
    );
    RunLoop::await(static fn() => $pending->cancelled, 2);
    $check($pending->cancelled, 'destroying a view cancels its outstanding evaluation');
    $s->closeTab($otherId);
    $check($second->isDestroyed() && $window->webViewList() === [], 'last view released');
    // Reopen after the workspace has no pages. Do not rely on an empty
    // window registry alone: the page and view should also be collectible.
    $s->openTab();
    $initial = $s->activeView();
    $host->fixture_before_commit($initial->native()->page->id);
    RunLoop::await(static fn() => $s->tabs->active()['loadError'] !== null, 3);
    $check(
        $initial->page()->url() === ''
        && !$initial->page()->isLoading()
        && $s->tabs->active()['loadError']['kind'] === 'terminated',
        'termination before the first commit rejects late navigation callbacks',
    );
    $fresh = $load('retry');
    echo "PASS: WebKit foreground, background and pre-commit loss, cancellation and explicit retry\n";
    $check($fresh === $initial, 'the preview factory can reissue its initial document in the same view');
    unset($initial);
    $check(
        $fresh !== $first
        && $fresh !== $second
        && $fresh->page()->zoomFactor() === 1.0
        && !$fresh->page()->canGoBack()
        && !$fresh->page()->canGoForward()
        && $fresh->page()->eval("[document.title, document.querySelector('details').open]") === ['Preview 3', false],
        'new tab starts with a fresh local document after the last tab closes',
    );
    // Bypass the address bar only in the harness. A native preflight
    // refusal must leave both the visible DOM and the reload source intact.
    $refused = (object) ['errors' => []];
    $off = $fresh->page()->on('didFailLoad', static fn(MyPHP\LoadError $e) => $refused->errors[] = $e->getCode());
    $fresh->page()->eval("document.querySelector('details').open = true");
    $sdk = getenv('MYPHP_TEST_WEBKIT_SDK');
    $major = $host->fixture_ios_major();
    $urls = (bool) $host->fixture_isolated_urls();
    $check($urls === ($major >= 27 && !$sdk), 'isolated URL capability must match the OS and SDK');
    if (!$urls) {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        try {
            $fresh->page()->loadURL('https://' . stream_socket_get_name($listener, false) . '/blocked');
            RunLoop::await(static fn() => $refused->errors !== [], 3);
            $read = [$listener];
            $write = $except = null;
            $check(stream_select($read, $write, $except, 0) === 0, 'no connection on an unsupported WebKit build');
        } finally {
            fclose($listener);
        }
    } else {
        $fresh->page()->loadURL('file:///not-a-preview');
        RunLoop::await(static fn() => $refused->errors !== [], 3);
    }
    $check(
        $refused->errors === [-1002]
        && !$s->showError
        && ($s->toast['tabId'] ?? null) === $s->tabs->selection
        && $s->toast['subtitle'] === 'NSURLErrorDomain -1002'
        && $s->tabs->active()['loadError'] === null
        && $s->tabs->active()['url'] === 'about:blank'
        && !$fresh->page()->isLoading()
        && $fresh->page()->eval("document.querySelector('details').open") === true,
        'one unsupported URL error and the original document stays active',
    );
    $check(
        $load('reload') === $fresh
        && $s->toast === null
        && $refused->errors === [-1002]
        && $fresh->page()->eval("[document.title, document.querySelector('details').open]") === ['Preview 3', false],
        'a rejected URL cannot consume the committed HTML reload source',
    );
    $off();
    echo 'PASS: native URL refusal preserved the document and its reload source';
    echo $sdk ? " (simulated SDK $sdk, HTTPS)\n" : ($urls ? " (file)\n" : " (native iOS $major, HTTPS)\n");
    // Same production WebView, test-only HTML without CSP. This isolates the
    // factory's native rule from the document policy already checked above.
    $sink = stream_socket_server('tcp://127.0.0.1:0');
    try {
        $endpoint = stream_socket_get_name($sink, false);
        $port = (int) explode(':', $endpoint)[1];
        $ipv6 = stream_socket_server("tcp://[::1]:$port");
        $check(is_resource($ipv6), 'IPv6 loopback requires a dual-stack iOS PHP Embed runtime');
        $loaded = (object) ['done' => false];
        $off = $fresh->page()->on('didFinishLoad', static fn() => $loaded->done = true);
        $fresh->page()->loadHTML(<<<HTML
        <!doctype html><title>Rule probe</title>
        <script>window.outcome = 'pending'</script>
        <script src="http://$endpoint/test.js" onerror="window.outcome = 'blocked'"></script>
        HTML);
        RunLoop::await(static fn() => $loaded->done, 3);
        $off();
        // The framework's selective-origin and online fixtures must never
        // introduce an exception here. Even TLS must not reach this socket.
        $outcomes = $fresh->page()->eval(<<<JS
        (async () => {
            const socket = (scheme, host) => new Promise(resolve => {
                const ws = new WebSocket(scheme + '://' + host + ':$port/socket');
                ws.onopen = () => { ws.close(); resolve('opened'); };
                ws.onerror = () => resolve('error');
            });
            const script = (scheme, host) => new Promise(resolve => {
                const node = document.createElement('script');
                node.onload = () => resolve('loaded');
                node.onerror = () => resolve('error');
                node.src = scheme + '://' + host + ':$port/test.js';
                document.head.append(node);
            });
            // The parser already tried the first HTTP script on IPv4.
            const pending = [];
            for (const host of ['127.0.0.1', '[::1]', 'localhost']) {
                if (host !== '127.0.0.1') pending.push(script('http', host));
                pending.push(script('https', host), socket('ws', host), socket('wss', host));
            }
            return Promise.all(pending);
        })()
        JS);
        $read = [$sink, $ipv6];
        $write = $except = null;
        $check(
            $loaded->done
            && $outcomes === array_fill(0, 11, 'error')
            && stream_select($read, $write, $except, 0) === 0
            && $fresh->page()->eval('window.outcome') === 'blocked',
            'the preview still blocks HTTP(S) scripts and WS(S) without document CSP after recovery',
        );
    } finally {
        if (isset($ipv6) && is_resource($ipv6)) {
            fclose($ipv6);
        }
        fclose($sink);
    }
    echo "PASS: preview native rule blocked 12 HTTP(S) and WS(S) attempts without CSP on IPv4, IPv6 and localhost\n";
    $oldView = WeakReference::create($fresh);
    $oldPage = WeakReference::create($fresh->page());
    $s->closeTab($s->tabs->selection);
    unset($fresh);
    // Stop the queued local load before its first policy decision. The
    // unsupported file request is rejected in the launcher, not by an alert.
    $s->openTab();
    $empty = $s->activeView();
    $empty->page()->stop();
    $empty->page()->loadURL('file:///private/never-display-this');
    RunLoop::await(static fn() => $s->tabs->active()['loadError'] !== null || $s->showError, 3);
    $failure = $s->tabs->active()['loadError'];
    $check(
        !$s->showError
        && $s->toast === null
        && !$s->tabs->active()['showWeb']
        && $empty->page()->url() === ''
        && ($failure['kind'] ?? '') === 'blocked'
        && $failure['code'] === -1002
        && $failure['url'] === ''
        && $failure['host'] === '',
        'pre-commit refusal becomes a private, tab-local error',
    );
    $check(
        $load('retry') === $empty
        && $s->tabs->active()['loadError'] === null
        && $empty->page()->eval('document.title') === 'Preview 4',
        'the only retry target is the bundled document in the same view',
    );
    $s->closeTab($s->tabs->selection);
    unset($empty);
    echo "PASS: first load failure, one manual local retry, no URL replay or global alert\n";
    (require __DIR__ . '/ipad_webkit_split.php')($s, $window, $host, $check);
    // RunLoop::notify still owns the predicate for the last evaluation while
    // this Fiber is running. Test collection after it unwinds, with the window open.
    App::later(static function () use ($oldView, $oldPage, $window, $s, $check): void {
        gc_collect_cycles();
        $check(
            $oldView->get() === null && $oldPage->get() === null && $window->webViewList() === [],
            'closing the reopened tab releases PHP page and view ownership',
        );
        $s->windowClosed();
        $check(!class_exists(MyPHP\Plugins\Chromium\Runtime::class, false), 'unexpected Chromium runtime');
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
