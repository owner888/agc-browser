<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Present only while the regular iPad workspace saves new visits. */
#[Model, Unique(['key'])]
final class BrowserHistoryConsent
{
    use PersistentModel;

    public string $key = 'regular';
}
