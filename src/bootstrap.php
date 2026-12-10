<?php
declare(strict_types=1);

// Shared entry for the product and its explicitly packaged lifecycle fixtures.
foreach (['BrowserTabs', 'FindState', 'DownloadStore', 'FaviconCache', 'NavigationInput', 'BrowserTheme', 'BrowserThemeTexture', 'BrowserPreferences', 'BrowserProfileRecord', 'BrowserSpaceRecord', 'BrowserSavedRecord', 'BrowserSessionRecord', 'BrowserHistoryRecord', 'BrowserDownloadRecord', 'BrowserProfiles', 'BrowserSpaces', 'BrowserSavedItems', 'BrowserSessionTabs', 'BrowserHistory', 'BrowserDownloadHistory', 'BrowserImporter', 'BrowserState', 'BrowserApplication'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
