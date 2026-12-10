<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};
use MyPHP\Plugins\Sqlite\Blob;

/** A durable favorite or pinned destination. Live renderer IDs are never saved. */
#[Model, Unique(['savedId'])]
final class BrowserSavedRecord
{
    use PersistentModel;
    public ?Blob $favicon = null;
    public ?string $parentId = null;
    public bool $open = true;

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
