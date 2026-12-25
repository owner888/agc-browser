<?php

declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{RunLoop, Window};

// Included only by ipad_webkit_smoke.php, after its four single-page probes.
return static function (BrowserState $s, Window $window, FFI $host, Closure $check): void {
    $s->openTab();
    $s->openNewTabInSplit();
    $s->dismissToast();
    $a = $s->splitLeftId;
    $b = $s->splitRightId;
    $left = $s->viewForTab($a);
    $right = $s->viewForTab($b);
    $check($left !== $right && $s->activeView() === $left && count($window->webViewList()) === 2, 'two split views');
    $stats = [];
    foreach ([$a => $left, $b => $right] as $id => $view) {
        $stat = $stats[$id] = (object) ['loads' => [], 'commits' => 0, 'finishes' => 0];
        $view->page()->on('loadingChanged', static function (bool $loading) use ($stat): void {
            $stat->loads[] = $loading;
        });
        $view->page()->on('didNavigate', static fn() => $stat->commits++);
        $view->page()->on('didFinishLoad', static fn() => $stat->finishes++);
    }
    $left->native()->place([0, 0, 500, 700], null, 700);
    $right->native()->place([510, 0, 500, 700], null, 700);
    RunLoop::await(static fn() => $stats[$a]->finishes && $stats[$b]->finishes, 5);
    foreach ($stats as $id => $stat) {
        $tab = $s->tabs->items[$id];
        $check(
            in_array(true, $stat->loads, true)
            && end($stat->loads) === false
            && $stat->commits === 1
            && $stat->finishes === 1
            && $tab['loadCommitted']
            && !$tab['loading']
            && !$tab['loadError'],
            'each concurrent split load settles independently',
        );
    }
    $left->page()->eval("document.querySelector('details').open = true");
    $right->page()->eval("document.querySelector('details').open = true");
    $read = static fn($view) => $view->page()->eval(
        "[document.title, document.querySelector('details').open, document.documentElement.clientWidth]",
    );
    // Native placement, not an application window or an OS rotation.
    $s->splitFraction = 0.8;
    foreach ([[1032, 1376], [1376, 1032], [360, 640], [320, 640], [1032, 1376]] as [$w, $h]) {
        $lw = (int) $s->splitLeftWidth($w - 30);
        $rw = $w - 30 - $lw;
        $left->native()->place([10, 0, $lw, $h], null, $h);
        $right->native()->place([$lw + 20, 0, $rw, $h], null, $h);
        $until = microtime(true) + 3;
        do {
            $l = $read($left);
            $r = $read($right);
        } while (($l[2] !== $lw || $r[2] !== $rw) && microtime(true) < $until);
        $check($l === ['Preview 5', true, $lw] && $r === ['Preview 6', true, $rw], "split DOM and widths at $w");
    }
    // The CLI host calls the real delegate filter without synthesizing
    // UITouch. Only a visible view can activate a pane; DOM input cannot.
    $press = static function ($view) use ($host, $check): void {
        $check($host->fixture_page_press($view->native()->page->id) === 1, 'passive UIKit observer');
    };
    $pressed = (object) ['count' => 0];
    $right->page()->on('mouseDown', static fn() => $pressed->count++);
    $right->page()->eval("document.body.dispatchEvent(new PointerEvent('pointerdown', {bubbles:true}))");
    $right->native()->place(null, null, $h);
    $right->page()->eval('document.title');
    $press($right);
    $right->native()->place([$lw + 20, 0, $rw, $h], null, $h);
    $right->page()->eval('document.title');
    $check($s->activeView() === $left && $pressed->count === 0, 'neither DOM input nor a hidden page selects a pane');
    $press($right);
    RunLoop::await(static fn() => $s->activeView() === $right, 3);
    $check($s->activeView() === $right && $pressed->count === 1, 'native press selects the touching pane once');
    $s->showFind();
    $s->find->query = 'Preview 6';
    $s->searchFind();
    $press($left);
    RunLoop::await(static fn() => $s->activeView() === $left, 3);
    $check($s->find->tab === $a && !$s->find->canAdvance(), 'invalidate previous pane search on selection');
    RunLoop::await(static fn() => $s->find->tab === $a && !$s->find->searching, 3);
    $check($s->find->visible && !$s->find->searching && !$s->find->matches, 'previous result cannot reach new pane');
    $s->find->query = 'Preview 5';
    $s->searchFind();
    RunLoop::await(static fn() => !$s->find->searching, 3);
    $check($s->find->matches === 1, 'selected pane find');
    $refusal = (object) ['code' => null];
    $right->page()->on('didFailLoad', static fn(MyPHP\LoadError $error) => $refusal->code = $error->getCode());
    $right->page()->loadURL('file:///not-a-preview');
    RunLoop::await(static fn() => $refusal->code !== null, 3);
    $check(
        $refusal->code === -1002
        && $s->toast === null
        && $s->tabs->items[$b]['showWeb']
        && $read($right) === ['Preview 6', true, $rw],
        'inactive split pane preserves DOM after refusal',
    );
    $check($host->fixture_process_loss($right->native()->page->id) === 1, 'split loss delegate');
    RunLoop::await(static fn() => $s->tabs->items[$b]['loadError'] !== null, 3);
    $check(
        !$s->tabs->items[$b]['showWeb']
        && $s->tabs->items[$b]['loadError']['kind'] === 'terminated'
        && $s->activeView() === $left
        && $s->find->matches === 1
        && !$s->showError,
        'inactive loss leaves selected pane and search untouched',
    );
    $s->retryFailedLoad($b);
    $s->retryFailedLoad($b);
    $check($s->tabs->items[$b]['loading'] && !$s->tabs->items[$a]['loading'], 'only the retry target loads');
    $s->swapSplitPanes();
    RunLoop::await(static fn() => $stats[$b]->finishes === 2, 4);
    $check(
        $s->splitLeftId === $b
        && $s->viewForTab($b) === $right
        && $s->activeView() === $left
        && $stats[$a]->commits === 1
        && $stats[$b]->commits === 2
        && $stats[$b]->finishes === 2
        && $s->tabs->items[$b]['loadError'] === null
        && $s->find->matches === 1
        && $read($right) === ['Preview 6', false, $rw]
        && $read($left) === ['Preview 5', true, $lw],
        'one recovery follows the tab across a swap, never the position',
    );
    $press($right);
    RunLoop::await(static fn() => $s->activeView() === $right, 3);
    $check($s->activeView() === $right && $pressed->count === 2, 'press after recovery and swap follows the page');
    $s->reload($b);
    $press($right); // Leave one event queued as its page is destroyed.
    $s->closeTab($b);
    $s->retryFailedLoad($b);
    RunLoop::await(static fn() => $s->find->tab === $a && !$s->find->searching, 3);
    $check(
        !$s->isSplit()
        && $s->activeView() === $left
        && $right->isDestroyed()
        && count($window->webViewList()) === 1
        && !isset($s->tabs->items[$b])
        && $s->find->tab === $a
        && $s->find->matches === 1
        && $read($left) === ['Preview 5', true, $lw]
        && $stats[$a]->commits === 1
        && !$s->showError,
        'close during reload and find leaves only the intact survivor',
    );
    $check($pressed->count === 2, 'retired page event discarded');
    echo "PASS: passive split press delegate, DOM and hidden refusal, swapped recovery, queued close\n";
    $s->closeFind(false);
    $s->closeTab($a);
    echo "PASS: concurrent split loads, five resizes, refusal, loss, swap, targeted retry, cancellation and close\n";
};
