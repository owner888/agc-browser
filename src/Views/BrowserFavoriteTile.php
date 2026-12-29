<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\{Context, Node};
use MyPHP\UI\Declarative\{Env, View};

/** Derive hover from this visible cell, without writing sidebar state as rows scroll under the pointer. */
final class BrowserFavoriteTile extends View
{
    public function __construct(
        private \Closure $content,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $hover = ($env->pointerActive ?? !$c->runtime?->touch) && $c->runtime?->hovered($c->upcomingId());
        return ($this->content)($hover)->render($c, $env);
    }
}
