<?php

declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\{App, RunLoop};

return static function (BrowserState $state, string $root): void {
    $mode = getenv('AGC_INPUT_MEMORY_MODE');
    $rounds = (int) getenv('AGC_INPUT_MEMORY_ROUNDS');
    $url = 'https://example.com/';
    $pending = $root . '/input-memory.part';
    $log = static function (array $row) use ($pending, $mode): void {
        $header = ['pid' => getmypid(), 'mode' => $mode, 'timeNs' => hrtime(true), 'unixTime' => microtime(true)];
        $line = json_encode($header + $row, JSON_THROW_ON_ERROR);
        if (file_put_contents($pending, $line . "\n", FILE_APPEND) === false) {
            throw new RuntimeException('Cannot write diagnostic checkpoint');
        }
    };
    $require = static function (bool $ok, string $message): void {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    };
    try {
        $require(in_array($mode, ['held', 'churn'], true) && $rounds >= 1 && $rounds <= 30, 'Invalid workload');
        $probe = FFI::cdef('
            int myphp_ext_soak_trips(void);
            int myphp_ext_soak_input(int step, const char *text);
            int myphp_ext_soak_memory(uint64_t values[6]);
            void myphp_ext_input_memory_watch(void);
            void myphp_ext_input_memory_keyboard(uint32_t values[5]);
            void myphp_ext_input_memory_finish(int status);
        ');
        $memory = $probe->new('uint64_t[6]');
        $keys = $probe->new('uint32_t[5]');
        $require($probe->myphp_ext_soak_trips() === 0, 'Expected one active scene');
        $probe->myphp_ext_input_memory_watch();
        $require(!$state->tabs->items && $state->allowsWebNavigation(), 'Expected a fresh online workspace');
        if ($state->onboardingVisible) {
            $state->completeOnboarding();
        }
        $state->openTab($url);
        $id = $state->tabs->selection;
        $page = $state->activeView()?->page() ?? throw new RuntimeException('Missing fixture page');
        $survives = static fn() => (
            $state->tabs->selection === $id
            && count($state->tabs->items) === 1
            && count($state->window->webViewList()) === 1
            && $state->activeView()?->page() === $page
            && $page->url() === $url
            && !$state->tabs->items[$id]['loading']
            && $state->tabs->items[$id]['title'] === 'Example Domain'
            && !$state->showError
        );
        RunLoop::await($survives, 15);
        $require($survives(), 'Fixture page did not load');
        $keyboard = static function () use ($probe, $keys): int {
            $probe->myphp_ext_input_memory_keyboard($keys);
            return $keys[0];
        };
        $focus = static function (bool $on) use ($state, $probe, $keyboard, $require): void {
            if ($on) {
                $state->requestNewTab();
            } else {
                $state->dismissAddress();
            }
            $ready = static fn() => (
                $state->addressPanelVisible() === $on
                && $state->draftNewTab === $on
                && $keyboard() === (int) $on
                && $probe->myphp_ext_soak_input(0, null) === (int) !$on
            );
            RunLoop::await($ready, 3);
            $require(
                $ready(),
                $on ? 'Expected a docked software keyboard and a focused draft' : 'Keyboard or draft did not close',
            );
        };
        $edit = static function () use ($state, $probe, $keyboard, $require): void {
            $require($keyboard() === 1 && $state->address === '', 'Editor was not ready for the synthetic text');
            $require($probe->myphp_ext_soak_input(1, null) === 1, 'Cannot start marked input');
            App::sleep(0.12);
            $require($probe->myphp_ext_soak_input(2, 'exa') === 1, 'Cannot commit marked input');
            RunLoop::await(static fn() => $state->address === 'exa', 0.4);
            $require($state->address === 'exa', 'Input did not reach the draft');
            App::sleep(0.12);
            $require($probe->myphp_ext_soak_input(3, null) === 1, 'Cannot clear draft with the responder');
            RunLoop::await(static fn() => $state->address === '', 0.4);
            $require($state->address === '', 'Draft did not clear');
        };
        $sample = static function (string $phase, int $step, int $shows, int $hides, bool $visible) use (
            $probe,
            $memory,
            $keys,
            $keyboard,
            $survives,
            $log,
            $require,
        ): void {
            $require($survives() && $probe->myphp_ext_soak_trips() === 0, 'Page or foreground scene changed');
            $require(
                $keyboard() === (int) $visible && $keys[1] === $shows && $keys[2] === $hides,
                'Unexpected keyboard presentation count',
            );
            $require(
                $probe->myphp_ext_soak_memory($memory) === 1 && $memory[0] > 0,
                'Cannot sample physical footprint',
            );
            $log([
                'phase' => $phase,
                'step' => $step,
                'presentations' => $keys[1],
                'dismissals' => $keys[2],
                'showNotifications' => $keys[3],
                'visible' => $visible,
                'keyboardHeight' => $keys[4],
                'physical' => $memory[0],
                'mallocUsed' => $memory[1],
            ]);
        };
        $until = static fn(int $deadline) => App::sleep(max(0.0, ($deadline - hrtime(true)) / 1e9));
        $focus(true);
        $edit();
        $focus(false);
        $sample('warmup', 0, 1, 1, false);
        App::sleep(30);
        $start = hrtime(true);
        $sample('baseline', 0, 1, 1, false);
        for ($step = 1; $step <= $rounds; $step++) {
            $slot = $start + (($step - 1) * 5_000_000_000);
            $separate = $mode === 'churn';
            if ($separate || $step === 1) {
                $focus(true);
            }
            $require(hrtime(true) <= ($slot + 2_500_000_000), 'Keyboard presentation missed its slot');
            $until($slot + 2_500_000_000);
            $edit();
            $held = !$separate && $step < $rounds;
            if (!$held) {
                $focus(false);
            }
            $require(hrtime(true) <= ($slot + 5_000_000_000), 'Edit or dismissal missed its slot');
            $until($slot + 5_000_000_000);
            $shows = $separate ? $step + 1 : 2;
            $hides = $held ? 1 : $shows;
            $sample('round', $step, $shows, $hides, $held);
        }
        $idle = hrtime(true);
        foreach ([30, 60] as $seconds) {
            $until($idle + ($seconds * 1_000_000_000));
            $sample('idle' . $seconds, $rounds, $shows, $hides, false);
        }
        $log(['done' => $rounds]);
        $status = 0;
    } catch (Throwable $error) {
        $log(['error' => $error->getMessage()]);
        $status = 1;
    }
    if (!rename($pending, $root . '/input-memory.jsonl')) {
        throw new RuntimeException('Cannot publish diagnostic evidence');
    }
    if (isset($probe)) {
        $probe->myphp_ext_input_memory_finish($status);
    }
};
