<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Index, Model, PersistentModel, Unique};

/** Local browsing history entry, strictly scoped to a persistent Profile. Never recorded in Private windows. */
#[Model, Unique(['entryId']), Index(['profileId', 'lastVisited'], ['profileId', 'url'])]
final class BrowserHistoryRecord
{
    use PersistentModel;

    public function __construct(
        public string $entryId,
        public ?string $profileId,
        public string $url,
        public string $title,
        public int $visitCount,
        public int $lastVisited,
    ) {}
}
