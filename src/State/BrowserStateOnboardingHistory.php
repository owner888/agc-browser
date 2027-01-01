<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{
    App,
    AuthRequest,
    AuthResponse,
    Clipboard,
    CrashReporter,
    Dialog,
    DownloadEvent,
    DownloadProgress,
    DownloadStatus,
    FileFilter,
    FileSelectionRequest,
    Logger,
    MenuItem,
    MessageOptions,
    OpenDialogOptions,
    PathName,
    PermissionDecision,
    PermissionRequest,
    SaveDialogOptions,
    Shell,
    Window
};
use MyPHP\Plugins\Chromium\{NamedProfileResetResult, Profile};
use MyPHP\UI\Image;
use Throwable;
use WeakReference;

/** History, Onboarding/Import, Settings, Library/Archive, Hibernation & Download History methods for BrowserState. */
trait BrowserStateOnboardingHistory
{
    public function showHistory(): void
    {
        if ($this->closed || $this->window?->isDestroyed()) {
            return;
        }
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        if (!$this->historyVisible && $this->tabs->selection !== '') {
            $this->historyReturnTabId = $this->tabs->selection;
        }
        $this->activeNoteId = null;
        $this->historyQuery = '';
        $this->historySection = 'history';
        $this->historyShown = 100;
        $this->historySelectedIds = [];
        $this->historyHover = '';
        $this->historyVisible = true;
        $this->historySearchFocused = true;
        if ($this->tabs->selection !== '') {
            $this->tabs->selection = '';
            $this->handledSelection = '';
        }
    }

    public function closeHistory(bool $restoreTab = true): void
    {
        $wasVisible = $this->historyVisible;
        $returnId = $this->historyReturnTabId;
        $this->historyVisible = false;
        $this->historyReturnTabId = '';
        $this->historySelectedIds = [];
        $this->historySearchFocused = false;
        $this->historyHover = '';
        if (
            $restoreTab
            && $wasVisible
            && $this->tabs->selection === ''
            && $returnId !== ''
            && isset($this->tabs->items[$returnId])
        ) {
            $this->tabs->selection = $returnId;
            $this->selectionChanged();
        }
    }

    public function selectHistorySection(string $section): void
    {
        if (!in_array($section, ['history', 'synced'], true)) {
            return;
        }
        $this->historySection = $section;
        $this->historySelectedIds = [];
    }

    public function filterHistoryByHost(string $host): void
    {
        $clean = trim($host);
        if ($clean === '') {
            return;
        }
        $this->historySection = 'history';
        $this->historyQuery = $clean;
        $this->historyShown = 100;
        $this->historySelectedIds = [];
        $this->historySearchFocused = true;
    }

    public function toggleHistorySelection(string $entryId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $idx = array_search($entryId, $this->historySelectedIds, true);
        if ($idx !== false) {
            array_splice($this->historySelectedIds, $idx, 1);
            return;
        }
        $entry = $this->history->items[$entryId] ?? null;
        if ($entry === null || $entry->profileId !== $this->activeProfile()) {
            return;
        }
        $this->historySelectedIds[] = $entryId;
    }

    public function clearHistorySelection(): void
    {
        $this->historySelectedIds = [];
    }

    public function deleteSelectedHistory(): int
    {
        if ($this->isPrivate() || $this->closed || $this->historySelectedIds === []) {
            return 0;
        }
        try {
            $removed = $this->history->deleteMany($this->activeProfile(), $this->historySelectedIds);
            $this->historySelectedIds = [];
            return $removed;
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return 0;
        }
    }

    public function loadMoreHistory(): void
    {
        $this->historyShown += 100;
    }

    /** @return list<BrowserHistoryRecord> */
    public function historyEntries(): array
    {
        return (
            $this->isPrivate()
                ? []
                : $this->history->search($this->activeProfile(), $this->historyQuery, max(1, $this->historyShown))
        );
    }

    /** @return array{0: list<BrowserHistoryRecord>, 1: bool} entries for the current page and whether more exist */
    public function historyEntriesPage(): array
    {
        if ($this->isPrivate()) {
            return [[], false];
        }
        $cap = max(1, $this->historyShown);
        $records = $this->history->search($this->activeProfile(), $this->historyQuery, $cap + 1);
        return [array_slice($records, 0, $cap), count($records) > $cap];
    }

