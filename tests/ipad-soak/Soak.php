<?php

declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, RunLoop};

// Only the disposable simulator project includes this entry. No test route in the app.
return static function (BrowserState $state): void {
    $rounds = (int) getenv('AGC_SOAK_ROUNDS');
    $mode = getenv('AGC_SOAK_MODE');
    $metrics = FFI::cdef('
        int myphp_ext_soak_memory(uint64_t values[4]);
        int myphp_ext_soak_input(int step, const char *url);
    ');
    $memory = FFI::new('uint64_t[4]');
    $views = new WeakMap();
    $pages = new WeakMap();
    $write = static function (array $data): void {
        file_put_contents(
            sys_get_temp_dir() . '/agc-soak.jsonl',
            json_encode(['pid' => getmypid()] + $data, JSON_THROW_ON_ERROR) . "\n",
            FILE_APPEND,
        );
    };
    $expect = static function (bool $ok, string $message): void {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    };
    $load = static function (string $url) use ($state, $views, $pages, $expect): void {
        $view = $state->activeView() ?? throw new RuntimeException('Missing active view');
        $id = $state->tabs->selection;
        $expect(!isset($views[$view]), 'Expected a new view');
        $views[$view] = $pages[$view->page()] = true;
        $ready = static fn() => (
            !$state->tabs->items[$id]['loading']
            && $state->tabs->items[$id]['title'] === 'Example Domain'
            && $view->page()->url() === $url
        );
        RunLoop::await($ready, 15);
        $expect($ready(), 'HTTPS navigation failed');
    };
    try {
        $expect(
            $state->allowsWebNavigation() && !$state->tabs->items && !$state->showError,
            'Expected empty online workspace',
        );
        if ($state->onboardingVisible) {
            $state->completeOnboarding();
        }
        $state->openTab('https://example.com/');
        $load('https://example.com/');
        $first = $state->tabs->selection;
        $original = WeakReference::create($state->activeView());
        $report = static function (int $round, string $phase) use (
            $state,
            $views,
            $pages,
            $write,
            $expect,
            $first,
            $original,
            $metrics,
            $memory,
        ): void {
            $count = $phase === 'full' ? 12 : 1;
            $expect(
                count($state->tabs->items) === $count && count($state->window->webViewList()) === $count,
                'Unexpected mount count',
            );
            $expect(count($views) === $count && count($pages) === $count, 'Unexpected wrapper lifetime');
            $expect(!$state->showError && !$state->addressPanelVisible(), 'Unexpected overlay');
            if ($count === 1) {
                $expect(
                    $state->tabs->selection === $first
                    && $original->get() === $state->activeView()
                    && $state->activeView()->page()->url() === 'https://example.com/',
                    'Wrong survivor',
                );
            }
            $expect($metrics->myphp_ext_soak_memory($memory) === 1, 'Cannot sample physical footprint');
            $text = App::text();
            $system = $text->textSystem();
            $engine = $system->engine;
            // Inspect cache cardinalities only, never copy or export user text.
            $ct = new ReflectionProperty($engine, 'ct');
            $write([
                'glyphs' => $text->glyphCount(),
                'lines' => $text->lineCount(),
                'atlasResets' => $text->resets,
                'layouts' => count(new ReflectionProperty($system, 'layouts')->getValue($system)),
                'primaryFonts' => count(new ReflectionProperty($engine, 'primary')->getValue($engine)),
                'nativeFonts' => count(new ReflectionProperty($engine, 'native')->getValue($engine)),
                'runFonts' => count(new ReflectionProperty($ct->getValue($engine), 'runFonts')->getValue($ct->getValue(
                    $engine,
                ))),
                'round' => $round,
                'physical' => $memory[0],
                'mallocUsed' => $memory[1],
                'mallocCapacity' => $memory[2],
                'mallocBlocks' => $memory[3],
                'phase' => $phase,
                'time' => microtime(true),
                'frames' => $state->window->runtime->frameNumber,
                'mounted' => $count,
                'views' => count($views),
                'pages' => count($pages),
                'php' => memory_get_usage(),
                'reserved' => memory_get_usage(true),
                'gc' => gc_status()['collected'],
            ]);
            // Keep the survivor in place until the host finishes the region snapshot.
            if ($phase !== 'full') {
                $ack = sys_get_temp_dir() . '/soak-' . getmypid() . '/' . $round . '-' . $phase;
                // A file write from the host does not notify the MyPHP run loop.
                $deadline = hrtime(true) + 15_000_000_000;
                while (!is_file($ack) && hrtime(true) < $deadline) {
                    App::sleep(0.05);
                }
                $expect(is_file($ack), 'Missing footprint acknowledgement');
                unlink($ack);
            }
        };
        for ($round = 0; $round <= $rounds; $round++) {
            for ($i = 1; $i <= 11; $i++) {
                $url = 'https://' . ($i % 2 ? 'example.org' : 'example.com') . '/#' . $i;
                if ($mode !== 'direct') {
                    $state->requestNewTab();
                    App::sleep(0.4);
                    $expect($state->draftNewTab && $state->addressPanelVisible(), 'Missing new tab draft');
                    if ($mode === 'input') {
                        $expect($metrics->myphp_ext_soak_input(1, null) === 1, 'Cannot start marked text');
                        App::sleep(0.1);
                        $expect($metrics->myphp_ext_soak_input(2, $url) === 1, 'Cannot commit marked text');
                        RunLoop::await(static fn() => $state->address === $url, 2);
                        $expect($state->address === $url, 'Native input diverged from the draft');
                    } else {
                        $state->address = $url;
                    }
                    App::sleep(0.1);
                    $state->navigate();
                    RunLoop::await(static fn() => !$state->draftNewTab, 3);
                } else {
                    $state->openTab($url);
                }
                $load($url);
                App::sleep(0.1);
            }
            $report($round, 'full');
            for ($i = 0; $i < 11; $i++) {
                $state->closeTab($state->tabs->selection);
                App::sleep(0.1);
            }
            App::sleep(0.8);
            if ($mode === 'input') {
                $expect($metrics->myphp_ext_soak_input(0, null) === 1, 'Editor still active after submission');
            }
            $report($round, 'return');
        }
        $write(['done' => $rounds]);
    } catch (Throwable $e) {
        $write([
            'error' => $e::class . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ': ' . $e->getMessage(),
        ]);
    }
};
