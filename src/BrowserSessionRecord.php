<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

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
        /** The Favorite or pinned page the tab showed, '' for an ordinary tab: open at quit, it is open again (its history is the saved page's). */
        public string $savedId = '',
        /** Its place among the tabs last used, 0 the last, -1 for one not used: Arc's launch lists them in that order. */
        public int $recent = -1,
    ) {}
}
