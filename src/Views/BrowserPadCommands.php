<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\UI\{Context, Key, Node};
use MyPHP\UI\Declarative\{Env, View};

/** Exact masks only: never claim text editing or unmodified typing. */
final class BrowserPadCommands extends View
{
    public function __construct(
        private BrowserState $state,
        private \Closure $compose,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $s = $this->state;
        // Use the split view’s actual placement, including short windows.
        $node = ($this->compose)($c->tabsPlacement() === Context::TABS_BOTTOM)->render($c, $env);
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