    /** Opens a history entry in a new tab. With $inCurrentTab the selected tab navigates to it instead (the Library's History rows, as in Nook); a new tab is still used when no tab is selected. */
    public function openHistoryEntry(string $entryId, bool $inCurrentTab = false): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $entry = $this->history->items[$entryId] ?? null;
        if ($entry === null || $entry->profileId !== $this->activeProfile()) {
            return;
        }
        $returnId = $this->tabs->selection !== '' ? $this->tabs->selection : $this->historyReturnTabId;
        $this->closeHistory(restoreTab: false);
        $id = $returnId !== '' && isset($this->tabs->items[$returnId]) ? $returnId : '';
        $url = $entry->url;
        if (!$inCurrentTab || $id === '') {
            $this->openTab($url);
            return;
        }
        $this->tabs->selection = $id;
        $this->selectionChanged();
        App::go(function () use ($id, $url): void {
            try {
                if ($this->navigateTab($id, $url) !== null && $this->tabs->selection === $id) {
                    $this->syncAddress($id);
                }
            } catch (Throwable $e) {
                if ($this->tabs->selection === $id) {
                    $this->report($e->getMessage());
                }
            }
        });
    }

    public function deleteHistoryEntry(string $entryId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $entry = $this->history->items[$entryId] ?? null;
        if ($entry === null || $entry->profileId !== $this->activeProfile()) {
            return;
        }
        try {
            $this->history->delete($entryId);
            $this->forgetClosedVisits($entry->url);
            $idx = array_search($entryId, $this->historySelectedIds, true);
            if ($idx !== false) {
                array_splice($this->historySelectedIds, $idx, 1);
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function clearCurrentProfileHistory(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->history->clearProfile($this->activeProfile());
            $this->forgetClosedVisits();
            $this->historySelectedIds = [];
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function confirmVisitStorage(bool $enable): void
    {
        if (
            !$this->profiles->webKitWorkspace
            || $this->isPrivate()
            || $this->privateWorkspace !== null
            || $this->closed
            || !$this->window
            || $this->window->isDestroyed()
            || $this->profiles->savesVisits() === $enable
        ) {
            return;
        }
        $label = $enable
            ? String(localized: 'Save new visits on this iPad')
            : String(localized: 'Stop saving and clear all history');
        $answer = Dialog::message(new MessageOptions(
            parent: $this->window,
            type: 'warning',
            title: String(localized: 'Browsing History'),
            message: $label,
            buttons: [String(localized: 'Cancel'), $label],
            defaultButton: 0,
            cancelButton: 0,
        ));
        if ($answer->button !== 1 || $this->closed || $this->privateWorkspace !== null) {
            return;
        }
        try {
            $this->history = $this->profiles->changeVisitStorage($enable);
            $this->closedTabs = [];
            $this->historySelectedIds = [];
            $this->libraryQuery = '';
            $this->libraryHistoryShown = BrowserSidebarMenuHistoryTab::PAGE;
        } catch (Throwable) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    public function confirmClearHistory(): void
    {
        if ($this->isPrivate() || $this->closed || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $name = $this->profiles->name($this->activeProfile());
        $r = Dialog::message(new MessageOptions(
            parent: $this->window,
            type: 'warning',
            title: String(localized: 'Clear Browsing History?'),
            message: String(localized: 'Remove saved local history for profile {name}?', name: $name),
            detail: String(
                localized: 'Only local history entries for this profile are removed. Open tabs, saved favorites/folders, other profiles and cookies are kept.',
            ),
            buttons: [String(localized: 'Cancel'), String(localized: 'Clear History')],
            defaultButton: 0,
            cancelButton: 0,
        ));
        if ($r->button === 1) {
            $this->clearCurrentProfileHistory();
        }
    }

    /** A mobile sandbox cannot import another browser's desktop profile. */
    public function onboardingStages(): array
    {
        return $this->preview === null ? [0, 1, 2, 3] : [0, 2, 3];
    }

    public function openOnboarding(int $stage = 0): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->historyVisible = false;
        $this->onboardingStage = $stage === 1 && $this->preview !== null ? 2 : max(0, min(3, $stage));
        $this->importSummary = '';
        $this->onboardingVisible = true;
    }

    public function advanceOnboarding(): void
    {
        if (!$this->onboardingVisible) {
            return;
        }
        if ($this->onboardingStage === 1) {
            $this->runOnboardingImport();
            return;
        }
        if ($this->onboardingStage >= 3) {
            $this->completeOnboarding();
            return;
        }
        $stages = $this->onboardingStages();
        $this->onboardingStage = $stages[array_search($this->onboardingStage, $stages, true) + 1];
    }

    public function skipOnboardingImport(): void
    {
        if (!$this->onboardingVisible) {
            return;
        }
        $this->importSummary = '';
        $this->onboardingStage = 2;
    }

    public function backOnboarding(): void
    {
        if (!$this->onboardingVisible || $this->onboardingStage <= 0) {
            return;
        }
        $stages = $this->onboardingStages();
        $this->onboardingStage = $stages[array_search($this->onboardingStage, $stages, true) - 1];
    }

    public function completeOnboarding(): void
    {
        $this->onboardingVisible = false;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setOnboardingCompleted(true);
            } catch (Throwable) {
                Logger::warn('Browser could not save onboarding state', 'browser');
            }
        }
    }

    public function runOnboardingImport(): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $chromiumDirectory = null;
            if ($this->importSource === 'chrome') {
                $chromiumDirectory = $this->pickImportPath(
                    String(localized: 'Select Chrome or Chromium Profile Folder'),
                    true,
                );
                if ($chromiumDirectory === null) {
                    return;
                }
            }
            $counts = match ($this->importSource) {
                'arc' => $this->importFromArc(
                    is_file(BrowserImporter::defaultArcDirectory() . '/StorableSidebar.json')
                        ? BrowserImporter::defaultArcDirectory()
                        : $this->pickImportPath(String(localized: 'Select Arc Data Folder'), true),
                ),
                'dia' => $this->importFromDia(
                    is_file(BrowserImporter::defaultDiaFile())
                        ? BrowserImporter::defaultDiaFile()
                        : $this->pickImportPath(String(localized: 'Select Dia StorableProfileContainers.json'), false),
                ),
                'safari' => $this->importFromSafari($this->pickImportPath(
                    String(localized: 'Select Safari Export Folder or Bookmarks.html'),
                    false,
                    true,
                )),
                'chrome' => $this->importFromChromium($chromiumDirectory),
                default => [
                    'spaces' => 0,
                    'favorites' => 0,
                    'pinned' => 0,
                    'folders' => 0,
                    'tabs' => 0,
                    'history' => 0,
                ],
            };
            $parts = [];
            foreach ([
                'spaces' => '{n, plural, one {# space} other {# spaces}}',
                'favorites' => '{n, plural, one {# favorite} other {# favorites}}',
                'folders' => '{n, plural, one {# folder} other {# folders}}',
                'pinned' => '{n, plural, one {# pinned tab} other {# pinned tabs}}',
                'tabs' => '{n, plural, one {# tab} other {# tabs}}',
                'history' => '{n, plural, one {# history entry} other {# history entries}}',
            ] as $k => $counted) {
                if (($counts[$k] ?? 0) > 0) {
                    $parts[] = String(localized: $counted, n: $counts[$k]);
                }
            }
            if (
                $this->importSource === 'chrome'
                && ($this->storeSuggestions[$this->activeProfile() ?? ''] ?? []) !== []
            ) {
                $parts[] = String(localized: 'Extensions') . ' → ' . String(localized: 'Manage Extensions…');
            }
            $this->importSummary = $parts === []
                ? String(localized: 'No browser data found to import.')
                : String(localized: 'Imported {items}.', items: implode(String(localized: ', '), $parts));
            $this->onboardingStage = 2;
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    private function pickImportPath(string $title, bool $directoriesOnly, bool $both = false): ?string
    {
        if ($this->window === null || $this->window->isDestroyed()) {
            return null;
        }
        $files = Dialog::open(new OpenDialogOptions(
            title: $title,
            multiple: false,
            createDirectories: false,
            files: !$directoriesOnly || $both,
            directories: $directoriesOnly || $both,
            parent: $this->window,
        ));
        return $files[0] ?? null;
    }

    /** @return array{spaces:int,favorites:int,pinned:int,folders:int,tabs:int,history:int} */
    public function importFromArc(?string $dir = null): array
    {
        $counts = ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0];
        if ($this->isPrivate() || $dir === null || $dir === '') {
            return $counts;
        }
        $parsed = BrowserImporter::parseArcDirectory($dir);
        $profileMap = ['default' => null];
        foreach ($parsed['spaces'] as $sp) {
            $pkey = $sp['profile'];
            if (!array_key_exists($pkey, $profileMap)) {
                $wanted = $parsed['profileNames'][$pkey] ?? $pkey;
                $existing = null;
                foreach ($this->profiles->items as $pid => $prow) {
                    if (mb_strtolower($prow->name) === mb_strtolower($wanted)) {
                        $existing = $pid;
                        break;
                    }
                }
                $profileMap[$pkey] = $existing ?? $this->profiles->create($this->spaces->availableName($wanted));
            }
            $profileId = $profileMap[$pkey];
            $spaceId = $this->spaces->create($this->spaces->availableName($sp['title']), $profileId);
            ++$counts['spaces'];
            $this->importSavedNodes($spaceId, $sp['pinned'], null, 0, $counts);
            foreach ($sp['unpinned'] as $node) {
                if ($node['type'] === 'tab') {
                    $this->tabs->add($node['url'], false, $profileId, $spaceId, null, null, true, $node['title']);
                    ++$counts['tabs'];
                }
            }
            if (isset($parsed['favorites'][$pkey])) {
                foreach ($parsed['favorites'][$pkey] as $fav) {
                    if ($fav['type'] === 'tab') {
                        try {
                            $this->saved->create($spaceId, BrowserSavedItems::FAVORITE, $fav['url'], $fav['title']);
                            ++$counts['favorites'];
                        } catch (Throwable) {
                        }
                    }
                }
                unset($parsed['favorites'][$pkey]);
            }
        }
        $this->persistSession();
        return $counts;
    }

    /** @return array{spaces:int,favorites:int,pinned:int,folders:int,tabs:int,history:int} */
    public function importFromDia(?string $file = null): array
    {
        $counts = ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0];
        if ($this->isPrivate() || $file === null || $file === '') {
            return $counts;
        }
        $parsed = BrowserImporter::parseDiaFile($file);
        $spaceId = $this->spaces->selection;
        $profileId = $this->activeProfile();
        foreach ($parsed['favorites'] as $fav) {
            try {
                $this->saved->create($spaceId, BrowserSavedItems::FAVORITE, $fav['url'], $fav['title']);
                ++$counts['favorites'];
            } catch (Throwable) {
            }
        }
        foreach ($parsed['tabs'] as $tab) {
            $this->tabs->add($tab['url'], false, $profileId, $spaceId, null, null, true, $tab['title']);
            ++$counts['tabs'];
        }
        $this->persistSession();
        return $counts;
    }

    /** @return array{spaces:int,favorites:int,pinned:int,folders:int,tabs:int,history:int} */
    public function importFromSafari(?string $path = null): array
    {
        $counts = ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0];
        if ($this->isPrivate() || $path === null || $path === '') {
            return $counts;
        }
        $parsed = BrowserImporter::parseSafariPath($path);
        $spaceId = $this->spaces->selection;
        $profileId = $this->activeProfile();
        $this->importSavedNodes($spaceId, $parsed['bookmarks'], null, 0, $counts);
        foreach ($parsed['history'] as $h) {
            if ($this->history->recordVisit($profileId, $h['url'], $h['title']) !== null) {
                ++$counts['history'];
            }
        }
        return $counts;
    }

    /** @return array{spaces:int,favorites:int,pinned:int,folders:int,tabs:int,history:int} */
    public function importFromChromium(?string $dir): array
    {
        $counts = ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0];
        if ($this->isPrivate() || $this->closed || $dir === null || !is_dir($dir)) {
            return $counts;
        }
        $parsed = BrowserImporter::parseChromiumDirectory($dir);
        $this->storeSuggestions[$this->activeProfile() ?? ''] = BrowserImporter::chromiumStoreListings($dir);
        $this->importSavedNodes($this->spaces->selection, $parsed['bookmarks'], null, 0, $counts);
        $counts['history'] = $this->history->importSummaries($this->activeProfile(), $parsed['history']);
        return $counts;
    }

    /** @param list<array<string,mixed>> $nodes */
    private function importSavedNodes(
        string $spaceId,
        array $nodes,
        ?string $parentId,
        int $depth,
        array &$counts,
    ): void {
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'folder') {
                if ($depth >= BrowserSavedItems::MAX_FOLDER_DEPTH) {
                    $this->importSavedNodes($spaceId, $node['children'] ?? [], $parentId, $depth, $counts);
                    continue;
                }
                try {
                    $fid = $this->saved->createFolder(
                        $spaceId,
                        mb_substr($node['title'] ?: 'Folder', 0, 64),
                        $parentId,
                    );
                    ++$counts['folders'];
                    $this->importSavedNodes($spaceId, $node['children'] ?? [], $fid, $depth + 1, $counts);
                } catch (Throwable) {
                }
            } elseif (($node['type'] ?? '') === 'tab') {
                try {
                    $this->saved->create(
                        $spaceId,
                        BrowserSavedItems::PINNED,
                        $node['url'],
                        $node['title'],
                        null,
                        $parentId,
                    );
                    ++$counts['pinned'];
                } catch (Throwable) {
                }
            }
        }
    }

    public function checkForUpdates(): void
    {
        if ($this->closed || !\MyPHP\Plugins\Updater\Updater::isActive()) {
            return;
        }
        \MyPHP\Plugins\Updater\Updater::checkForUpdates();
    }

    public bool $settingsPresented = false;
    public bool $prefersSettingsWindow = true;

    public function presentSettings(?\Closure $openWindow = null): void
    {
        if ($this->closed || $this->isPrivate() || $this->onboardingVisible || $this->settingsPresented) {
            return;
        }
        if ($this->profiles->webKitWorkspace && !$this->canStartPrivateBrowsing()) {
            return;
        }
        if ($openWindow !== null && $this->prefersSettingsWindow) {
            $openWindow();
            return;
        }
        $this->dismissAddress();
        $this->settingsPresented = true;
    }

    public function setSearchEngine(string $engine): void
    {
        if (!isset(BrowserPreferences::SEARCH_ENGINES[$engine])) {
            return;
        }
        $this->searchEngine = $engine;
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setSearchEngine($engine);
        } catch (Throwable $e) {
            $this->searchEngine = $this->profiles->searchEngine();
            $this->report($e->getMessage());
        }
    }

    public function setRestoreSession(bool $on): void
    {
        $this->restoreSession = $on;
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setRestoreSession($on);
            $this->saveWebKitWorkspace();
        } catch (Throwable $e) {
            $this->restoreSession = $this->profiles->restoreSession();
            $this->report($e->getMessage());
        }
    }

    public function setStartupLoadMode(string $mode): void
    {
        if (!isset(self::STARTUP_LOAD_MODES[$mode])) {
            return;
        }
        $this->startupLoadMode = $mode;
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setStartupLoadMode($mode);
        } catch (Throwable $e) {
            $this->startupLoadMode = $this->profiles->startupLoadMode();
            $this->report($e->getMessage());
        }
    }

    public function setIdleUnloadMinutes(int $minutes): void
    {
        if (!isset(BrowserPreferences::IDLE_UNLOAD_OPTIONS[$minutes])) {
            return;
        }
        $this->idleUnloadMinutes = $minutes;
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setIdleUnloadMinutes($minutes);
        } catch (Throwable $e) {
            $this->idleUnloadMinutes = $this->profiles->idleUnloadMinutes();
            $this->report($e->getMessage());
        }
        if ($this->profiles->webKitWorkspace) {
            $this->scheduleWebKitIdleCheck();
        }
    }

    public function setAutoArchiveHours(int $hours): void
    {
        if (!isset(BrowserPreferences::AUTO_ARCHIVE_OPTIONS[$hours])) {
            return;
        }
        $this->autoArchiveHours = $hours;
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setAutoArchiveHours($hours);
        } catch (Throwable $e) {
            $this->autoArchiveHours = $this->profiles->autoArchiveHours();
            $this->report($e->getMessage());
        }
    }

    /** @return list<BrowserArchiveRecord> */
    public function archiveEntries(?string $query = null): array
    {
        return (
            $this->isPrivate()
                ? []
                : $this->profiles->archive()->entries($this->activeProfile(), $query ?? $this->libraryQuery)
        );
    }

    /** Explicitly archive an ordinary tab (closes live renderer and saves to 30-day Archive). */
    public function archiveTab(string $id): bool
    {
        if ($this->isPrivate() || $this->closed) {
            return false;
        }
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null || $row['savedId'] !== null || !$this->mayCloseDownloads($id)) {
            return false;
        }
        $url = $row['pendingUrl'] ?? $row['url'];
        if ($url === '' || $url === 'about:blank') {
            return false;
        }
        $this->closeTab($id);
        $this->showToast('archivebox', String(localized: 'Tab archived'));
        return true;
    }

    /** Automatically archives non-selected ordinary tabs idle past autoArchiveHours (private excluded). */
    public function autoArchiveStaleTabs(?float $now = null): int
    {
        if ($this->isPrivate() || $this->closed || $this->autoArchiveHours <= 0) {
            return 0;
        }
        $cutoff = ($now ?? (hrtime(true) / 1e9)) - ($this->autoArchiveHours * 3600.0);
        $archived = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            $row = $this->tabs->items[$id] ?? null;
            if (
                $row === null
                || $id === $this->tabs->selection
                || $row['savedId'] !== null
                || $this->downloads->active($id) > 0
                || ($row['audible'] ?? false)
            ) {
                continue;
            }
            $last = $this->tabLastActive[$id] ?? null;
            if ($last !== null && $last <= $cutoff) {
                $this->closeTab($id);
                ++$archived;
            }
        }
        return $archived;
    }

    public function restoreArchivedTab(string $archiveId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $row = $this->profiles->archive()->get($archiveId);
        if ($row === null || $row->profileId !== $this->activeProfile()) {
            return;
        }
        $url = $row->url;
        $title = $row->title;
        $spaceId = $row->spaceId;
        $this->profiles->archive()->remove($archiveId);
        if ($spaceId !== null && isset($this->spaces->items[$spaceId]) && $spaceId !== $this->spaces->selection) {
            $this->switchSpace($spaceId);
        }
        // Open in the foreground: Nook selects a restored tab. The archived title is applied to the new tab until
        // the page reports its own. If no tab was created the selection is unchanged and nothing is retitled;
        // before this check the previously selected tab was given the archived title.
        $before = $this->tabs->selection;
        $this->openTab($url);
        $restored = $this->tabs->selection;
        if ($restored !== $before && $restored !== '' && $title !== '') {
            $this->tabs->titleChanged($restored, $title);
        }
    }

    public function removeArchivedTab(string $archiveId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->profiles->archive()->remove($archiveId);
    }

    public function clearArchive(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->profiles->archive()->clearProfile($this->activeProfile());
        $this->showToast('archivebox', String(localized: 'Archive cleared'));
    }

    public function liveViewCount(): int
    {
        return count($this->views);
    }

    public function isTabLoaded(string $id): bool
    {
        return isset($this->views[$id]);
    }

    public function touchTab(string $id, ?float $now = null): void
    {
        if (isset($this->tabs->items[$id])) {
            $this->tabLastActive[$id] = $now ?? (hrtime(true) / 1e9);
        }
    }

    /** Releases a tab's CEF renderer while keeping its tab row, URL, title and saved identity intact. */
    public function unloadTab(string $id): bool
    {
        if ($this->preview !== null) {
            return $this->sleepWebKitTab($id);
        }
        if (
            !isset($this->tabs->items[$id])
            || $this->downloads->active($id) > 0
            || ($this->tabs->items[$id]['audible'] ?? false)
        ) {
            return false;
        }
        $hadView = isset($this->views[$id]);
        if ($hadView) {
            $this->retirePeekFromTab($id);
            ($this->views[$id] ?? null)?->destroy();
            unset(
                $this->views[$id],
                $this->topColorStops[$id],
                $this->iconRequests[$id],
                $this->navigationRequests[$id],
            );
            // Loaded again, it gets its back list back, as after a restart.
            if (($h = self::sessionHistory($this->tabHistory[$id] ?? '')) !== null) {
                $this->pendingHistory[$id] = $h;
            }
        }
        $wasShown = (bool) ($this->tabs->items[$id]['showWeb'] ?? false);
        if (!$hadView && !$wasShown) {
            return false;
        }
        if ($this->find->visible && $this->find->tab === $id) {
            $this->closeFind(false);
        }
        $this->tabs->update($id, ['showWeb' => false, 'loading' => false, 'back' => false, 'forward' => false]);
        return true;
    }

    /** Unloads every non-selected live tab with no active downloads to reclaim memory. */
    public function unloadInactiveTabs(): int
    {
        $unloaded = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            if ($id === $this->tabs->selection || $this->shownElsewhere($id)) {
                continue;
            }
            if ($this->unloadTab($id)) {
                ++$unloaded;
            }
        }
        $this->showToast(
            'moon.zzz',
            $unloaded > 0
                ? String(localized: 'Unloaded {n, plural, one {# inactive tab} other {# inactive tabs}}', n: $unloaded)
                : String(localized: 'No inactive tabs to unload'),
        );
        return $unloaded;
    }

    /** Automatic hibernation for background tabs idle past the configured threshold. */
    public function hibernateIdleTabs(?float $now = null): int
    {
        if ($this->closed || $this->idleUnloadMinutes <= 0) {
            return 0;
        }
        $cutoff = ($now ?? (hrtime(true) / 1e9)) - ($this->idleUnloadMinutes * 60.0);
        $unloaded = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            if ($id === $this->tabs->selection || $this->shownElsewhere($id)) {
                continue;
            }
            $last = $this->tabLastActive[$id] ?? null;
            if ($last !== null && $last <= $cutoff && $this->unloadTab($id)) {
                ++$unloaded;
            }
        }
        return $unloaded;
    }

    /** @return list<BrowserDownloadRecord> */
    public function pastDownloads(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->downloadHistory()->ordered();
    }

    /** Files owns the exported copy. Only remove our receipt. */
    public function removeExportReceipt(string $id): void
    {
        if (!$this->profiles->webKitWorkspace || $this->closed || $this->privateWorkspace !== null) {
            return;
        }
        try {
            $this->profiles->downloadHistory()->remove($id);
        } catch (Throwable) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    public function clearDownloadHistory(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->downloadHistory()->clear();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function revealPastDownload(string $recordId): void
    {
        if ($this->isPrivate()) {
            return;
        }
        $row = $this->profiles->downloadHistory()->items[$recordId] ?? null;
        if ($row !== null && $row->status === 'completed' && $row->quarantined && is_file($row->path)) {
            Shell::showItemInFolder($row->path);
        }
    }

    /**
     * Path of a completed download whose file still exists, or null. $id is an int for a download of this session
     * and a string for a record of the download history. With $marked the file must also carry the system's
     * quarantine mark, the same condition revealDownload() applies: reveal, open and copy are refused for a file
     * macOS would not check before running it.
     */
    private function downloadedFile(int|string $id, bool $marked = true): ?string
    {
        if (is_int($id)) {
            $row = $this->downloads->items[$id] ?? null;
            if ($row === null || $row['status'] !== DownloadStatus::Completed || $marked && !$row['quarantined']) {
                return null;
            }
            $path = $row['path'];
        } else {
            $row = $this->isPrivate() ? null : $this->profiles->downloadHistory()->items[$id] ?? null;
            if ($row === null || $row->status !== 'completed' || $marked && !$row->quarantined) {
                return null;
            }
            $path = $row->path;
        }
        return $path !== '' && is_file($path) ? $path : null;
    }

    /** "Show in Finder" of the Library's Downloads menu (Nook's DownloadItem), for either kind of id. */
    public function revealDownloadedFile(int|string $id): void
    {
        is_int($id) ? $this->revealDownload($id) : $this->revealPastDownload($id);
    }

    /** "Open" of the same menu: hands the file to its default application, like a double click in the Finder. */
    public function openDownloadedFile(int|string $id): void
    {
        if (($path = $this->downloadedFile($id)) === null) {
            return;
        }
        try {
            Shell::openPath($path);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** "Copy" of the same menu: puts the file itself on the clipboard. */
    public function copyDownloadedFile(int|string $id): void
    {
        if (($path = $this->downloadedFile($id)) === null) {
            return;
        }
        try {
            Clipboard::writeFiles($path);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Download.dragItemProvider: what a row of the Downloads page drags out, the file itself; null for a download without a finished file, whose row does not drag. */
    public function downloadDragData(int|string $id): ?\MyPHP\Transfer\Data
    {
        $path = $this->downloadedFile($id);
        return $path === null ? null : \MyPHP\Transfer\Data::files($path);
    }

    /** "Move to Trash" of the same menu. An active download is cancelled. Otherwise the file, if it still exists, goes to the Trash and the entry is removed from the list. */
    public function trashDownload(int|string $id): void
    {
        if ($this->closed) {
            return;
        }
        try {
            if (is_int($id) && ($this->downloads->items[$id]['status'] ?? null)?->active()) {
                $this->downloadControl($id, 'cancel');
                return;
            }
            if (($path = $this->downloadedFile($id, marked: false)) !== null) {
                Shell::trashItem($path);
                unset($this->downloadIcons[$path]);
            }
            if (is_int($id)) {
                unset($this->downloads->items[$id]);
            } elseif (!$this->isPrivate()) {
                $this->profiles->downloadHistory()->remove($id);
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /**
     * DownloadManager.previewable: the finished downloads whose file is still on disk, the one started last first,
     * which the in-window preview steps through. Rows as BrowserSidebarMenuDownloadsTab::downloads() lists them,
     * whatever the Library's search holds.
     * @return list<array{id: string, key: int|string, name: string, path: string, url: string, started: int, state: string, detail: string}>
     */
    public function previewableDownloads(): array
    {
        return array_values(array_filter(
            BrowserSidebarMenuDownloadsTab::downloads($this, filtered: false),
            fn(array $d): bool => $this->downloadedFile($d['key']) !== null,
        ));
    }

    /** A click on a row of the Downloads page: the download opens in the in-window preview, if it is finished and its file is there. */
    public function previewDownload(int|string $id): void
    {
        if ($this->closed || $this->downloadedFile($id) === null) {
            return;
        }
        ++$this->downloadPreviewGen; // a close on its way no longer ends this preview
        if ($this->previewingDownload === null) {
            $this->downloadPreviewAppeared = false;
        }
        $this->previewingDownload = $id;
    }

    /** The preview's card is built: it comes in with DownloadPreviewOverlay's spring (response 0.32 s, damping 0.88). */
    public function downloadPreviewDidAppear(): void
    {
        \withAnimation(
            \MyPHP\UI\Animation::spring(duration: 0.32, bounce: 0.12),
            fn() => $this->downloadPreviewAppeared = true,
        );
    }

    /** The previous (-1) or next (1) of the downloads the preview steps through, if there is one. */
    public function stepDownloadPreview(int $by): void
    {
        $list = $this->previewableDownloads();
        $index = array_find_key($list, fn(array $d): bool => $d['key'] === $this->previewingDownload);
        if ($index !== null && isset($list[$index + $by])) {
            $this->previewingDownload = $list[$index + $by]['key'];
        }
    }

    /** Closes the preview: its card goes out (a spring of 0.25 s without bounce) and the preview ends 0.18 s later. */
    public function closeDownloadPreview(): void
    {
        if ($this->previewingDownload === null) {
            return;
        }
        \withAnimation(\MyPHP\UI\Animation::spring(duration: 0.25), fn() => $this->downloadPreviewAppeared = false);
        $gen = ++$this->downloadPreviewGen;
        if ($this->window === null) {
            $this->previewingDownload = null;
            return;
        }
        $weak = WeakReference::create($this);
        App::after(0.18, static function () use ($weak, $gen): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->downloadPreviewGen === $gen) {
                $s->previewingDownload = null;
            }
        });
    }

    /** The preview's Open: the file goes to its default application and the preview closes. */
    public function openPreviewedDownload(): void
    {
        if ($this->previewingDownload === null || ($path = $this->downloadedFile($this->previewingDownload)) === null) {
            return;
        }
        try {
            $with = $this->downloadOpener($path)[1];
            $with === null ? Shell::openPath($path) : Shell::openPathWith($path, $with);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
        $this->closeDownloadPreview();
    }

    /** The preview's Move to Trash: the preview closes and the file goes to the Trash, its row leaving the list. */
    public function trashPreviewedDownload(): void
    {
        if (($id = $this->previewingDownload) === null) {
            return;
        }
        $this->closeDownloadPreview();
        $this->trashDownload($id);
    }

    /** The name a download's profile goes by in its row and in the Downloads page's filter: the profile's id, 'default' for the original profile. */
    public static function downloadProfile(?string $profileId): string
    {
        return $profileId ?? 'default';
    }

    /** Download.shouldGenerateThumbnail: the kinds of file Quick Look is asked for a thumbnail of; any other keeps its Finder icon. */
    public const THUMBNAIL_EXTENSIONS = [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'bmp',
        'tiff',
        'tif',
        'heic',
        'webp',
        'ico',
        'svg',
        'mp4',
        'mov',
        'avi',
        'mkv',
        'wmv',
        'flv',
        'webm',
        'm4v',
        'pdf',
        'doc',
        'docx',
        'ppt',
        'pptx',
        'xls',
        'xlsx',
        'pages',
        'numbers',
        'keynote',
        'txt',
        'rtf',
        'html',
        'htm',
        'md',
        'swift',
        'js',
        'css',
        'json',
        'xml',
        'mp3',
        'm4a',
        'flac',
        'aac',
    ];
    /** Download.loadThumbnail's size: 80 points, at two pixels a point. */
    private const THUMBNAIL_PIXELS = 160;

    public static function wantsThumbnail(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::THUMBNAIL_EXTENSIONS, true);
    }

    /**
     * DownloadPreviewOverlay.openTitle and openExternally for the file at $path: Preview for what it shows, a PDF or
     * a picture, as on a Mac; else the application that opens the file by default, by name; "Open" when none is
     * known. @return array{0: string, 1: ?\MyPHP\InstalledApp} the button's title, and the application to open the file with, null for its default
     */
    private function downloadOpener(string $path): array
    {
        if (!App::isMacOS()) {
            return [String(localized: 'Open'), null];
        } // the applications are asked of AppKit
        if (self::opensInPreview($path)) {
            return [
                String(localized: 'Open in Preview'),
                new \MyPHP\InstalledApp('Preview', 'com.apple.Preview', self::PREVIEW_APP),
            ];
        }
        $app = Shell::defaultApp($path);
        return [$app === null ? String(localized: 'Open') : String(localized: 'Open in {app}', app: $app->name), null];
    }

    private const PREVIEW_APP = '/System/Applications/Preview.app';

    /** DownloadPreviewOverlay.opensInPreview: a PDF or a picture, by the file's extension. */
    public static function opensInPreview(string $path): bool
    {
        return in_array(BrowserSidebarMenuDownloadsTab::kind($path), ['PDF', 'Image'], true);
    }

    /** The title of the preview's Open button for the file at $path, worked out once per path. */
    public function downloadOpenTitle(string $path): string
    {
        try {
            return $this->downloadOpenTitles[$path] ??= $this->downloadOpener($path)[0];
        } catch (Throwable $e) {
            Logger::warn('Browser could not name the application for a download: ' . $e->getMessage(), 'browser');
            return $this->downloadOpenTitles[$path] = 'Open';
        }
    }

    /**
     * Loads the picture for the downloaded file at $path into $downloadIcons, once per path and in a fiber so that
     * no frame waits for it: the Finder icon first, then Quick Look's thumbnail of a kind that has one
     * (Download.loadThumbnail), which takes its place when it comes. The Downloads page shows what is there. A
     * missing file keeps its null entry.
     */
    public function loadDownloadIcon(string $path): void
    {
        if ($this->closed || $path === '' || array_key_exists($path, $this->downloadIcons)) {
            return;
        }
        $this->downloadIcons[$path] = null;
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $path): void {
            try {
                $image = Image::fromBytes(Shell::fileIcon($path, 72), 72);
            } catch (Throwable) {
                return;
            }
            $state = $weak->get();
            if ($state === null || $state->closed || !array_key_exists($path, $state->downloadIcons)) {
                return;
            }
            $state->downloadIcons[$path] = $image;
            $state->window?->invalidate();
            if (!App::isMacOS() || !self::wantsThumbnail($path)) {
                return;
            }
            unset($state);
            try {
                $png = Shell::fileThumbnail($path, self::THUMBNAIL_PIXELS);
            } // waits for the system, the app running on
            catch (Throwable $e) {
                Logger::warn('Browser could not make a download\'s thumbnail: ' . $e->getMessage(), 'browser');
                return;
            }
            $state = $weak->get();
            if ($png === null || $state === null || $state->closed || !array_key_exists($path, $state->downloadIcons)) {
                return;
            }
            $state->downloadIcons[$path] = Image::fromBytes($png, self::THUMBNAIL_PIXELS);
            $state->window?->invalidate();
        });
    }

    public function downloadProgressed(string $tab, DownloadProgress $e): void
    {
        // The PDF fetched for Open in Preview is not a download the user asked for: not listed, not recorded.
        if (
            $e->status === DownloadStatus::AwaitingDestination && $this->pdfOpenStarted($tab, $e)
            || ($this->pdfOpening[$tab]['id'] ?? null) === $e->id
        ) {
            $this->pdfOpenProgressed($tab, $e);
            return;
        }
        $this->downloads->update(
            $tab,
            $e,
            (int) (microtime(true) * 1000),
            self::downloadProfile($this->tabs->items[$tab]['profileId'] ?? null),
        );
        if ($this->isPrivate() || $e->status->active() || isset($this->recordedDownloads[$e->id])) {
            return;
        }
        $row = $this->downloads->items[$e->id] ?? null;
        if ($row === null) {
            return;
        }
        $this->recordedDownloads[$e->id] = true;
        $status = match ($row['status']) {
            DownloadStatus::Completed => 'completed',
            DownloadStatus::Canceled => 'canceled',
            default => 'interrupted',
        };
        try {
            $this->profiles->downloadHistory()->record(
                $row['name'],
                $row['path'],
                max($row['received'], $row['total']),
                $status,
                $row['quarantined'],
                $row['url'],
                $row['started'],
                $row['profile'],
            );
        } catch (Throwable) {
            Logger::warn('Browser could not persist download history', 'browser');
        }
    }
}
