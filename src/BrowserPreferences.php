<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Shared regular-window defaults, outside Chromium storage. */
#[Model, Unique(['key'])]
final class BrowserPreferences
{
    use PersistentModel;
    public string $key = 'browser';
    public float $sidebarWidth = 260.0;
}
