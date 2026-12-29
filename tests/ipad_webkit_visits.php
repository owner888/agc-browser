<?php

declare(strict_types=1);

use AgcBrowser\{BrowserState, IPad\WebKitPreview};
use MyPHP\{RunLoop, Window};

// Optional online capacity probe for ipad_webkit_restore.php. Use the same cacheable
// example document with distinct fragments, not 48 different servers or parallel requests.
return static function (Closure $open, Window $window, Closure $check): void {
    $s = $open();
    $s->setRestoreSession(true);
    $urls = [];
    $peak = 0;
    $refs = [];
    $host = FFI::cdef('int fixture_observe_isolated(void);');
    $baseline = $host->fixture_observe_isolated();
    $started = hrtime(true);
    $visit = static function (BrowserState $state, string $url) use ($check): void {
        $id = $state->tabs->selection;
        $view = $state->activeView();
        $view->native()->place([0, 0, 900, 700], null, 700);
        $loaded = static fn() => (
            $state->tabs->items[$id]['loadCommitted']
            && !$state->tabs->items[$id]['loading']
            && $state->tabs->items[$id]['title'] === 'Example Domain'
            && $view->page()->url() === $url
        );
        RunLoop::await(static fn() => $loaded() || $state->tabs->items[$id]['loadError'] !== null, 12);
        $check($loaded() && $view->page()->eval('location.href') === $url, "expected document $url");
    };
    for ($i = 1; $i <= WebKitPreview::WORKSPACE_LIMIT; ++$i) {
        $urls[] = $url = "https://example.com/#agc-$i";
        $s->openTab($url);
        $visit($s, $url);
        $refs[] = WeakReference::create($s->activeView());
        $refs[] = WeakReference::create($s->activeView()->page());
        $check($host->fixture_observe_isolated() === ($baseline + $i), 'host saw every new WebKit view');
        $peak = max($peak, count($window->webViewList()));
        if (($i % 12) === 0) {
            printf(
                "Visits: %d loaded, %d attached, %d PHP bytes\n",
                $i,
                count($window->webViewList()),
                memory_get_usage(),
            );
        }
    }
    $ids = array_keys($s->tabs->items);
    $keys = array_column($s->tabs->items, 'sessionKey');
    $check(count($ids) === 48 && !$s->canOpenTab() && $peak <= WebKitPreview::LIVE_TARGET, 'real visit budget');
    $check(!$s->isTabLoaded($ids[0]) && $s->isTabLoaded($ids[47]), 'oldest retired before newest');
    $released = static fn(WeakReference $ref) => $ref->get() === null;
    gc_collect_cycles();
    $check(
        count(array_filter($refs, $released)) === (2 * (48 - count($window->webViewList()))),
        'sleep releases PHP views and pages',
    );
    $s->tabs->selection = $ids[0];
    $s->selectionChanged();
    $visit($s, $urls[0]);
    $check(count($window->webViewList()) <= WebKitPreview::LIVE_TARGET, 'wake under budget');
    $s->saveWebKitWorkspace();
    foreach ($window->webViewList() as $view) {
        $view->destroy();
    }
    unset($view);
    $s->windowClosed();
    $s = $open();
    $check(
        $window->webViewList() === []
        && $keys === array_column($s->tabs->items, 'sessionKey')
        && $urls === array_column($s->tabs->items, 'url'),
        'all ordered visits restored lazily',
    );
    $s->startWebKitWorkspace();
    $visit($s, $urls[0]);
    $check(count($window->webViewList()) === 1, 'only selected visit mounted');
    gc_collect_cycles();
    $check(array_all($refs, $released), 'no original PHP views or pages survived restoration');
    $s->setRestoreSession(false);
    $s->activeView()->destroy();
    $s->windowClosed();
    $check($open()->tabs->items === [], 'full opt-out');
    printf(
        "PASS: 48 sequential HTTPS tabs, peak %d, first wake, 48 restored, 1 mounted, cleared in %.2f s\n",
        $peak,
        (hrtime(true) - $started) / 1e9,
    );
};
