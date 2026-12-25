<?php

declare(strict_types=1);

use AgcBrowser\{BrowserState, IPad\WebKitPreview};
use MyPHP\{App, RunLoop, Window};
use MyPHP\Platform\PhoneHost;

// Optional bounded stress case for ipad_webkit_smoke.php. The native test
// host also tracks the WKWebViews, delegates and ephemeral stores weakly.
return static function (BrowserState $s, Window $window, Closure $check): void {
    $host = FFI::cdef('int fixture_observe_isolated(void);');
    $refs = [];
    for ($cycle = 1; $cycle <= 2; ++$cycle) {
        $pending = new ArrayObject();
        for ($i = 0; $i < WebKitPreview::TAB_LIMIT; ++$i) {
            $s->openTab();
            $view = $s->activeView() ?? throw new RuntimeException('No active view');
            $view->native()->place([0, 0, 900, 700], null, 700);
            $pending[$i] = true;
            $view->page()->on('didFinishLoad', static fn() => $pending->offsetUnset($i));
            $refs[] = WeakReference::create($view);
            $refs[] = WeakReference::create($view->page());
        }
        unset($view);
        $ids = array_keys($s->tabs->items);
        $s->openTab();
        $check(
            count($ids) === WebKitPreview::TAB_LIMIT
            && $ids === array_keys($s->tabs->items)
            && count($window->webViewList()) === count($ids)
            && !$s->canOpenTab(),
            'capacity protects both the model and native allocation',
        );
        RunLoop::await(static fn() => count($pending) === 0 || $s->showError, 7);
        $check(!$s->showError && count($pending) === 0, 'all isolated documents finished');
        $check($host->fixture_observe_isolated() === ($cycle * count($ids)), 'host witnessed each distinct WebView');
        foreach (array_reverse($ids) as $id) {
            $s->closeTab($id);
        }
        $check($s->tabs->items === [] && $window->webViewList() === [] && $s->canOpenTab(), 'empty after cycle');
        printf("PASS: cycle %d loaded and closed %d isolated tabs\n", $cycle, count($ids));
    }
    App::later(static function () use ($s, $check, $refs): void {
        gc_collect_cycles();
        $check(
            array_all($refs, static fn(WeakReference $ref) => $ref->get() === null),
            'no retained PHP pages or views',
        );
        $s->windowClosed();
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
};
