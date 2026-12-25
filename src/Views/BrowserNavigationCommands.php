<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\{Context, Node};
use MyPHP\UI\Declarative\{Env, View};

/** The split's own placement determines whether the stack needs room for Back. */
final class BrowserNavigationCommands extends View
{
    /** @param list<View> $commands */
    public function __construct(
        private readonly array $commands,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        if ($c->tabsPlacement() === Context::TABS_BOTTOM) {
            return Menu('More', systemImage: 'ellipsis.circle')(...$this->commands)->render($c, $env);
        }
        self::renderAll($c, $env, $this->commands);
        return null;
    }
}
