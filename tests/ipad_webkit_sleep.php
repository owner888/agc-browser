<?php

declare(strict_types=1);

// Deliver UIKit delegate events on a disposable simulator host. No induced device pressure.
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

    $dir = sys_get_temp_dir() . '/agc-sleep-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $s = new BrowserState(BrowserProfiles::iPad($dir), preview: $preview);
    $s->setIdleUnloadMinutes(0);
    $s->window = $window;
    $s->startWebKitWorkspace();
    if ($s->tabs->items || $window->webViewList()) {
        throw new RuntimeException('Empty startup allocated a page');
    }
    $s->openTab();
    $host = FFI::cdef('void fixture_memory_warning(void); int fixture_page_press(int page_id);');
    $check = static function (bool $ok, string $msg): void {
        if (!$ok)
            throw new RuntimeException($msg);
    };
    $timer = new ReflectionProperty($s, 'idleTimer');
    $check($timer->getValue($s) === null, 'Never at startup');
    $s->setIdleUnloadMinutes(15);
    $id = $timer->getValue($s);
    $check($id > 0, 'enable idle checks from Never');
    $s->setIdleUnloadMinutes(30);
    $check($timer->getValue($s) === $id, 'one check even after a threshold change');
    $s->setIdleUnloadMinutes(0);
    $check($timer->getValue($s) === null, 'Never cancels the pending check');
    $s->setIdleUnloadMinutes(30);
    $check($timer->getValue($s) > $id, 'reenable schedules a new check');
    echo "PASS: idle timer starts, stays single, cancels and rearms\n";
    $first = $s->tabs->selection;
    $url = 'https://example.com/';
    $initial = $s->activeView();
    $initial->native()->place([0, 0, 900, 700], null, 700);
    RunLoop::await(static fn() => !$initial->page()->isLoading() && $initial->page()->url() === 'about:blank', 6);
    $s->address = 'example.com';
    $s->navigate();
    $ready = static fn() => (
        ($s->tabs->items[$first]['url'] ?? '') === $url
        && !$s->tabs->items[$first]['loading']
        && ($s->tabs->items[$first]['title'] ?? '') === 'Example Domain'
        && $s->isTabLoaded($first)
    );
    RunLoop::await($ready, 18);
    $check($ready() && !$s->unloadTab($first), 'visible page stays');
    $s->openTab();
    $second = $s->tabs->selection;
    $active = $s->activeView();
    $active->native()->place([0, 0, 900, 700], null, 700);
    $s->splitLeftId = $first;
    $s->splitRightId = $second;
    $check(!$s->unloadTab($first), 'split pane protected');
    $s->exitSplit();
    $told = new ArrayObject();
    $remove = App::onMemoryPressure(static function ($level) use ($told): void {
        $told[] = $level;
    });
    $host->fixture_memory_warning();
    RunLoop::await(static fn() => count($told) > 0, 4);
    $check($told->getArrayCopy() === [MyPHP\MemoryPressure::Warning], 'warning delivered');
    $remove();
    $check(
        !$s->isTabLoaded($first)
        && $initial->isDestroyed()
        && $s->activeView() === $active
        && count($window->webViewList()) === 1,
        'warning retires one untouched view',
    );
    echo "PASS: UIKit warning, split protected, visible identity retained, 2 views to 1\n";
    $s->tabs->selection = $first;
    $s->selectionChanged();
    RunLoop::await($ready, 18);
    $reloaded = $s->activeView();
    $check($ready() && $reloaded !== $initial && $reloaded->page()->url() === $url, 'wake stable row, fresh page');
    $s->tabs->selection = $second;
    $s->selectionChanged();
    $s->touchTab($first, 1);
    if (getenv('AGC_TEST_IDLE_TICK') === '1') {
        // Use the production minute tick with one backdated visit, not an injected timer callback.
        $before = $timer->getValue($s);
        $s->touchTab($first, (hrtime(true) / 1e9) - 1800);
        RunLoop::await(static fn() => !$s->isTabLoaded($first), 70);
        $check(!$s->isTabLoaded($first) && $s->activeView() === $active && $timer->getValue($s) > $before, 'idle tick');
        echo "PASS: wall-clock idle tick, active page retained and next check scheduled\n";
    } else {
        $check($s->hibernateIdleTabs(2) === 0 && $s->hibernateIdleTabs(2000) === 1, 'idle deadline');
    }
    $s->tabs->selection = $first;
    $s->selectionChanged();
    RunLoop::await($ready, 18);
    $check($ready(), 'second wake');
    $s->activeView()->native()->place([0, 0, 900, 700], null, 700);
    // A round trip orders UIKit placement before the direct delegate call.
    $check($s->activeView()->page()->eval('document.title') === 'Example Domain', 'visible placement barrier');
    $presses = new ArrayObject();
    $s->activeView()->page()->on('mouseDown', static fn() => $presses->append(1));
    $check($host->fixture_page_press($s->activeView()->native()->page->id) === 1, 'native press');
    $s->tabs->selection = $second;
    $s->selectionChanged();
    $warning = new ArrayObject();
    $stop = App::onMemoryPressure(static function ($level) use ($warning): void {
        $warning[] = $level;
    });
    $host->fixture_memory_warning();
    RunLoop::await(static fn() => count($warning) > 0, 4);
    $check(count($presses) === 1, 'touch reached the page before release');
    $check(
        count($warning) === 1 && count($told) === 1 && $s->isTabLoaded($first),
        'listener removed, touched page protected',
    );
    $stop();
    echo "PASS: wake twice, idle deadline, touch exclusion and observer removal\n";
    $firstTouched = $s->viewForTab($first);
    $s->tabs->selection = $first;
    $s->selectionChanged();
    for ($i = 0; $i < 13; ++$i) {
        $s->openTab();
    }
    $check(count($s->tabs->items) === 15, 'fifteen ordinary rows');
    $bounded = static fn() => count($window->webViewList()) <= WebKitPreview::LIVE_TARGET;
    RunLoop::await($bounded, 8);
    $check(
        $bounded() && !$s->isTabLoaded($second) && $s->viewForTab($first) === $firstTouched,
        'trim blank before touched',
    );
    $s->tabs->selection = $second;
    $s->selectionChanged();
    $new = $s->activeView();
    $check($new && $new !== $active && $active->isDestroyed(), 'recreate a bundled page under the same tab key');
    $new->native()->place([0, 0, 900, 700], null, 700);
    $finished = new ArrayObject();
    $new->page()->on('didFinishLoad', static fn() => $finished->append(true));
    RunLoop::await(static fn() => count($finished) > 0 && $bounded(), 6);
    $check($new->page()->eval('document.title') === 'New Tab' && $bounded(), 'new bundled page loaded within budget');
    printf(
        "PASS: %d rows, %d live views after blank wake, touched view unchanged\n",
        count($s->tabs->items),
        count($window->webViewList()),
    );
    $peak = count($window->webViewList());
    $start = hrtime(true);
    for ($n = 15; $n < WebKitPreview::WORKSPACE_LIMIT; ++$n) {
        $s->openTab();
        $peak = max($peak, count($window->webViewList()));
    }
    $ids = array_keys($s->tabs->items);
    $selected = $s->tabs->selection;
    $s->openTab();
    $check(
        count($ids) === 48
        && !$s->canOpenTab()
        && $ids === array_keys($s->tabs->items)
        && $s->tabs->selection === $selected,
        'refuse the forty-ninth tab without changing selection',
    );
    RunLoop::await($bounded, 8);
    printf(
        "Burst: %d rows, peak %d attached, settled %d, %.0f ms\n",
        count($ids),
        $peak,
        count($window->webViewList()),
        (hrtime(true) - $start) / 1e6,
    );
    $check($peak <= WebKitPreview::LIVE_TARGET && $bounded(), 'burst respects the attached view target');
    $check($s->viewForTab($first) === $firstTouched, 'full workspace protects touched document');
    $early = $ids[15];
    $check(!$s->isTabLoaded($early) && !$s->tabs->items[$early]['loading'], 'discarded start has no pending spinner');
    $s->tabs->selection = $early;
    $s->selectionChanged();
    $wake = $s->activeView();
    $settled = static fn() => $wake->page()->url() === 'about:blank' && !$wake->page()->isLoading();
    RunLoop::await($settled, 6);
    $check(
        $settled()
        && $wake->page()->eval('document.title') === 'New Tab'
        && $s->ownsWebKitView($early, $wake)
        && $bounded(),
        'late events cannot replace a reopened start',
    );
    // Retire the last batch without pumping the event queue first.
    $s->closeTab($ids[20]);
    $s->closeTab($ids[21]);
    $s->openTab($url);
    $remote = $s->tabs->selection;
    $s->openTab();
    $check($s->isTabLoaded($remote) && $s->tabs->items[$remote]['pendingUrl'] === $url, 'protect pending HTTPS');
    echo "PASS: 48-tab burst, admission limit, early wake, original page and pending HTTPS\n";
    $s->tabs->selection = '';
    foreach (array_keys($s->tabs->items) as $id) {
        $s->closeTab($id);
    }
    $check($window->webViewList() === [], 'all pages detached');
    $s->windowClosed();
    $check($timer->getValue($s) === null, 'close cancels the idle check');
    foreach (glob($dir . '/*') as $path)
        unlink($path);
    rmdir($dir);
    echo "PASS: iOS WebKit Embed fixture\n";
    PhoneHost::stop();
});
App::run();
