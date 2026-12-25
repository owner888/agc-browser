<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Index, Model, PersistentModel, Unique};

/** Persisted completed/terminated download history for regular windows. Never recorded in Private windows. */
#[Model, Unique(['recordId']), Index(['finishedAt'])]
final class BrowserDownloadRecord
{
    use PersistentModel;

    /** Where the file came from, without query, fragment or credentials; empty in records made before it was kept. */
    public string $url = '';
    /** When the download started, in milliseconds since the epoch; 0 in records made before it was kept. */
    public int $startedAt = 0;
    /** The profile the download belongs to, as BrowserState::downloadProfile() names it; empty in records made before it was kept. */
    public string $profileId = '';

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
