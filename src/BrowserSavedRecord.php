<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Index, Model, PersistentModel, Unique};
use MyPHP\Plugins\Sqlite\Blob;

/** A durable favorite or pinned destination. Live renderer IDs are never saved. */
#[Model, Unique(['savedId']), Index(['spaceId', 'kind', 'position'])]
final class BrowserSavedRecord
{
    use PersistentModel;

    public ?Blob $favicon = null;
    public ?string $parentId = null;
    public bool $open = true;
    /** The page it last showed and the back list before it, as BrowserSessionRecord::$history; '' for none (it opens at $url). */
    public string $history = '';

    public function __construct(
        public string $savedId,
        public string $spaceId,
        public string $kind,
        public string $url,
        public string $title,
        public int $position,
        ?string $parentId = null,
        bool $open = true,
    ) {
        $this->parentId = $parentId;
        $this->open = $open;
    }
}
