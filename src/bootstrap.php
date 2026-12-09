<?php
declare(strict_types=1);

// Shared entry for the product and its explicitly packaged lifecycle fixtures.
foreach (['BrowserTabs', 'FindState', 'DownloadStore', 'FaviconCache', 'NavigationInput', 'BrowserProfileRecord', 'BrowserSpaceRecord', 'BrowserProfiles', 'BrowserSpaces', 'BrowserState', 'BrowserApplication'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
