<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Persisted ordinary tab metadata for lazy session restore. Never stores renderer handles or private tabs. */
#[Model, Unique(['tabKey'])]
final class BrowserSessionRecord
{
    use PersistentModel;

    public function __construct(
        public string $tabKey,
        public string $spaceId,
        public string $url,
        public string $title,
        public int $position,
        public bool $selected = false,
        /** The tab's back list and page, JSON of Page::navigationHistory()'s shape cut after the page shown, '' for none. */
        public string $history = '',
    ) {}
}
