<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\UI\{Context, Key, Node};
use MyPHP\UI\Declarative\{Env, View};

/** One composition and selection for both split and stacked workspaces. */
final class BrowserWorkspaceView extends View
{
    public function __construct(
        private BrowserState $state,
        private \Closure $compose,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $s = $this->state;
        // The pre-integration SDK exposes the same window flag only on Runtime.
        $touch = $env->supportsTouch ?? $c->runtime->touch;
        // Only the next presentation uses this preference. Never move an open sheet.
        $s->prefersSettingsWindow = method_exists($env, 'prefersAuxiliaryWindow')
            ? $env->prefersAuxiliaryWindow()
            : !$touch;
        $node = ($this->compose)($env, $touch)->render($c, $env);
        // Exact masks only: never claim text editing or unmodified typing.
        if ($s->profiles->webKitWorkspace && $s->canUsePadCommands()) {
            foreach (['1234567890[]=-+sdypgjn', 'tng'] as $shift => $keys) {
                $mods = Key::COMMAND | ($shift ? Key::SHIFT : 0);
                foreach (str_split($keys) as $key) {
                    if ($c->shortcut($key, $mods)) {
                        $id = $s->tabs->selection;
                        App::later(fn() => $s->runPadCommand($id, $shift ? strtoupper($key) : $key));
                        return $node;
                    }
                }
            }
        }
        return $node;
    }
}
