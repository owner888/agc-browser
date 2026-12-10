<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Persisted completed/terminated download history for regular windows. Never recorded in Private windows. */
#[Model, Unique(['recordId'])]
final class BrowserDownloadRecord
{
    use PersistentModel;

    public function __construct(
        public string $recordId,
        public string $name,
        public string $path,
        public int $size,
        public string $status,
        public bool $quarantined,
        public int $finishedAt,
    ) {}
}
