<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Index;
use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

/** Archived ordinary tab entry stored per profile (retained up to 30 days, never in private windows). */
#[Model, Unique(['archiveId']), Index(['profileId', 'archivedAt'])]
final class BrowserArchiveRecord
{
    use PersistentModel;

    public string $archiveId = '';
    public ?string $profileId = null;
    public ?string $spaceId = null;
    public string $url = '';
    public string $title = '';
    public int $archivedAt = 0;

    public function __construct(
        string $archiveId = '',
        ?string $profileId = null,
        ?string $spaceId = null,
        string $url = '',
        string $title = '',
        int $archivedAt = 0,
    ) {
        $this->archiveId = $archiveId;
        $this->profileId = $profileId;
        $this->spaceId = $spaceId;
        $this->url = $url;
        $this->title = $title;
        $this->archivedAt = $archivedAt;
    }

    public function host(): string
    {
        $h = parse_url($this->url, PHP_URL_HOST);
        return is_string($h) ? $h : '';
    }
}
