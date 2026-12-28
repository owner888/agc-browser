<?php

declare(strict_types=1);

// Explicit online fixture only. The separate opt-in search check also contacts DuckDuckGo HTML.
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
    $canvas = FFI::cdef('int fixture_opaque(int page_id);');
    $check($canvas->fixture_opaque($view->native()->page->id) === 1, 'WebKit paints the new tab canvas');
    $uploads = FFI::cdef('int fixture_uploads(int page_id);');
    $check(
        $uploads->fixture_uploads($view->native()->page->id) === 1,
        'regular online tab uses the native file chooser',
    );
    $mode = MyPHP\Native\iOS::isolatedURLMode();
    $major = FFI::cdef('int fixture_ios_major(void);')->fixture_ios_major();
    $system = getenv('MYPHP_TEST_WEBKIT_SYSTEM_LOCATION') === '1';
    $check($mode === ($major >= 27 ? 'standard' : ($system ? 'system-location' : 'scriptless')), 'OS and bundle mode');
    $scriptsEnabled = in_array($mode, ['standard', 'system-location'], true);
    $check(MyPHP\Native\iOS::locationUndeclaredAndUngranted(), 'no location grant or purpose string');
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
    RunLoop::await(
        static fn() => $s->webKitSecuritySymbol() === 'lock.fill' && $s->tabs->active()['title'] === 'Example Domain',
        3,
    );
    echo "PASS: live WebKit title, server trust and secure content after finish\n";
    echo "PASS: iPad $mode address submission, HTTPS commit, no PHP bridge\n";
    $site = $s->webKitSiteDisplay();
    $check($site !== null && $s->webKitShareURL() === $page->url(), 'ready site for explicit reader');
    // Embed has a WKWebView but no foreground UIWindowScene. Never bypass
    // the host check for tests. The installed UI test checks positive output.
    $check($page->articleParagraphs($site['url']) === [], 'no reading text from a detached host');
    $s->openReader(array_replace($site, ['url' => 'https://other.invalid/']));
    $check(
        !$s->readerVisible && !$s->readerText && $s->activeView() === $view,
        'stale reader rejected without navigating',
    );
    echo "PASS: detached reader refusal, stale command and preserved view\n";
    // Never infer content policy from a handler created by privileged host evaluation.
    $scripts = FFI::cdef('int fixture_content_scripts(int page_id); int fixture_repost(int page_id);');
    $checkScripts = static function (MyPHP\WebView $target) use ($scriptsEnabled, $check, $scripts): void {
        $check(
            $scripts->fixture_content_scripts($target->native()->page->id) === ($scriptsEnabled ? 1 : 0),
            'native content policy follows the isolated view',
        );
        $check(
            $scripts->fixture_repost($target->native()->page->id) === 1,
            'repost needs a separate native user decision',
        );
    };
    $checkScripts($view);
    // API shape is not entitlement, provider authorization or a successful assertion.
    if ($scriptsEnabled) {
        $surface = $page->eval(<<<'JS'
        (() => [
            typeof window.PublicKeyCredential === 'function',
            typeof navigator.credentials?.get === 'function',
            typeof navigator.credentials?.create === 'function'
        ])()
        JS);
        $check(
            is_array($surface) && count($surface) === 3 && array_all($surface, static fn($item) => is_bool($item)),
            'capability booleans only',
        );
        echo 'WebAuthn: secure document interface, get, create: ' . json_encode($surface) . "\n";
    } else {
        echo "WebAuthn: content scripts disabled, no page ceremony\n";
    }
    if (getenv('AGC_TEST_IPAD_WSS') === '1') {
        // Only a fixed test message leaves the ephemeral view. Never send host or profile state.
        $echo = $page->eval(<<<'JS'
            new Promise(resolve => {
                const ws = new WebSocket('wss://echo.websocket.org/');
                const timer = setTimeout(() => finish('timeout'), 12000);
                function finish(result) {
                    clearTimeout(timer);
                    ws.close();
                    resolve(result);
                }
                ws.onopen = () => ws.send('agc-fixture');
                ws.onmessage = e => { if (e.data === 'agc-fixture') finish('echo'); };
                ws.onerror = () => finish('blocked');
                ws.onclose = () => finish('closed');
            })
        JS);
        $check($echo === ($scriptsEnabled ? 'echo' : 'blocked'), "WSS $mode: $echo");
        echo "PASS: WSS $mode: $echo\n";
        $sink = stream_socket_server('tcp://127.0.0.1:0');
        try {
            $address = stream_socket_get_name($sink, false);
            $result = $page->eval(<<<JS
                new Promise(resolve => {
                    const socket = new WebSocket('wss://$address/');
                    socket.onopen = () => { socket.close(); resolve('opened'); };
                    socket.onerror = () => resolve('error');
                })
            JS);
            $read = [$sink];
            $write = $except = null;
            $check($result === 'error' && stream_select($read, $write, $except, 0) === 0, 'no loopback WSS connection');
        } finally {
            fclose($sink);
        }
    }
    if (getenv('AGC_TEST_IPAD_FRAME') === '1') {
        $isolated = $page->eval(<<<'JS'
            new Promise(resolve => {
                const frame = document.createElement('iframe');
                frame.src = 'https://www.selenium.dev/selenium/web/simpleTest.html';
                frame.onload = () => resolve(frame.contentDocument === null);
                frame.onerror = () => resolve(false);
                document.body.append(frame);
            })
        JS);
        $s->showFind();
        $s->find->query = 'A single line of text';
        $s->searchFind();
        RunLoop::await(static fn() => !$s->find->searching, 5);
        $check(
            $isolated === true && $s->find->matches === 1 && $page->url() === 'https://example.com/',
            'WebKit found the child text without parent DOM access or a main-frame commit',
        );
        $s->closeFind(false);
        $page->eval("document.querySelector('iframe').remove(); true");
        echo "PASS: live foreign frame, isolated DOM and native find on $mode\n";
    }
    $s->showWebKitMedia();
    $check(
        $s->webKitMediaVisible && !$s->webKitMedia['context'] && $page->mediaCapturePrompts() === null,
        'headless host cannot arm prompts',
    );
    $check(!$page->setMediaCapturePrompts(1, true, true), 'invented context denied');
    $check(
        $s->webKitMedia['systemLocation'] === ($mode === 'system-location'),
        'site permissions distinguish app-level location from a delegate denial',
    );
    $s->webKitMediaVisible = false;
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, false, '["capture",1,1]');
    $check($s->webKitCapture === [], 'untrusted capture state ignored');
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, '["capture",1,2]');
    $check(count($s->webKitCapture[$id] ?? []) === 2, 'capture and muted indicators');
    $s->stopWebKitCapture($id);
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, '["capture",0,0]');
    $check($s->webKitCapture === [], 'ended capture clears indicators');
    echo "PASS: no media prompt without a live scene; synthetic capture state and stop command\n";
    // This fixture has no key scene. Feed the product a current offer;
    // even explicit review must fail without a native one-shot candidate.
    $outcomes = new ArrayObject();
    $offExport = $page->on('downloadExported', static function (string $outcome) use ($outcomes): void {
        $outcomes[] = $outcome;
    });
    $candidate = json_encode(['downloadLink', $page->url(), $page->url() . 'test.pdf'], JSON_THROW_ON_ERROR);
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, false, $candidate);
    $check($s->linkOffer === null, 'untrusted content cannot offer a file');
    MyPHP\Platform\iOS\Page::dispatch(
        $view->native()->page->id,
        true,
        json_encode(['downloadLink', $page->url(), 'https://other.invalid/test.pdf'], JSON_THROW_ON_ERROR),
    );
    $check($s->linkOffer === null, 'cross-origin file offers are not actionable');
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, $candidate);
    $download = $s->linkOffer;
    $check(($download['download'] ?? false) && count($outcomes) === 0, 'review is required before a download');
    $s->reviewLink($download);
    $s->reviewLink($download);
    RunLoop::await(static fn() => count($outcomes) > 0, 3);
    $check(
        $outcomes->getArrayCopy() === ['fail'] && $s->linkOffer === null && $page->url() === 'https://example.com/',
        'native candidate missing, one refusal and no navigation',
    );
    $offExport();
    $check($s->pastDownloads() === [], 'no receipt on refusal');
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, $candidate);
    $s->reviewLink($s->linkOffer);
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, '["export","deferred"]');
    $check($s->pastDownloads() === [], 'checkpoint is not a saved Files receipt');
    // The loopback native test verifies WKDownload's receipt. Inject that same
    // reply here before the offscreen host refuses presentation of Files.
    $receipt = json_encode(['export', 'saved', 'Download.bin', 268435456], JSON_THROW_ON_ERROR);
    $review = json_encode(
        ['downloadLink', $page->url(), $page->url() . 'private/token?signature=test#fragment'],
        JSON_THROW_ON_ERROR,
    );
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, $review);
    $s->reviewLink($s->linkOffer);
    $progress = static fn(bool $native, array $event) => MyPHP\Platform\iOS\Page::dispatch(
        $view->native()->page->id,
        $native,
        json_encode($event, JSON_THROW_ON_ERROR),
    );
    $progress(false, ['transfer', 45, 0, -1, 1]);
    $check($s->webKitTransfers === [], 'no page-supplied progress');
    $progress(true, ['transfer', 45, 0, -1, 1]);
    $progress(true, ['transfer', 45, 134217728, 268435456, 1, true]);
    $check(
        $s->webKitTransfers[$id]->received === 134217728 && !$s->controlWebKitDownload($id, 45, 'cancel'),
        'native token checked even for a displayed transfer',
    );
    $check(
        $s->webKitTransfers[$id]->canPause && !$s->controlWebKitDownload($id, 45, 'pause'),
        'no native transfer to pause',
    );
    $progress(true, ['transfer', 45, 134217728, 268435456, 2, false]);
    $check(
        $s->webKitTransfers[$id]->status === MyPHP\DownloadStatus::Paused
        && !$s->controlWebKitDownload($id, 45, 'resume'),
        'no checkpoint to resume',
    );
    $progress(true, ['transfer', 45, 134217728, 268435456, 1, false]);
    // Exercise product resign listeners only. The standalone native fixture
    // supplies simulated UIKit time grants around a real network response.
    $save = App::onDidResignActive($s->saveWebKitWorkspace(...));
    App::activeChanged(false);
    $check($s->webKitTransfers[$id]->id === 45 && $s->pastDownloads() === [], 'resign cannot save a receipt');
    App::activeChanged(true);
    $save();
    $check($s->webKitTransfers[$id]->received === 134217728, 'activity change preserves the live transfer');
    echo "PASS: simulated resign and return preserve progress but cannot complete a download\n";
    $progress(true, ['transfer', 45, 268435456, 268435456, 3]);
    $check($s->webKitTransfers === [] && $s->pastDownloads() === [], 'wait for export result before recording');
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, false, $receipt);
    $check($s->pastDownloads() === [], 'untrusted receipt rejected');
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, $receipt);
    MyPHP\Platform\iOS\Page::dispatch($view->native()->page->id, true, $receipt);
    $rows = $s->pastDownloads();
    $check(
        count($rows) === 1
        && $rows[0]->name === 'Download.bin'
        && $rows[0]->size === 268435456
        && $rows[0]->url === 'https://example.com'
        && $rows[0]->path === ''
        && $rows[0]->profileId === 'default',
        'one verified receipt without destination or URL secrets',
    );
    echo "PASS: synthetic 256 MiB Files receipt recorded once with host, staging name and verified size\n";
    echo "PASS: download review needs a live native offer and rejects replay\n";
    // Declare a synthetic in-document raster. Do not send any request to
    // a favicon service or rely on the live example site having an icon.
    $page->eval(<<<'JS'
    (() => {
        const c = document.createElement('canvas');
        c.width = c.height = 16;
        c.getContext('2d').fillRect(0,0,16,16);
        const icon = document.createElement('link');
        icon.rel = 'icon';
        icon.href = c.toDataURL('image/png');
        document.head.prepend(icon);
        return true;
    })()
    JS);
    $icons = FFI::cdef('int fixture_read_icon(int page_id);');
    $check($icons->fixture_read_icon($view->native()->page->id) === 1, 'isolated favicon subscription');
    RunLoop::await(static fn() => $s->tabs->active()['favicon'] !== null, 5);
    $check($s->tabs->active()['faviconPng'] === null, 'no persistent favicon bytes');
    echo "PASS: inline PNG favicon delivered to this tab only\n";
    // Script clicks intentionally demonstrate that a native action is not
    // permission. No frame or popup may spend the user’s tab budget.
    $page->eval(<<<'JS'
    (() => {
        const a = document.createElement('a');
        a.href = 'https://example.com/?review';
        a.target = '_blank';
        document.body.append(a);
        a.click();
        return true;
    })()
    JS);
    RunLoop::await(static fn() => $s->linkOffer !== null, 4);
    $offer = $s->linkOffer;
    $check($offer['new'] && count($s->tabs->items) === 1 && !$s->addressPanelVisible(), 'no automatic popup or focus');
    $s->reviewLink($offer);
    RunLoop::await(static fn() => $s->addressPanelVisible(), 3);
    $check($s->address === $offer['url'] && $s->linkOffer === null && count($s->tabs->items) === 1, 'review only');
    $s->chooseAddressSuggestion('typed');
    RunLoop::await(static fn() => $s->tabs->selection !== $id || $s->showError, 4);
    $child = $s->activeView() ?? throw new RuntimeException($s->error);
    $child->native()->place([0, 0, 900, 700], null, 700);
    RunLoop::await(static fn() => $child->page()->url() === $offer['url'] && !$child->page()->isLoading(), 10);
    $check(
        $child !== $view && count($s->tabs->items) === 2 && $page->url() === 'https://example.com/',
        'independent tab',
    );
    $check($s->tabs->active()['favicon'] === null, 'no favicon sharing even at the same origin');
    // No navigation between setting and deleting this synthetic cookie.
    $page->eval(
        "document.cookie='agc_fixture=1; Secure; SameSite=Strict'; localStorage.agc='shared'; sessionStorage.agc='source'; true",
    );
    $check(
        $child
            ->page()
            ->eval(
                "document.cookie.includes('agc_fixture=1') && localStorage.agc==='shared' && !sessionStorage.agc && !window.myphp",
            ) === true,
        'same workspace cookies and local storage, not per-tab state or an app bridge',
    );
    $page->eval("document.cookie='agc_fixture=; Max-Age=0; Secure'; true");
    $s->closeTab($s->tabs->selection);
    $check(
        $page->eval("localStorage.agc==='shared' && !document.cookie.includes('agc_fixture=1')") === true,
        'remaining tab retains its session',
    );
    echo "PASS: shared temporary cookie and storage; separate sessionStorage\n";
    $s->reviewLink($offer);
    $check($s->activeView() === $view && !$s->addressPanelVisible(), 'one-shot link review');
    echo "PASS: cancelled target blank, review, explicit new tab and stale action refusal\n";
    $page->eval(<<<'JS'
    (() => {
        const a = document.createElement('a');
        a.href = 'https://other.invalid/review';
        document.body.append(a);
        a.click();
        return true;
    })()
    JS);
    RunLoop::await(static fn() => $s->linkOffer !== null, 4);
    $check(
        !$s->linkOffer['new']
        && $s->linkOffer['url'] === 'https://other.invalid/review'
        && $s->tabs->displayAddress() === 'https://example.com/',
        'cross-origin link still cancelled',
    );
    $s->reviewLink($s->linkOffer);
    RunLoop::await(static fn() => $s->addressPanelVisible(), 3);
    $check(
        $s->commandPalette->shouldNavigateCurrentTab && $s->address === 'https://other.invalid/review',
        'inspect cross-origin address',
    );
    $s->dismissAddress();
    echo "PASS: cross-origin link offered without automatic navigation\n";
    $commits = new ArrayObject();
    $remove = $page->on('didNavigate', static function (string $url) use ($commits): void {
        $commits[] = $url;
    });
    $root = 'https://example.com/';
    $second = $root . '?second';
    $settled = static function (string $url) use ($s, $page, $view, $check): void {
        RunLoop::await(
            static fn() => (
                $s->tabs->displayAddress() === $url
                && $page->url() === $url
                && !$page->isLoading()
                && !$s->tabs->active()['loading']
            ),
            10,
        );
        $check($s->activeView() === $view && $s->tabs->active()['pendingUrl'] === null, 'retained history view');
    };
    $page->eval("history.replaceState(null, '', '#toolbar=0'); true");
    $settled($root . '#toolbar=0');
    $page->eval("history.replaceState(null, '', '/'); true");
    $settled($root);
    $check(count($commits) === 0, 'same-document address is not a document commit');
    $s->loadInSelectedTab($second);
    $settled($second);
    $check($s->tabs->active()['back'] && !$s->tabs->active()['forward'], 'Back enabled');
    $s->back();
    $settled($root);
    $check($s->tabs->active()['forward'], 'Forward enabled');
    $s->forward();
    $settled($second);
    $s->reload();
    RunLoop::await(static fn() => count($commits) === 4, 10);
    $settled($second);
    $s->back();
    $settled($root);
    $check($commits->getArrayCopy() === [$second, $root, $second, $second, $root], 'real navigation order');
    $host = FFI::cdef('int fixture_process_loss(int page_id);');
    $check($host->fixture_process_loss($view->native()->page->id) === 1, 'simulated process loss');
    RunLoop::await(static fn() => ($s->tabs->active()['loadError']['kind'] ?? '') === 'terminated', 4);
    $check($s->webKitSecuritySymbol() === 'globe', 'no lock on lost content');
    $check(!$s->tabs->active()['showWeb'] && $s->tabs->active()['pendingUrl'] === null, 'no automatic replay');
    $s->retryFailedLoad();
    $s->retryFailedLoad();
    RunLoop::await(static fn() => count($commits) === 6 && $s->tabs->active()['showWeb'], 10);
    $settled($root);
    $check(count($commits) === 6 && $s->tabs->active()['loadError'] === null, 'one explicit recovery');
    $checkScripts($view);
    echo "PASS: $mode native policy on HTTPS before and after recovery\n";
    $remove();
    echo "PASS: exact same-document fragment, Back, Forward, reload, same tab and view\n";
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
    if (getenv('AGC_TEST_IPAD_SEARCH') === '1') {
        // Keep the previous tab's blocking rule in place. No live query
        // or environment value is ever used as search text.
        $s->openTab();
        $results = $s->activeView() ?? throw new RuntimeException($s->error);
        $results->native()->place([0, 0, 900, 700], null, 700);
        $doc = $results->page();
        RunLoop::await(static fn() => $doc->url() === 'about:blank' && !$doc->isLoading(), 5);
        $s->address = '!ddg IANA example domains';
        $s->navigate();
        RunLoop::await(
            static fn() => (
                str_starts_with($doc->url(), 'https://html.duckduckgo.com/html/')
                && !$doc->isLoading()
                && $s->webKitSecuritySymbol() === 'lock.fill'
            ),
            12,
        );
        $check(
            $doc->eval("[...document.links].some(a => a.hostname === 'iana.org' || a.hostname.endsWith('.iana.org'))")
            === true,
            'search results must include a real IANA link, not just a provider or challenge page',
        );
        echo "PASS: explicit HTML keyword search returned an IANA result link\n";
        $s->closeTab($s->tabs->selection);
    }
    $check($page->eval("localStorage.agc==='shared'") === true, 'storage recovered with view');
    foreach ([1, 2] as $round) {
        $private = $s->startPrivateBrowsing() ?? throw new RuntimeException($s->error);
        $privateView = $private->activeView();
        $privateView->native()->place([0, 0, 900, 700], null, 700);
        $secret = $privateView->page();
        RunLoop::await(static fn() => $secret->url() === 'about:blank' && !$secret->isLoading(), 5);
        $check(
            $uploads->fixture_uploads($privateView->native()->page->id) === 0,
            'private file picker remains disabled',
        );
        $private->address = 'example.com';
        $private->navigate();
        RunLoop::await(static fn() => $secret->url() === 'https://example.com/' && !$secret->isLoading(), 10);
        $check(
            $secret->eval("localStorage.getItem('agc') === null && !window.myphp") === true,
            'no regular or prior private data',
        );
        MyPHP\Platform\iOS\Page::dispatch($privateView->native()->page->id, true, $candidate);
        $check($private->linkOffer === null, 'private file export remains disabled');
        MyPHP\Platform\iOS\Page::dispatch($privateView->native()->page->id, true, $receipt);
        $check($private->pastDownloads() === [] && count($s->pastDownloads()) === 1, 'private receipts never recorded');
        $checkScripts($privateView);
        $secret->eval("localStorage.agc = 'private'; true");
        $s->clearWebKitData();
        $private->clearWebKitData();
        $check(
            !$privateView->isDestroyed()
            && $secret->eval("localStorage.agc === 'private'") === true
            && $page->eval("localStorage.agc === 'shared'") === true,
            'private workspace prevents stale reset',
        );
        $check($page->eval("localStorage.agc==='shared'") === true, 'no changes to regular session');
        if ($round === 1) {
            $private->openTab();
            $private->endPrivateBrowsing();
        } else {
            $private->closeTab($private->tabs->selection);
        }
        $check(
            $secret->isDestroyed() && $window->webViewList() === [$view] && $s->activeView() === $view,
            'release private pages only',
        );
    }
    echo "PASS: separate private data, bulk close, fresh private re-entry, last close and regular continuity\n";
    $s->closeTab($id);
    $s->openTab();
    $fresh = $s->activeView()->page();
    RunLoop::await(static fn() => $fresh->url() === 'about:blank' && !$fresh->isLoading(), 5);
    $s->address = 'example.com';
    $s->navigate();
    RunLoop::await(static fn() => $fresh->url() === 'https://example.com/' && !$fresh->isLoading(), 10);
    $check($fresh->eval("localStorage.getItem('agc') === null") === true, 'fresh session after final close');
    echo "PASS: last tab retired website data\n";
    $fresh->eval("document.cookie='agc_reset=1; Secure; SameSite=Strict'; localStorage.agc='discard'; true");
    $check(
        $fresh->eval("document.cookie.includes('agc_reset=1') && localStorage.agc === 'discard'") === true,
        'reset fixture seeded',
    );
    $old = $s->activeView();
    $s->openTab(background: true);
    $s->clearWebKitData();
    $check($old->isDestroyed() && count($s->tabs->items) === 1, 'regular reset also releases hidden views');
    $clean = $s->activeView()->page();
    RunLoop::await(static fn() => $clean->url() === 'about:blank' && !$clean->isLoading(), 5);
    $s->address = 'example.com';
    $s->navigate();
    RunLoop::await(static fn() => $clean->url() === 'https://example.com/' && !$clean->isLoading(), 10);
    $check(
        $clean->eval("!document.cookie.includes('agc_reset=1') && localStorage.getItem('agc') === null") === true,
        'fresh website store after reset',
    );
    echo "PASS: explicit reset retired regular tabs, cookies and localStorage\n";
    $clean->loadHTML(<<<'HTML'
    <!doctype html><title>Content policy fixture</title>
    <button onclick="this.dataset.ran='yes'">Test</button>
    <script>document.body.dataset.inline='yes';</script>
    HTML);
    RunLoop::await(static fn() => $clean->url() === 'about:blank' && !$clean->isLoading(), 5);
    $ran = $clean->eval(<<<'JS'
    (() => {
        const button = document.querySelector('button');
        button.click();
        return [document.body.dataset.inline === 'yes', button.dataset.ran === 'yes'];
    })()
    JS);
    $check($ran === [$scriptsEnabled, $scriptsEnabled], 'parser-owned content policy: ' . json_encode($ran));
    echo "PASS: $mode parser-owned inline and click checks after website reset\n";
    $s->closeTab($s->tabs->selection);
    App::later(static function () use ($s, $check, $window): void {
        $check($window->webViewList() === [], 'no surviving pages');
        $s->windowClosed();
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
