<?php

declare(strict_types=1);

namespace AgcBrowser;

/** In-process reference only; never serialize a tab to an item provider. */
final readonly class BrowserPadDrag
{
    public function __construct(
        public \WeakReference $origin,
        public \WeakReference $page,
        public string $id,
        public string $url,
    ) {}
}
