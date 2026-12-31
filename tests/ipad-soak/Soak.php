<?php

declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, RunLoop};

// Only the disposable diagnostic projects include this entry. No test route in the app.
return static function (BrowserState $state): void {
    $rounds = (int) getenv('AGC_SOAK_ROUNDS');
    $mode = getenv('AGC_SOAK_MODE');
    $single = in_array($mode, ['render', 'draft', 'idle'], true);
    $input = in_array($mode, ['input', 'draft'], true);
    $background = getenv('AGC_SOAK_BACKGROUND') === '1';
    $timed = getenv('AGC_TAB_MEMORY') === '1';
    $smoke = $timed && getenv('AGC_TAB_MEMORY_SMOKE') === '1';
    $folder = sys_get_temp_dir() . '/' . getenv('AGC_SOAK_ID');
    $metrics = FFI::cdef('
        int myphp_ext_soak_trips(void);
        void myphp_ext_soak_keyboard(uint32_t values[3]);
        int myphp_ext_soak_memory(uint64_t values[6]);
        int myphp_ext_soak_input(int step, const char *url);
    '
    . (
        $timed
            ? '
        void myphp_ext_soak_keep_awake(void);
        void myphp_ext_input_memory_finish(int status);
    ' : ''
    ));
    $memory = $metrics->new('uint64_t[6]');
    $views = new WeakMap();
    $pages = new WeakMap();
    $write = static function (array $data) use ($folder, $timed, $smoke): void {
        $evidence = $timed ? ['timeNs' => hrtime(true), 'smoke' => $smoke] : [];
        if (
            file_put_contents(
                $folder . '/events.jsonl',
                json_encode(['pid' => getmypid()] + $evidence + $data, JSON_THROW_ON_ERROR) . "\n",
                FILE_APPEND,
            ) === false
        ) {
            throw new RuntimeException('Cannot write soak evidence');
        }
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
        $expect($metrics->myphp_ext_soak_trips() === 0, 'Expected a single foreground scene');
        if ($timed) {
            $expect($mode === 'direct' && $background && $rounds === ($smoke ? 3 : 25), 'Invalid tab memory workload');
            $metrics->myphp_ext_soak_keep_awake();
        }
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
            $folder,
            $background,
            $single,
            $timed,
            $rounds,
        ): void {
            $count = !$single && $phase === 'full' ? 12 : 1;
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
            $keyboard = $metrics->new('uint32_t[3]');
            $metrics->myphp_ext_soak_keyboard($keyboard);
            $text = App::text();
            $system = $text->textSystem();
            $engine = $system->engine;
            // Inspect cache cardinalities only, never copy or export user text.
            $ct = new ReflectionProperty($engine, 'ct');
            $write([
                'trips' => $metrics->myphp_ext_soak_trips(),
                'keyboardShows' => $keyboard[0],
                'minHeight' => $keyboard[1],
                'maxHeight' => $keyboard[2],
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
                'defaultUsed' => $memory[4],
                'defaultBlocks' => $memory[5],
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
            // The device transport only contacts the host for the requested scene changes.
            $trip = $phase === 'full' || $phase === 'idle300';
            $idleHandoff = $phase === 'return' && $round === $rounds;
            if ($timed ? $trip || $idleHandoff : $phase !== 'full' || $background) {
                $ack = $folder . '/' . $round . '-' . $phase;
                if ($timed) {
                    $marker = $folder . '/ready-' . $round . '-' . $phase;
                    $expect(
                        file_put_contents($marker . '.part', "ready\n") === 6 && rename($marker . '.part', $marker),
                        'Cannot publish scene checkpoint',
                    );
                }
                // CoreDevice can still inspect the destination after the app has read it.
                // Timed acknowledgements are immutable and scoped to this run and checkpoint.
                $acknowledged = static fn() => is_file($ack) && (!$timed || file_get_contents($ack) === "resume\n");
                $deadline = hrtime(true) + ($timed ? 60_000_000_000 : 15_000_000_000);
                while (!$acknowledged() && hrtime(true) < $deadline) {
                    App::sleep(0.05);
                }
                $expect($acknowledged(), 'Missing or incomplete footprint acknowledgement');
                if (!$timed) {
                    unlink($ack);
                }
                if ($trip) {
                    $expected = $phase === 'full' ? $round + 1 : ($background ? $round + 2 : 1);
                    $deadline = hrtime(true) + 8_000_000_000;
                    while ($metrics->myphp_ext_soak_trips() !== $expected && hrtime(true) < $deadline) {
                        App::sleep(0.1);
                    }
                    $trips = $metrics->myphp_ext_soak_trips();
                    $expect($trips === $expected, "Expected {$expected} reactivations, got {$trips}");
                }
            }
        };
        for ($round = 0; $round <= $rounds; $round++) {
            $roundStart = hrtime(true);
            for ($i = 1; $i <= 11; $i++) {
                $url = 'https://' . ($i % 2 ? 'example.org' : 'example.com') . '/#' . $i;
                if ($mode === 'idle') {
                    App::sleep(0.6);
                    continue;
                }
                if ($mode === 'render') {
                    // Repaint the sidebar with a fixed vocabulary; no extra page or keyboard.
                    for ($tick = 0; $tick < 30; $tick++) {
                        $state->tabs->titleChanged($first, ($tick % 2) === 0 ? 'Example' : 'Example Domain');
                        App::sleep(0.02);
                    }
                    continue;
                }
                if ($mode !== 'direct') {
                    $state->requestNewTab();
                    App::sleep(0.4);
                    $expect($state->draftNewTab && $state->addressPanelVisible(), 'Missing new tab draft');
                    if ($input) {
                        $expect($metrics->myphp_ext_soak_input(1, null) === 1, 'Cannot start marked text');
                        App::sleep(0.1);
                        $expect($metrics->myphp_ext_soak_input(2, $url) === 1, 'Cannot commit marked text');
                        RunLoop::await(static fn() => $state->address === $url, 2);
                        $expect($state->address === $url, 'Native input diverged from the draft');
                    } else {
                        $state->address = $url;
                    }
                    App::sleep(0.1);
                    if ($mode === 'draft') {
                        $state->dismissAddress();
                        App::sleep(0.4);
                        $expect(!$state->draftNewTab && !$state->addressPanelVisible(), 'Draft did not close');
                        continue;
                    }
                    $state->navigate();
                    RunLoop::await(static fn() => !$state->draftNewTab, 3);
                } else {
                    $state->openTab($url);
                }
                $load($url);
                App::sleep(0.1);
            }
            if ($mode === 'idle') {
                $state->window->invalidate();
                App::sleep(0.2);
            }
            $report($round, 'full');
            if ($background) {
                App::sleep(0.8);
            }
            if ($single) {
                $state->window->invalidate();
            } else {
                for ($i = 0; $i < 11; $i++) {
                    $state->closeTab($state->tabs->selection);
                    App::sleep(0.1);
                }
            }
            App::sleep(0.8);
            if ($input) {
                $expect($metrics->myphp_ext_soak_input(0, null) === 1, 'Editor still active after submission');
            }
            if ($timed && !$smoke) {
                App::sleep(max(0.0, 60.0 - ((hrtime(true) - $roundStart) / 1e9)));
            }
            $report($round, 'return');
        }
        if (getenv('AGC_SOAK_RECOVERY') === '1') {
            $start = hrtime(true);
            if ($timed) {
                $report($rounds, 'idleStart');
            }
            foreach ([60 => $smoke ? 3 : 60, 300 => $smoke ? 8 : 300] as $label => $delay) {
                App::sleep(max(0.0, $delay - ((hrtime(true) - $start) / 1e9)));
                $report($rounds, 'idle' . $label);
            }
            App::sleep(1.5);
            $report($rounds, 'resumed');
        }
        $write(['done' => $rounds]);
        $status = 0;
    } catch (Throwable $e) {
        $write([
            'error' => $e::class . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ': ' . $e->getMessage(),
        ]);
        $status = 1;
    }
    if ($timed) {
        if (!rename($folder . '/events.jsonl', $folder . '/finished.jsonl')) {
            throw new RuntimeException('Cannot publish completed tab memory evidence');
        }
        $metrics->myphp_ext_input_memory_finish($status);
    }
};
