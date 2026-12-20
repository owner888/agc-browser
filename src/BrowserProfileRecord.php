<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

/** App metadata only; Chromium owns all website data. */
#[Model, Unique(['storeId'])]
final class BrowserProfileRecord
{
    use PersistentModel;

    public string $storeId;
    public string $name;

    public function __construct(string $storeId, string $name)
    {
        $this->storeId = $storeId;
        $this->name = $name;
    }
}
