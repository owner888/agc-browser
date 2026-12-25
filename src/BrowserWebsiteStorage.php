<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Only the iPad catalog knows this consent record. No website data or credentials here. */
#[Model, Unique(['key'])]
final class BrowserWebsiteStorage
{
    use PersistentModel;

    public string $key = 'regular';
    public string $token = '';
    public bool $clearing = false;
}
