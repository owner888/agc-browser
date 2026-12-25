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
    $s->pageMouseDown($b);
    $s->showFind();
    $s->find->query = 'Preview 6';
    $s->searchFind();
    $s->pageMouseDown($a);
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
    $s->pageMouseDown($b);
    $s->reload($b);
    $s->closeTab($b);
    $s->retryFailedLoad($b);
    $s->pageMouseDown($b);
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
    $s->closeFind(false);
    $s->closeTab($a);
    echo "PASS: concurrent split loads, five resizes, refusal, loss, swap, targeted retry, cancellation and close\n";
};
