<?php
declare(strict_types=1);

// Shared entry for the product and its explicitly packaged lifecycle fixtures.
foreach (['BrowserTabs', 'FindState', 'DownloadStore', 'FaviconCache', 'NavigationInput', 'BrowserRouting', 'BrowserContentBlocker', 'BrowserFilterLists', 'BrowserBoosts', 'BrowserExtensions', 'BrowserShortcuts', 'BrowserLinkPreview', 'BrowserMcpClient', 'BrowserLookItUp', 'BrowserTidy', 'BrowserLiveFeeds', 'BrowserAIAssistant', 'BrowserAppIcons', 'BrowserTheme', 'BrowserThemeTexture', 'BrowserPreferences', 'BrowserProfileRecord', 'BrowserSpaceRecord', 'BrowserSavedRecord', 'BrowserSessionRecord', 'BrowserHistoryRecord', 'BrowserDownloadRecord', 'BrowserArchiveRecord', 'BrowserNoteRecord', 'BrowserProfiles', 'BrowserSpaces', 'BrowserSavedItems', 'BrowserSessionTabs', 'BrowserHistory', 'BrowserDownloadHistory', 'BrowserArchive', 'BrowserNotes', 'BrowserImporter', 'BrowserOverlays', 'Views/BrowserSheets', 'Views/BrowserOnboardingView', 'Views/BrowserThemeEditorView', 'Views/BrowserLibraryView', 'Views/BrowserEaselView', 'State/BrowserStateWindowing', 'State/BrowserStateEcosystem', 'State/BrowserStateTools', 'State/BrowserStateOnboardingHistory', 'State/BrowserStateThemeSwipe', 'State/BrowserStateDragDrop', 'State/BrowserStateProfilesPrivacy', 'BrowserState', 'BrowserApplication', 'BrowserDevMcpServer'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
