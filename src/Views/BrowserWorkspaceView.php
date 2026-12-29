<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\UI\{Context, Node};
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
        if ($c->runtime !== null) {
            $s->advanceSpaceSpring($c->runtime);
        }
        // The pre-integration SDK exposes the same window flag only on Runtime.
        $touch = $env->supportsTouch ?? $c->runtime->touch;
        // Only the next presentation uses this preference. Never move an open sheet.
        $s->prefersSettingsWindow = method_exists($env, 'prefersAuxiliaryWindow')
            ? $env->prefersAuxiliaryWindow()
            : !$touch;
        $node = ($this->compose)($env, $touch)->render($c, $env);
        if ($s->canUseWorkspaceCommands()) {
            $regular = $s->profiles->webKitWorkspace && $s->canUsePadCommands();
            foreach (BrowserShortcuts::bindings($regular, $s->profiles->shortcuts()) as [$key, $mods, $action]) {
                if ($c->shortcut($key, $mods)) {
                    if ($action === 'close_tab') {
                        $s->requestCloseTab();
                    } else {
                        $id = $s->tabs->selection;
                        App::later(fn() => $s->runWorkspaceCommand($id, $action));
                    }
                    break;
                }
            }
        }
        return $node;
    }
}
