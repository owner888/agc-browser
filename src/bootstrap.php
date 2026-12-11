<?php
declare(strict_types=1);

// Shared entry for the product and its explicitly packaged lifecycle fixtures.
foreach (['BrowserTabs', 'FindState', 'DownloadStore', 'FaviconCache', 'NavigationInput', 'BrowserRouting', 'BrowserContentBlocker', 'BrowserBoosts', 'BrowserTheme', 'BrowserThemeTexture', 'BrowserPreferences', 'BrowserProfileRecord', 'BrowserSpaceRecord', 'BrowserSavedRecord', 'BrowserSessionRecord', 'BrowserHistoryRecord', 'BrowserDownloadRecord', 'BrowserArchiveRecord', 'BrowserProfiles', 'BrowserSpaces', 'BrowserSavedItems', 'BrowserSessionTabs', 'BrowserHistory', 'BrowserDownloadHistory', 'BrowserArchive', 'BrowserImporter', 'BrowserState', 'BrowserApplication'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
