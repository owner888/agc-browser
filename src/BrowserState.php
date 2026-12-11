<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{App, AuthRequest, AuthResponse, Clipboard, CrashReporter, Dialog, DownloadEvent, DownloadProgress, DownloadStatus, FileFilter, FileSelectionRequest, FindOptions, FindResult, LoadError, Logger, MenuItem, MessageOptions, OpenDialogOptions, PathName, PermissionDecision, PermissionRequest, SaveDialogOptions, Shell, PageOptions, TitleEvent, WebEngine, WebView, WebViewOptions, Window};
use MyPHP\Plugins\Chromium\{NamedProfileResetResult, PrivateProfile, Profile};
use MyPHP\UI\Image;
use Throwable;
use WeakReference;

final class BrowserState
{
    public readonly BrowserTabs $tabs;
    public readonly FindState $find;
    public readonly DownloadStore $downloads;
    public readonly BrowserProfiles $profiles;
    public readonly BrowserSpaces $spaces;
    public readonly BrowserSavedItems $saved;
    public readonly BrowserSessionTabs $sessionTabs;
    public readonly BrowserHistory $history;
    public readonly BrowserDownloadHistory $downloadHistory;
    public readonly BrowserArchive $archive;
    public readonly BrowserNotes $notes;
    public bool $historyVisible = false, $settingsVisible = false, $libraryVisible = false;
    public string $historyQuery = '', $libraryTab = 'archive', $libraryQuery = '', $searchEngine = 'google', $updateVersion = '';
    public bool $restoreSession = true;
    public int $idleUnloadMinutes = 30, $autoArchiveHours = 12;
    private ?\Closure $unsubscribeUpdater = null;
    /** @var array<string,float> monotonic seconds when each tab was last active */
    private array $tabLastActive = [];
    /** @var array<int,true> session download IDs already persisted to downloadHistory */
    private array $recordedDownloads = [];
    /** @var list<array{spaceId:?string,url:string,title:string}> newest last, capped at 50 */
    private array $closedTabs = [];
    /** @var array<string,Image> decoded saved destination icons */
    private array $savedImages = [];
    private readonly FaviconCache $favicons;
    /** @var array<string,int> latest icon decode per live tab */
    private array $iconRequests = [];
    /** @var array<string, WebView> */
    private array $views = [];
    public ?Window $window = null;
    public string $address = '', $error = '';
    public bool $showError = false, $addressFocused = false, $spaceHeaderHovered = false, $addressHovered = false, $newTabHovered = false, $copiedLinkBadge = false;
    /** @var ?array{icon:string,text:string,subtitle:?string} */
    public ?array $toast = null;
    private int $toastGen = 0;
    public float $loadingProgress = 0.0;
    public bool $loadingBarVisible = false;
    private int $loadingBarGen = 0;
    public bool $hoverSidebarVisible = false;
    /** Nook ZoomManager zoom ladder: 50%..200% with 90% as first step down from 100%. */
    public const ZOOM_PRESETS = [0.5, 0.67, 0.75, 0.8, 0.9, 1.0, 1.1, 1.25, 1.5, 1.75, 2.0];
    /** @var array<string, float> private-window-only host zoom levels (never written to disk) */
    private array $privateZoomLevels = [];
    public bool $siteSettingsVisible = false;
    /** @var array<string, string> cached site permission states for Site Settings popover */
    public array $siteSettingsPermissions = [];
    // M3.7: Split View, Peek overlay, and External Mini Window mode.
    public ?string $splitLeftId = null, $splitRightId = null;
    public float $splitFraction = 0.5;
    public bool $splitDividerHovered = false;
    private ?float $splitDragStart = null;
    /** @var ?array{url:string,title:string,view:?WebView,loading:bool} */
    public ?array $peek = null;
    public bool $miniMode = false;
    public ?\Closure $onAdoptMini = null;
    // M3.9: Air Traffic Control, Site Search & Launcher preferences.
    public bool $allowLauncherUrls = false, $externalLinksInMiniWindow = false;
    public string $newRuleDomain = '', $newRuleSpaceId = '', $newSearchKeyword = '', $newSearchName = '', $newSearchTemplate = '';
    // M3.10: Built-in Ad & Tracker Blocker (ref: Nook NookBlocker).
    public readonly BrowserFilterLists $filterLists;
    public bool $adBlockerEnabled = true, $stripTrackingParams = true, $updatingFilterLists = false;
    /** @var array<string,true> session-only hosts bypassed via "Continue anyway" on BlockedPageView */
    private array $sessionBlockedBypass = [];
    // M3.11: Boosts & Site Tweaks (ref: Nook BoostTweaks & BoostPanel).
    public bool $boostEditorVisible = false;
    public string $boostDraftId = '', $boostDraftHost = '', $boostDraftName = '', $boostDraftFont = '', $boostDraftCss = '', $boostDraftZapInput = '';
    /** @var list<string> */
    public array $boostDraftZaps = [];
    public int $boostDraftScale = 100;
    public bool $boostDraftEnabled = true;
    // M5.2 & M5.3: AI Sidebar Assistant & local DevMCPServer (both disabled by default, hidden in Private).
    public bool $aiAssistantEnabled = false, $aiSidebarVisible = false, $aiLoading = false, $devMcpEnabled = false;
    public string $aiProvider = 'openai', $aiEndpoint = 'https://api.openai.com/v1/chat/completions', $aiModel = 'gpt-4o-mini', $aiApiKey = '', $aiDraft = '';
    /** @var list<array{id:string,role:string,content:string}> */
    public array $aiMessages = [];
    public ?\Closure $onDevMcpToggle = null;
    // M5.1: Browser Extensions consent & management (ref: Nook ExtensionManager / ExtensionsSettingsView).
    /** @var ?array{name:string,version:string,manifestVersion:int,description:string,permissions:list<string>,hostPermissions:list<string>,popup:?string,sourcePath:string,consentLines:list<string>} */
    public ?array $pendingExtensionConsent = null;
    /** @var ?array{id:string,name:string,html:string,view:?WebView} */
    public ?array $activeExtensionPopup = null;
    // M5.2b: MCP Client servers & Look It Up multi-page research.
    public string $newMcpName = '', $newMcpUrl = '';
    /** @var ?array{query:string,summary:string,sources:list<array{title:string,host:string,url:string,snippet:string}>} */
    public ?array $lookupResult = null;
    public bool $lookupLoading = false;
    // M6.1: Arc Max / Tidy suite & Auto-PiP preferences.
    public bool $tidyTabTitles = false, $tidyDownloads = false, $autoPiP = false;
    // M6.2 & M6.3: Multi-Window Live Workspace Sync + Built-in Notes & Easels.
    public ?\Closure $onWorkspaceMutated = null;
    public ?string $activeNoteId = null;
    public string $noteDraftTitle = '', $noteDraftBody = '', $easelCardTitle = '', $easelCardText = '';
    // M6.4: Site-Aware Live Folders (GitHub Pull Requests).
    public string $liveGithubRepo = '', $liveGithubRepoDraft = '';
    /** @var list<array{number:int,title:string,url:string,author:string,draft:bool}> */
    public array $livePrs = [];
    public bool $livePrsLoading = false, $livePrsExpanded = true;
    // M3.13: Custom Keyboard Shortcuts, Floating/Docked PiP, Link Preview Card & Page Screenshot Capture.
    public ?\Closure $onShortcutsChanged = null;
    public string $shortcutEditId = '', $shortcutDraft = '', $shortcutError = '';
    public ?string $pipTabId = null;
    public string $pipMode = 'docked';
    /** @var ?array{url:string,host:string,title:string,summary:string,loading:bool} */
    public ?array $linkPreview = null;
    // Fine-grained Privacy Cleanup sheet + Cookie Inspector + Organize Preview + Translate state.
    public const CLEANUP_RANGES = ['1h' => 'Last Hour', '24h' => 'Last 24 Hours', '7d' => 'Last 7 Days', 'all' => 'All Time'];
    public bool $privacyCleanupVisible = false, $cookieInspectorVisible = false;
    /** @var list<array{name:string,domain:string,path:string,secure:bool,httponly:bool}> */
    public array $inspectedCookies = [];
    public string $cleanupRange = 'all', $deleteCookieNameDraft = '';
    public bool $cleanupHistory = true, $cleanupArchive = true, $cleanupDownloads = true, $cleanupFavicons = true, $cleanupCookies = false;
    /** @var ?array{duplicates:list<array{id:string,title:string,url:string}>,groups:list<array{domain:string,name:string,tabs:list<array{id:string,title:string}>}>} */
    public ?array $organizePreview = null;
    /** @var ?array{spaceId:string,closedUrls:list<array{url:string,title:string}>,createdFolders:list<string>,pinnedSavedIds:list<string>} */
    public ?array $lastOrganizeUndo = null;
    /** @var array<string,string> tabId => pre-translation original URL */
    private array $translatedOriginals = [];
    /** @var list<string> MRU tab IDs in this window (newest first) for Ctrl+Tab switcher */
    private array $recentTabIds = [];
    /** @var ?array{items:list<string>,index:int} */
    public ?array $tabSwitcher = null;
    /** @var array<string,true> multi-selected ordinary tab IDs for batch actions */
    public array $selectedTabIds = [];
    /** @var array<string,bool> per-Space collapsed state for the pinned section */
    public array $collapsedPinnedBySpace = [];
    public bool $draftNewTab = false, $addressPalette = false;
    private int $draftGeneration = 0;
    private string $addressPrefill = '';
    public ?string $addressChoice = null, $addressHoverChoice = null;
    private bool $clearingSiteData = false, $closed = false, $permissionPrompt = false, $authPrompt = false, $filePrompt = false;
    /** @var array<string,string> last selected live tab per space */
    private array $selectedBySpace = [];
    /** @var array<string,int> navigation generation while a named context initializes */
    private array $navigationRequests = [];
    public \NavigationSplitViewVisibility $visibility = \NavigationSplitViewVisibility::all;
    public float $sidebarWidth = 260.0;
    public bool $sidebarResizeHovered = false, $clearHovered = false, $separatorHovered = false;
    public ?string $hoveredFavorite = null, $hoveredTabAction = null, $hoveredFolderId = null, $draftFolderId = null, $draggingRowId = null, $dropTargetFolderId = null, $dropTargetSection = null, $dropIndicatorId = null;
    public string $dropIndicatorSide = '', $dropPlacement = '', $dragCardTitle = '', $dragCardSymbol = 'globe';
    public ?Image $dragCardIcon = null;
    public ?float $dropLineY = null;
    public ?int $dropIndex = null;
    public int $dropDepth = 0;
    public float $dragX = 0.0, $dragY = 0.0, $dragGrabX = 36.0, $dragGrabY = 18.0;
    private string $lastHapticKey = '';
    /** @var array<string, array{0: float, 1: float, 2: float, 3: float}> */
    private array $dropRects = [];
    public function spaceTitleTop(): float { return $this->dropRects['space-title'][1] ?? 180.0; }
    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    public function recordDropRect(string $key, array $rect): void
    {
        $this->dropRects[$key] = $rect;
        if (($a = $this->dropRects['address-bar'] ?? null) !== null && ($s = $this->dropRects['space-title'] ?? null) !== null) {
            $top = $a[1] + $a[3] + 8.0;
            $h = max(0.0, ($s[1] - 8.0) - $top);
            $this->dropRects['favorites'] = [$a[0], $top, $a[2], $h];
        }
    }
    public ?string $renamingId = null;
    public string $renameDraft = '';
    public bool $renameFocused = false;
    public bool $onboardingVisible = false;
    public int $onboardingStage = 0;
    public string $importSource = 'arc', $importSummary = '';
    public float $spaceSwipeOffset = 0.0;
    public ?string $spaceSwipeNeighbor = null;
    public int $spaceSwipeSide = 0;
    private int $spaceSwipeToken = 0, $spaceSwipeAxis = 0;
    private bool $spaceSwipeWasHoriz = false;
    private float $spaceSwipeRaw = 0.0, $spaceSwipeAccumX = 0.0, $spaceSwipeAccumY = 0.0;
    private bool $spaceSwipeAdopted = false;
    /** @var list<array{0:float,1:float}> [time, rawPosition] samples over the last 0.1s (Nook PlatformPageView) */
    private array $spaceSwipeSamples = [];
    private float $spaceSwipeLast = 0.0;
    private ?float $sidebarDragStart = null;
    private bool $sidebarSnapped = false, $sidebarReleasedSnap = false;
    public bool $themeEditorVisible = false, $themePreview = false;
    public ?BrowserTheme $themeDraft = null;
    public int $themePresetPage = 0;
    private string $themeSpace = '';
    private ?array $themeGrabOffset = null;

    public function __construct(BrowserProfiles $profiles, private readonly ?PrivateProfile $private = null, bool $skipOnboarding = true)
    {
        $this->tabs = new BrowserTabs(); $this->find = new FindState(); $this->downloads = new DownloadStore(); $this->favicons = new FaviconCache(); $this->filterLists = new BrowserFilterLists();
        $this->profiles = $profiles; $this->spaces = $profiles->spaces(); $this->saved = $profiles->savedItems(); $this->sessionTabs = $profiles->sessionTabs(); $this->history = $profiles->history(); $this->downloadHistory = $profiles->downloadHistory(); $this->archive = $profiles->archive(); $this->notes = $profiles->notes();
        $this->sidebarWidth = $profiles->sidebarWidth();
        $this->searchEngine = $profiles->searchEngine();
        $this->restoreSession = $profiles->restoreSession();
        $this->idleUnloadMinutes = $profiles->idleUnloadMinutes();
        $this->autoArchiveHours = $profiles->autoArchiveHours();
        $this->allowLauncherUrls = $profiles->allowLauncherUrls();
        $this->externalLinksInMiniWindow = $profiles->externalLinksInMiniWindow();
        $this->adBlockerEnabled = $profiles->adBlockerEnabled();
        $this->stripTrackingParams = $profiles->stripTrackingParams();
        $this->aiAssistantEnabled = $profiles->aiAssistantEnabled();
        $this->aiProvider = $profiles->aiProvider();
        $this->aiEndpoint = $profiles->aiEndpoint();
        $this->aiModel = $profiles->aiModel();
        $this->devMcpEnabled = $profiles->devMcpEnabled();
        $this->tidyTabTitles = $profiles->tidyTabTitles();
        $this->tidyDownloads = $profiles->tidyDownloads();
        $this->autoPiP = $profiles->autoPiP();
        $this->liveGithubRepo = $this->liveGithubRepoDraft = $profiles->liveGithubRepo();
        $envKey = getenv('AGC_AI_API_KEY');
        if (is_string($envKey) && trim($envKey) !== '') { $this->aiApiKey = trim($envKey); }
        $this->newRuleSpaceId = $this->spaces->selection;
        $this->syncNativeContentBlocker();
        if (!$this->isPrivate() && !$skipOnboarding && !$profiles->onboardingCompleted()) {
            $this->onboardingVisible = true; $this->onboardingStage = 0;
        }
        if (!$this->isPrivate() && \MyPHP\Plugins\Updater\Updater::isActive()) {
            $this->updateVersion = \MyPHP\Plugins\Updater\Updater::availableVersion();
            $weak = WeakReference::create($this);
            $this->unsubscribeUpdater = \MyPHP\Plugins\Updater\Updater::onChange(static function () use ($weak): void {
                $s = $weak->get();
                if ($s !== null && !$s->closed) { $s->updateVersion = \MyPHP\Plugins\Updater\Updater::availableVersion(); }
            });
        }
        if (!$this->isPrivate() && $this->restoreSession) {
            foreach ($this->sessionTabs->ordered() as $row) {
                if (!isset($this->spaces->items[$row->spaceId])) { continue; }
                $profileId = $this->spaces->items[$row->spaceId]->profileId;
                $id = $this->tabs->add($row->url, false, $profileId, $row->spaceId, null, $row->tabKey, true, $row->title, $row->position);
                if ($row->selected) { $this->selectedBySpace[$row->spaceId] = $id; }
            }
            $active = $this->selectedBySpace[$this->spaces->selection] ?? '';
            if (($this->tabs->items[$active]['spaceId'] ?? null) === $this->spaces->selection) {
                $this->tabs->selection = $active;
                $this->address = $this->tabs->displayAddress();
            }
        }
    }

    public function persistSession(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->sessionTabs->sync($this->tabs->items, $this->selectedBySpace, $this->spaces->selection, $this->tabs->selection); }
        catch (Throwable) { Logger::warn('Browser could not persist session tabs', 'browser'); }
    }

    /** Lazily loads the currently selected restored ordinary tab once the window is ready. */
    public function ensureActiveLoaded(): void
    {
        if ($this->tabs->selection !== '') { $this->ensureTabLoaded($this->tabs->selection); }
        if ($this->isSplit()) {
            if ($this->splitLeftId !== null) { $this->ensureTabLoaded($this->splitLeftId); }
            if ($this->splitRightId !== null) { $this->ensureTabLoaded($this->splitRightId); }
        }
    }

    public function ensureTabLoaded(string $id): void
    {
        if ($this->closed || $this->window === null || $this->window->isDestroyed()) { return; }
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || $tab['spaceId'] !== $this->spaces->selection || $tab['url'] === 'about:blank'
            || isset($this->views[$id]) || $tab['loading']) { return; }
        $url = $tab['url'];
        App::go(function () use ($id, $url): void {
            try { $this->navigateTab($id, $url); }
            catch (Throwable $e) { if ($this->tabs->selection === $id) { $this->report($e->getMessage()); } }
        });
    }

    public function canReopenClosedTab(): bool { return $this->closedTabs !== []; }
    public function updateClosedMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== null && Window::focused() !== $this->window) { return; }
        $item = App::menu()?->itemById('browser-reopen-tab');
        if ($item !== null && $item->isEnabled() !== ($this->closedTabs !== [])) { $item->setEnabled($this->closedTabs !== []); }
    }
    public function reopenClosedTab(): void
    {
        if ($this->closed || $this->window?->isDestroyed() || $this->closedTabs === []) { return; }
        $entry = array_pop($this->closedTabs);
        $this->updateClosedMenu();
        if (!$this->isPrivate() && $entry['spaceId'] !== null && isset($this->spaces->items[$entry['spaceId']]) && $entry['spaceId'] !== $this->spaces->selection) {
            $this->switchSpace($entry['spaceId']);
        }
        $this->openTab($entry['url']);
    }
    public function switchAdjacentSpace(int $delta): void
    {
        if ($this->isPrivate() || $this->closed || count($this->spaces->items) <= 1) { return; }
        $keys = array_keys($this->spaces->items);
        $idx = array_search($this->spaces->selection, $keys, true);
        if ($idx === false) { return; }
        $next = ($idx + $delta + count($keys)) % count($keys);
        $this->switchSpace($keys[$next]);
    }
    public function toggleSidebar(): void
    {
        $this->visibility = $this->visibility === \NavigationSplitViewVisibility::detailOnly
            ? \NavigationSplitViewVisibility::all : \NavigationSplitViewVisibility::detailOnly;
        if ($this->visibility !== \NavigationSplitViewVisibility::detailOnly) {
            $this->hoverSidebarVisible = false;
        }
    }
    public function setHoverSidebarVisible(bool $visible): void
    {
        if ($this->closed || $this->visibility !== \NavigationSplitViewVisibility::detailOnly) {
            $this->hoverSidebarVisible = false;
            return;
        }
        $this->hoverSidebarVisible = $visible;
    }
    public function showToast(string $icon, string $text, ?string $subtitle = null, float $duration = 2.2): void
    {
        if ($this->closed) { return; }
        $this->toast = ['icon' => $icon, 'text' => $text, 'subtitle' => $subtitle];
        $gen = ++$this->toastGen;
        if ($this->window === null || $duration <= 0.0) { return; }
        $weak = WeakReference::create($this);
        App::after($duration, static function () use ($weak, $gen): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->toastGen === $gen) { $s->toast = null; }
        });
    }
    public function dismissToast(): void
    {
        ++$this->toastGen;
        $this->toast = null;
    }
    private function syncLoadingBar(bool $loading): void
    {
        $gen = ++$this->loadingBarGen;
        if ($loading) {
            $this->loadingBarVisible = true;
            $this->loadingProgress = max(0.18, min(0.85, $this->loadingProgress > 0.0 ? $this->loadingProgress : 0.18));
            if ($this->window === null) { return; }
            $weak = WeakReference::create($this);
            $tick = null;
            $tick = static function () use ($weak, $gen, &$tick): void {
                $s = $weak->get();
                if ($s === null || $s->closed || $s->loadingBarGen !== $gen || !$s->loadingBarVisible) { return; }
                if ($s->loadingProgress < 0.88) {
                    $s->loadingProgress = min(0.88, $s->loadingProgress + (0.9 - $s->loadingProgress) * 0.22);
                    App::after(0.18, $tick);
                }
            };
            App::after(0.18, $tick);
            return;
        }
        if (!$this->loadingBarVisible) {
            $this->loadingProgress = 0.0;
            return;
        }
        $this->loadingProgress = 1.0;
        if ($this->window === null) {
            $this->loadingBarVisible = false;
            $this->loadingProgress = 0.0;
            return;
        }
        $weak = WeakReference::create($this);
        App::after(0.28, static function () use ($weak, $gen): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->loadingBarGen === $gen) {
                $s->loadingBarVisible = false;
                $s->loadingProgress = 0.0;
            }
        });
    }
    /** @return list<string> MRU tab IDs in this window (max $limit). */
    public function recentTabs(int $limit = 8): array
    {
        $out = [];
        $active = $this->tabs->selection;
        if ($active !== '' && isset($this->tabs->items[$active])) { $out[] = $active; }
        foreach ($this->recentTabIds as $id) {
            if (isset($this->tabs->items[$id]) && !in_array($id, $out, true)) { $out[] = $id; }
            if (count($out) >= $limit) { return $out; }
        }
        foreach ($this->visibleTabs() as $row) {
            if (!in_array($row['id'], $out, true)) { $out[] = $row['id']; }
            if (count($out) >= $limit) { return $out; }
        }
        return $out;
    }
    public function stepTabSwitcher(int $delta = 1): void
    {
        if ($this->closed) { return; }
        if ($this->tabSwitcher !== null) {
            $items = array_values(array_filter($this->tabSwitcher['items'], fn(string $id) => isset($this->tabs->items[$id])));
            if (count($items) < 2) { $this->tabSwitcher = null; return; }
            $count = count($items);
            $idx = ($this->tabSwitcher['index'] + $delta + $count) % $count;
            $this->tabSwitcher = ['items' => $items, 'index' => $idx];
            return;
        }
        $items = $this->recentTabs(8);
        if (count($items) < 2) { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $count = count($items);
        $idx = ($delta + $count) % $count;
        $this->tabSwitcher = ['items' => $items, 'index' => $idx];
    }
    public function commitTabSwitcher(?string $tabId = null): void
    {
        if ($this->tabSwitcher === null) { return; }
        $items = $this->tabSwitcher['items'];
        $target = $tabId ?? ($items[$this->tabSwitcher['index']] ?? null);
        $this->tabSwitcher = null;
        if ($target === null || !isset($this->tabs->items[$target])) { return; }
        $row = $this->tabs->items[$target];
        if (!$this->isPrivate() && $row['spaceId'] !== null && $row['spaceId'] !== $this->spaces->selection && isset($this->spaces->items[$row['spaceId']])) {
            $this->spaces->select($row['spaceId']);
        }
        $this->tabs->selection = $target;
        $this->selectionChanged();
    }
    public function cancelTabSwitcher(): void
    {
        $this->tabSwitcher = null;
    }
    private function recordRecentTab(string $id): void
    {
        $this->recentTabIds = array_values(array_filter($this->recentTabIds, static fn(string $x) => $x !== $id));
        array_unshift($this->recentTabIds, $id);
        if (count($this->recentTabIds) > 32) { $this->recentTabIds = array_slice($this->recentTabIds, 0, 32); }
    }
    public function retryFailedLoad(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        $err = $tab['loadError'] ?? null;
        if ($tab === null || $err === null) { return; }
        $url = $err['url'] !== '' ? $err['url'] : $tab['url'];
        $this->tabs->update($id, ['loadError' => null]);
        if ($url !== '' && $url !== 'about:blank') {
            try { $this->navigateTab($id, $url); }
            catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    public function currentHost(): string
    {
        $url = $this->tabs->displayAddress();
        if ($url === '') { return ''; }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return ''; }
        return strtolower((string)parse_url($url, PHP_URL_HOST));
    }
    public function savedZoomForHost(string $host): float
    {
        $key = strtolower(trim($host));
        if ($key === '') { return 1.0; }
        return $this->isPrivate() ? ($this->privateZoomLevels[$key] ?? 1.0) : $this->profiles->siteZoom($key);
    }
    public static function nextZoomPreset(float $current, int $direction): float
    {
        if ($direction === 0) { return 1.0; }
        if ($direction > 0) {
            foreach (self::ZOOM_PRESETS as $p) {
                if ($p > $current + 0.01) { return $p; }
            }
            return 2.0;
        }
        foreach (array_reverse(self::ZOOM_PRESETS) as $p) {
            if ($p < $current - 0.01) { return $p; }
        }
        return 0.5;
    }
    public function setSiteZoomFactor(float $factor): void
    {
        if ($this->closed || ($tab = $this->tabs->active()) === null) { return; }
        $clamped = max(0.5, min(2.0, round($factor, 2)));
        $view = $this->activeView();
        if ($view !== null && !$view->isDestroyed()) {
            try { $view->page()->setZoomFactor($clamped); }
            catch (Throwable $e) { $this->report($e->getMessage()); return; }
        }
        $this->tabs->update($tab['id'], ['zoom' => $clamped]);
        $host = $this->currentHost();
        if ($host !== '') {
            if ($this->isPrivate()) {
                if (abs($clamped - 1.0) < 0.005) { unset($this->privateZoomLevels[$host]); }
                else { $this->privateZoomLevels[$host] = $clamped; }
            } else {
                $this->profiles->setSiteZoom($host, $clamped);
            }
        }
        $this->showToast('magnifyingglass', 'Zoom ' . (int)round($clamped * 100) . '%');
    }
    private function applySavedZoom(string $id, string $url): void
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') { return; }
        $saved = $this->savedZoomForHost($host);
        $view = $this->views[$id] ?? null;
        if ($view !== null && !$view->isDestroyed()) {
            try {
                if (abs($view->page()->zoomFactor() - $saved) >= 0.01) { $view->page()->setZoomFactor($saved); }
            } catch (Throwable) {}
        }
        $this->tabs->update($id, ['zoom' => $saved]);
    }
    public function openSiteSettings(): void
    {
        if ($this->closed || $this->currentHost() === '') { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->siteSettingsPermissions = [];
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($view !== null && !$view->isDestroyed() && $origin !== null) {
            try { $this->siteSettingsPermissions = $view->page()->sitePermissions($origin); }
            catch (Throwable) {}
        }
        $this->siteSettingsVisible = true;
    }
    public function closeSiteSettings(): void
    {
        $this->siteSettingsVisible = false;
    }
    public function toggleSiteSettings(): void
    {
        if ($this->siteSettingsVisible) { $this->closeSiteSettings(); }
        else { $this->openSiteSettings(); }
    }
    public function resetSiteSettingsPermissions(): void
    {
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($view === null || $view->isDestroyed() || $origin === null) { return; }
        try {
            $view->page()->resetSitePermissions($origin);
            $this->siteSettingsPermissions = $view->page()->sitePermissions($origin);
            $this->showToast('checkmark.shield', 'Site permissions reset');
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function isDevToolsOpened(): bool
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) { return false; }
        try { return $view->page()->isDevToolsOpened(); }
        catch (Throwable) { return false; }
    }
    public function toggleDevTools(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) { return; }
        try {
            $page = $view->page();
            if ($page->isDevToolsOpened()) { $page->closeDevTools(); }
            else { $page->openDevTools(); }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    // --- M3.7: Split View (ref: Nook SplitViewManager) ---
    public function isSplit(): bool
    {
        if ($this->splitLeftId === null || $this->splitRightId === null || $this->splitLeftId === $this->splitRightId) { return false; }
        $l = $this->tabs->items[$this->splitLeftId] ?? null;
        $r = $this->tabs->items[$this->splitRightId] ?? null;
        if ($l === null || $r === null) { return false; }
        return $this->tabVisibleInSpace($l, $this->spaces->selection) && $this->tabVisibleInSpace($r, $this->spaces->selection);
    }
    public function isInSplit(string $id): bool
    {
        return $this->isSplit() && ($this->splitLeftId === $id || $this->splitRightId === $id);
    }
    public function splitSideOf(string $id): ?string
    {
        if (!$this->isSplit()) { return null; }
        if ($this->splitLeftId === $id) { return 'left'; }
        if ($this->splitRightId === $id) { return 'right'; }
        return null;
    }
    public function viewForTab(string $id): ?WebView
    {
        $tab = $this->tabs->items[$id] ?? null;
        return $tab !== null && $this->tabVisibleInSpace($tab, $this->spaces->selection) ? ($this->views[$id] ?? null) : null;
    }
    public function enterSplit(string $tabId, string $side = 'right'): void
    {
        if ($this->closed || !isset($this->tabs->items[$tabId])) { return; }
        $target = $this->tabs->items[$tabId];
        if (!$this->tabVisibleInSpace($target, $this->spaces->selection)) { return; }
        if ($this->isSplit()) {
            $left = $side === 'left' ? $tabId : $this->splitLeftId;
            $right = $side === 'right' ? $tabId : $this->splitRightId;
            if ($left === $right) { return; }
            $this->splitLeftId = $left;
            $this->splitRightId = $right;
            $this->tabs->selection = $tabId;
            $this->selectionChanged();
            return;
        }
        $current = $this->tabs->selection;
        if ($current === '' || $current === $tabId || !isset($this->tabs->items[$current])) { return; }
        $this->splitLeftId = $side === 'left' ? $tabId : $current;
        $this->splitRightId = $side === 'left' ? $current : $tabId;
        $this->splitFraction = 0.5;
        $this->ensureTabLoaded($this->splitLeftId);
        $this->ensureTabLoaded($this->splitRightId);
        $this->showToast('rectangle.split.2x1', 'Split View active');
    }
    public function openNewTabInSplit(string $url = 'about:blank', string $side = 'right'): void
    {
        if ($this->closed || $this->tabs->selection === '') { return; }
        $prev = $this->tabs->selection;
        $id = $this->tabs->add($url, false, $this->activeProfile(), $this->spaces->selection);
        if ($url !== 'about:blank' && $this->window !== null && !$this->window->isDestroyed()) {
            try { $this->navigateTab($id, $url); } catch (Throwable) {}
        }
        $this->tabs->selection = $prev;
        $this->enterSplit($id, $side);
    }
    public function swapSplitPanes(): void
    {
        if (!$this->isSplit()) { return; }
        [$this->splitLeftId, $this->splitRightId] = [$this->splitRightId, $this->splitLeftId];
    }
    public function exitSplit(string $keep = 'active'): void
    {
        if ($this->splitLeftId === null && $this->splitRightId === null) { return; }
        $left = $this->splitLeftId; $right = $this->splitRightId;
        $this->splitLeftId = $this->splitRightId = null;
        $this->splitDragStart = null;
        $target = match ($keep) {
            'left' => $left,
            'right' => $right,
            default => $this->tabs->selection,
        };
        if ($target !== null && isset($this->tabs->items[$target])) {
            $this->tabs->selection = $target;
            $this->selectionChanged();
        }
    }
    public function resizeSplit(float $deltaX, float $totalWidth): void
    {
        if (!$this->isSplit() || $totalWidth <= 80.0) { return; }
        if ($this->splitDragStart === null) { $this->splitDragStart = $this->splitFraction; }
        $this->splitFraction = max(0.2, min(0.8, $this->splitDragStart + $deltaX / $totalWidth));
    }
    public function finishSplitResize(): void { $this->splitDragStart = null; }
    public function resetSplitFraction(): void { $this->splitFraction = 0.5; $this->splitDragStart = null; }
    // --- M3.7: Peek Preview Overlay (ref: Nook PeekManager) ---
    public function openPeek(string $url, string $title = ''): void
    {
        if ($this->closed) { return; }
        $url = trim($url);
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return; }
        // Tapping the same link toggles Peek closed (Nook PeekManager).
        if ($this->peek !== null && $this->peek['url'] === $url) {
            $this->dismissPeek();
            return;
        }
        $this->dismissPeek();
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->siteSettingsVisible = false;
        $host = (string)(parse_url($url, PHP_URL_HOST) ?? $url);
        $this->peek = ['url' => $url, 'title' => trim($title) !== '' ? trim($title) : $host, 'view' => null, 'loading' => true];
        if ($this->window === null || $this->window->isDestroyed()) { return; }
        $weak = WeakReference::create($this);
        App::go(function () use ($weak, $url): void {
            $s = $weak->get();
            if ($s === null || $s->closed || $s->peek === null || $s->peek['url'] !== $url || $s->window === null || $s->window->isDestroyed()) { return; }
            try {
                $opts = $s->isPrivate()
                    ? new WebViewOptions(engine: WebEngine::Chromium, url: $url, profile: $s->private)
                    : new WebViewOptions(engine: WebEngine::Chromium, url: $url, profile: $s->activeProfile() !== null ? Profile::named($s->activeProfile()) : Profile::default());
                $view = new WebView($s->window, $opts);
                $view->page()->on('titleChanged', static function (TitleEvent $e) use ($weak, $url): void {
                    $st = $weak->get();
                    if ($st !== null && $st->peek !== null && $st->peek['url'] === $url && $e->title !== '') {
                        $st->peek = [...$st->peek, 'title' => $e->title];
                    }
                });
                $view->page()->on('loadingChanged', static function (bool $loading) use ($weak, $url): void {
                    $st = $weak->get();
                    if ($st !== null && $st->peek !== null && $st->peek['url'] === $url) {
                        $st->peek = [...$st->peek, 'loading' => $loading];
                    }
                });
                $s->peek = [...$s->peek, 'view' => $view];
            } catch (Throwable) {}
        });
    }
    public function dismissPeek(): void
    {
        if ($this->peek === null) { return; }
        ($this->peek['view'] ?? null)?->destroy();
        $this->peek = null;
    }
    public function expandPeekToTab(): void
    {
        if ($this->peek === null) { return; }
        $url = $this->peek['url']; $title = $this->peek['title'];
        $this->dismissPeek();
        $this->openTab($url, true);
        if (($active = $this->tabs->selection) !== '' && $title !== '') {
            $this->tabs->titleChanged($active, $title);
        }
    }
    public function expandPeekToSplit(): void
    {
        if ($this->peek === null) { return; }
        $url = $this->peek['url']; $title = $this->peek['title'];
        $this->dismissPeek();
        if ($this->tabs->selection === '') {
            $this->openTab($url, true);
            return;
        }
        $this->openNewTabInSplit($url, 'right');
        if ($this->splitRightId !== null && $title !== '') {
            $this->tabs->titleChanged($this->splitRightId, $title);
        }
    }
    public function adoptMiniIntoSpace(?string $spaceId = null): void
    {
        if (!$this->miniMode || $this->onAdoptMini === null) { return; }
        $url = $this->tabs->displayAddress();
        if ($url === '') { return; }
        ($this->onAdoptMini)($url, $spaceId);
    }
    // --- M3.8: Media Controls, Audio Mute, Print & PDF Controls ---
    public function toggleTabMute(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) { return; }
        $next = !($row['muted'] ?? false);
        $view = $this->views[$id] ?? null;
        if ($view !== null && !$view->isDestroyed()) {
            try { $view->page()->setAudioMuted($next); }
            catch (Throwable $e) { $this->report($e->getMessage()); return; }
        }
        $this->tabs->update($id, ['muted' => $next]);
        $this->showToast($next ? 'speaker.slash' : 'speaker.wave.2', $next ? 'Tab muted' : 'Tab unmuted');
    }
    public function setTabAudible(string $id, bool $audible): void
    {
        if (!isset($this->tabs->items[$id])) { return; }
        $this->tabs->update($id, ['audible' => $audible]);
    }
    /** Most recent background tab playing or muted media (ref: Nook MediaControlsView). */
    public function audibleBackgroundTab(): ?array
    {
        $active = $this->tabs->selection;
        foreach ($this->recentTabIds as $id) {
            if ($id === $active || !isset($this->tabs->items[$id])) { continue; }
            $row = $this->tabs->items[$id];
            if (($row['audible'] ?? false) || ($row['muted'] ?? false)) { return $row; }
        }
        foreach ($this->tabs->items as $id => $row) {
            if ($id !== $active && (($row['audible'] ?? false) || ($row['muted'] ?? false))) { return $row; }
        }
        return null;
    }
    public function returnToMediaTab(string $id): void
    {
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) { return; }
        if (!$this->isPrivate() && $row['spaceId'] !== null && $row['spaceId'] !== $this->spaces->selection && isset($this->spaces->items[$row['spaceId']])) {
            $this->switchSpace($row['spaceId']);
        }
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }
    public function printCurrentPage(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) { return; }
        try { $view->page()->print(); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function isCurrentPagePdf(): bool
    {
        $url = $this->tabs->displayAddress();
        if ($url === '') { return false; }
        $path = strtolower((string)parse_url($url, PHP_URL_PATH));
        return str_ends_with($path, '.pdf');
    }
    // --- M3.9: Air Traffic Control, Site Search & Launcher Settings ---
    public function setAllowLauncherUrls(bool $allow): void
    {
        $this->allowLauncherUrls = $allow;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setAllowLauncherUrls($allow); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    public function setExternalLinksInMiniWindow(bool $mini): void
    {
        $this->externalLinksInMiniWindow = $mini;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setExternalLinksInMiniWindow($mini); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    /** @return list<array{id:string,domain:string,spaceId:string,enabled:bool}> */
    public function routingRules(): array { return $this->isPrivate() ? [] : $this->profiles->routingRules(); }
    public function addRoutingRule(string $domain, string $spaceId): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $dom = BrowserRouting::normalizeDomain($domain);
        if ($dom === '' || !isset($this->spaces->items[$spaceId])) { return null; }
        $rules = $this->profiles->routingRules();
        $id = Profile::newId();
        $rules[] = ['id' => $id, 'domain' => $dom, 'spaceId' => $spaceId, 'enabled' => true];
        $this->profiles->setRoutingRules($rules);
        $this->newRuleDomain = '';
        return $id;
    }
    public function toggleRoutingRule(string $ruleId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $rules = $this->profiles->routingRules();
        foreach ($rules as &$r) {
            if ($r['id'] === $ruleId) { $r['enabled'] = !$r['enabled']; break; }
        }
        unset($r);
        $this->profiles->setRoutingRules($rules);
    }
    public function deleteRoutingRule(string $ruleId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $rules = array_values(array_filter($this->profiles->routingRules(), static fn(array $r) => $r['id'] !== $ruleId));
        $this->profiles->setRoutingRules($rules);
    }
    /** Matches URL against Air Traffic Control rules and routes to target Space (never in private windows or OAuth flows). */
    public function routeUrl(string $url, bool $fromPage = false): bool
    {
        if ($this->isPrivate() || $this->closed) { return false; }
        if ($fromPage && BrowserRouting::isLikelyOAuth($url)) { return false; }
        $target = BrowserRouting::matchSpace($url, $this->profiles->routingRules(), array_keys($this->spaces->items));
        if ($target === null || $target === $this->spaces->selection || !isset($this->spaces->items[$target])) { return false; }
        $this->switchSpace($target);
        $this->openTab($url, true);
        $this->showToast('arrow.triangle.branch', 'Routed to ' . $this->spaces->items[$target]->name);
        return true;
    }
    /** @return list<array{id:string,keyword:string,name:string,template:string}> */
    public function siteSearches(): array { return $this->isPrivate() ? [] : $this->profiles->siteSearches(); }
    public function addSiteSearch(string $keyword, string $name, string $template): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $kw = strtolower(trim($keyword)); $name = trim($name); $tpl = trim($template);
        if ($kw === '' || str_contains($kw, ' ') || $name === '' || !BrowserRouting::validSearchTemplate($tpl)) { return null; }
        $list = array_values(array_filter($this->profiles->siteSearches(), static fn(array $e) => $e['keyword'] !== $kw));
        $id = Profile::newId();
        $list[] = ['id' => $id, 'keyword' => $kw, 'name' => $name, 'template' => $tpl];
        $this->profiles->setSiteSearches($list);
        $this->newSearchKeyword = $this->newSearchName = $this->newSearchTemplate = '';
        return $id;
    }
    public function deleteSiteSearch(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = array_values(array_filter($this->profiles->siteSearches(), static fn(array $e) => $e['id'] !== $id));
        $this->profiles->setSiteSearches($list);
    }
    public function findSpaceByNameOrId(string $query): ?string
    {
        $q = trim($query);
        if ($q === '') { return null; }
        if (isset($this->spaces->items[$q])) { return $q; }
        $lower = mb_strtolower($q);
        foreach ($this->spaces->items as $sp) {
            if (mb_strtolower($sp->name) === $lower) { return $sp->spaceId; }
        }
        return null;
    }
    // --- M3.10: Built-in Ad & Tracker Blocker ---
    public function filterListsDir(): string
    {
        return rtrim(App::path(PathName::UserData), '/') . '/FilterLists';
    }
    /** @return list<string> */
    public function enabledFilterLists(): array { return $this->profiles->enabledFilterLists(); }
    public function toggleFilterList(string $listId, bool $on): void
    {
        if ($this->isPrivate() || $this->closed || !isset(BrowserFilterLists::CATALOG[$listId])) { return; }
        $list = $this->profiles->enabledFilterLists();
        if ($on && !in_array($listId, $list, true)) { $list[] = $listId; }
        elseif (!$on) { $list = array_values(array_filter($list, static fn(string $x) => $x !== $listId)); }
        $this->profiles->setEnabledFilterLists($list);
        $this->filterLists->loadFromCache($this->filterListsDir(), $list);
        $this->syncNativeContentBlocker();
    }
    public function updateFilterLists(): void
    {
        if ($this->isPrivate() || $this->closed || $this->updatingFilterLists) { return; }
        $this->updatingFilterLists = true;
        $dir = $this->filterListsDir();
        $ids = $this->profiles->enabledFilterLists();
        App::go(function () use ($dir, $ids): void {
            try {
                $res = $this->filterLists->refreshFromNetwork($dir, $ids);
                if (!$this->closed) {
                    $this->profiles->setFilterListsUpdatedAt(time());
                    $this->syncNativeContentBlocker();
                    $this->showToast('checkmark.shield', 'Filter lists updated (' . $res['rules'] . ' rules)');
                }
            } catch (Throwable $e) {
                if (!$this->closed) { $this->report($e->getMessage()); }
            } finally {
                if (!$this->closed) { $this->updatingFilterLists = false; }
            }
        });
    }
    public function syncNativeContentBlocker(): void
    {
        if (method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'configureContentBlocker')) {
            $merged = array_values(array_unique(array_merge(
                BrowserContentBlocker::DEFAULT_BLOCKED_DOMAINS,
                $this->filterLists->blockedDomains(),
            )));
            \MyPHP\Plugins\Chromium\Runtime::configureContentBlocker(
                $this->adBlockerEnabled,
                $merged,
                $this->adBlockerAllowlist(),
            );
        }
    }
    public function applyCosmeticBlockerToTab(string $id): void
    {
        if ($this->closed) { return; }
        $view = $this->views[$id] ?? null;
        $tab = $this->tabs->items[$id] ?? null;
        if ($view === null || $view->isDestroyed() || $tab === null) { return; }
        $host = strtolower((string)parse_url($tab['url'], PHP_URL_HOST));
        $css = ($host !== '' && $this->isHostBlockingAds($host)) ? $this->filterLists->cosmeticCssForHost($host) : '';
        try {
            if (method_exists($view->page(), 'applyStyle')) { $view->page()->applyStyle('adblock-cosmetic', $css); }
        } catch (Throwable) {}
    }
    public function setAdBlockerEnabled(bool $on): void
    {
        $this->adBlockerEnabled = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setAdBlockerEnabled($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
        $this->syncNativeContentBlocker();
    }
    public function setStripTrackingParams(bool $on): void
    {
        $this->stripTrackingParams = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setStripTrackingParams($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    /** @return list<string> */
    public function adBlockerAllowlist(): array { return $this->isPrivate() ? [] : $this->profiles->adBlockerAllowlist(); }
    public function isHostBlockingAds(string $host): bool
    {
        if (!$this->adBlockerEnabled || $host === '') { return false; }
        return BrowserContentBlocker::coveringAllowlistRule($host, $this->adBlockerAllowlist()) === null;
    }
    public function setHostBlockingAds(string $host, bool $block): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $dom = BrowserRouting::normalizeDomain($host);
        if ($dom === '') { return; }
        $list = $this->profiles->adBlockerAllowlist();
        if ($block) {
            $list = array_values(array_filter($list, static fn(string $d) => $d !== $dom));
        } elseif (!in_array($dom, $list, true)) {
            $list[] = $dom;
        }
        $this->profiles->setAdBlockerAllowlist($list);
        $this->syncNativeContentBlocker();
        $this->showToast('hand.raised', $block ? "Blocking ads on {$dom}" : "Paused ad blocker on {$dom}");
    }
    public function removeAdBlockerAllowlist(string $domain): void
    {
        $this->setHostBlockingAds($domain, true);
    }
    public function continueBlockedPage(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        $url = $tab['blockedUrl'] ?? null;
        if ($tab === null || $url === null) { return; }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host !== '') { $this->sessionBlockedBypass[$host] = true; }
        $this->tabs->update($id, ['blockedUrl' => null]);
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try { $this->navigateTab($id, $url); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    public function leaveBlockedPage(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || ($tab['blockedUrl'] ?? null) === null) { return; }
        $this->tabs->update($id, ['blockedUrl' => null]);
        if ($tab['url'] === 'about:blank') { $this->closeTab($id); }
    }
    // --- M3.11: Boosts & Site Tweaks ---
    /** @return list<array{id:string,host:string,name:string,enabled:bool,fontFamily:string,fontScale:int,customCss:string}> */
    public function boosts(): array { return $this->isPrivate() ? [] : $this->profiles->boosts(); }
    /** @return array<string,bool> */
    public function siteTweaks(): array { return $this->isPrivate() ? [] : $this->profiles->siteTweaks(); }
    public function setSiteTweak(string $key, bool $on): void
    {
        if ($this->isPrivate() || $this->closed || !isset(BrowserBoosts::SITE_TWEAKS[$key])) { return; }
        $tweaks = $this->profiles->siteTweaks();
        if ($on) { $tweaks[$key] = true; } else { unset($tweaks[$key]); }
        $this->profiles->setSiteTweaks($tweaks);
        if ($this->tabs->selection !== '') { $this->applyBoostsToTab($this->tabs->selection); }
    }
    public function openBoostEditor(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $host = BrowserRouting::normalizeDomain($this->currentHost());
        if ($host === '') { return; }
        $this->closeSiteSettings();
        $this->dismissAddress();
        $existing = null;
        foreach ($this->profiles->boosts() as $b) {
            if ($b['host'] === $host) { $existing = $b; break; }
        }
        $this->boostDraftId = $existing['id'] ?? '';
        $this->boostDraftHost = $host;
        $this->boostDraftName = $existing['name'] ?? ($host . ' Boost');
        $this->boostDraftFont = $existing['fontFamily'] ?? '';
        $this->boostDraftScale = $existing['fontScale'] ?? 100;
        $this->boostDraftCss = $existing['customCss'] ?? '';
        $this->boostDraftZaps = $existing['zapSelectors'] ?? [];
        $this->boostDraftZapInput = '';
        $this->boostDraftEnabled = $existing['enabled'] ?? true;
        $this->boostEditorVisible = true;
    }
    public function addBoostZap(string $selector): bool
    {
        $sel = trim($selector);
        if (!BrowserBoosts::safeSelector($sel)) { return false; }
        if (!in_array($sel, $this->boostDraftZaps, true)) { $this->boostDraftZaps[] = $sel; }
        $this->boostDraftZapInput = '';
        return true;
    }
    public function removeBoostZap(string $selector): void
    {
        $this->boostDraftZaps = array_values(array_filter($this->boostDraftZaps, static fn(string $s) => $s !== $selector));
    }
    public function exportBoostJson(): string
    {
        $json = BrowserBoosts::exportJson([
            'host' => $this->boostDraftHost, 'name' => $this->boostDraftName,
            'fontFamily' => $this->boostDraftFont, 'fontScale' => $this->boostDraftScale,
            'zapSelectors' => $this->boostDraftZaps, 'customCss' => $this->boostDraftCss,
        ]);
        Clipboard::writeText($json);
        $this->showToast('doc.on.doc', 'Copied Boost JSON');
        return $json;
    }
    public function importBoostJson(string $json): bool
    {
        $parsed = BrowserBoosts::importJson($json);
        if ($parsed === null) { $this->report('Invalid Boost JSON format.'); return false; }
        $this->boostDraftHost = $parsed['host'];
        $this->boostDraftName = $parsed['name'];
        $this->boostDraftFont = $parsed['fontFamily'];
        $this->boostDraftScale = $parsed['fontScale'];
        $this->boostDraftZaps = $parsed['zapSelectors'];
        $this->boostDraftCss = $parsed['customCss'];
        $this->boostDraftEnabled = true;
        $this->showToast('square.and.arrow.down', 'Imported Boost draft for ' . $parsed['host']);
        return true;
    }
    public function setThemeAppearance(string $appearance): void
    {
        if ($this->themeDraft === null || !isset(BrowserTheme::APPEARANCES[$appearance])) { return; }
        $this->themeDraft->appearance = $appearance;
        $this->commitTheme();
    }
    public function startInteractiveZap(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed() || !method_exists($view->page(), 'setZapMode')) { return; }
        $this->closeBoostEditor();
        $view->page()->setZapMode(true);
        $this->showToast('wand.and.stars', 'Click any element to hide it', 'CSS selector copied to clipboard · Esc to cancel');
    }
    public function closeBoostEditor(): void { $this->boostEditorVisible = false; }
    public function saveBoostDraft(): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $host = BrowserRouting::normalizeDomain($this->boostDraftHost);
        if ($host === '') { return null; }
        $list = $this->profiles->boosts();
        $id = $this->boostDraftId !== '' ? $this->boostDraftId : Profile::newId();
        $entry = [
            'id' => $id, 'host' => $host,
            'name' => trim($this->boostDraftName) !== '' ? trim($this->boostDraftName) : $host,
            'enabled' => $this->boostDraftEnabled,
            'fontFamily' => isset(BrowserBoosts::FONT_FAMILIES[$this->boostDraftFont]) ? $this->boostDraftFont : '',
            'fontScale' => max(75, min(150, $this->boostDraftScale)),
            'zapSelectors' => $this->boostDraftZaps,
            'customCss' => substr($this->boostDraftCss, 0, 32768),
        ];
        $replaced = false;
        foreach ($list as &$b) {
            if ($b['id'] === $id) { $b = $entry; $replaced = true; break; }
        }
        unset($b);
        if (!$replaced) { $list[] = $entry; }
        $this->profiles->setBoosts($list);
        $this->boostDraftId = $id;
        $this->boostEditorVisible = false;
        if ($this->tabs->selection !== '') { $this->applyBoostsToTab($this->tabs->selection); }
        $this->showToast('paintbrush.pointed', 'Saved Boost for ' . $host);
        return $id;
    }
    public function toggleBoost(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = $this->profiles->boosts();
        foreach ($list as &$b) {
            if ($b['id'] === $id) { $b['enabled'] = !$b['enabled']; break; }
        }
        unset($b);
        $this->profiles->setBoosts($list);
        if ($this->tabs->selection !== '') { $this->applyBoostsToTab($this->tabs->selection); }
    }
    public function deleteBoost(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = array_values(array_filter($this->profiles->boosts(), static fn(array $b) => $b['id'] !== $id));
        $this->profiles->setBoosts($list);
        if ($this->boostDraftId === $id) { $this->boostEditorVisible = false; }
        if ($this->tabs->selection !== '') { $this->applyBoostsToTab($this->tabs->selection); }
    }
    public function applyBoostsToTab(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $view = $this->views[$id] ?? null;
        $tab = $this->tabs->items[$id] ?? null;
        if ($view === null || $view->isDestroyed() || $tab === null) { return; }
        $host = strtolower((string)parse_url($tab['url'], PHP_URL_HOST));
        if ($host === '') { return; }
        $css = BrowserBoosts::compileCss($this->profiles->boosts(), $host, $this->profiles->siteTweaks());
        try {
            if (method_exists($view->page(), 'applyStyle')) { $view->page()->applyStyle('boost', $css); }
        } catch (Throwable) {}
    }
    // --- M5.2 & M5.3: AI Assistant & DevMCPServer ---
    public function setAiAssistantEnabled(bool $on): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->aiAssistantEnabled = $on;
        if (!$on) { $this->aiSidebarVisible = false; }
        try { $this->profiles->setAiAssistantEnabled($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function setAiConfig(string $provider, string $endpoint, string $model): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $this->profiles->setAiConfig($provider, $endpoint, $model);
            $this->aiProvider = $this->profiles->aiProvider();
            $this->aiEndpoint = $this->profiles->aiEndpoint();
            $this->aiModel = $this->profiles->aiModel();
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function toggleAiSidebar(): void
    {
        if ($this->isPrivate() || $this->closed || !$this->aiAssistantEnabled) { return; }
        $this->aiSidebarVisible = !$this->aiSidebarVisible;
    }
    public function clearAiChat(): void
    {
        $this->aiMessages = [];
        $this->aiDraft = '';
    }
    public function sendAiMessage(?string $overrideReply = null): void
    {
        if ($this->isPrivate() || $this->closed || !$this->aiAssistantEnabled || $this->aiLoading) { return; }
        $text = trim($this->aiDraft);
        if ($text === '') { return; }
        $this->aiDraft = '';
        $this->aiMessages[] = ['id' => Profile::newId(), 'role' => 'user', 'content' => $text];
        if ($overrideReply !== null) {
            $this->aiMessages[] = ['id' => Profile::newId(), 'role' => 'assistant', 'content' => $overrideReply];
            return;
        }
        $tab = $this->tabs->active();
        $ctx = ($tab !== null && $tab['url'] !== 'about:blank') ? ['title' => $tab['title'], 'url' => $tab['url']] : null;
        $msgs = $this->aiMessages;
        $endpoint = $this->aiEndpoint; $model = $this->aiModel; $key = $this->aiApiKey;
        $this->aiLoading = true;
        $replyId = Profile::newId();
        $this->aiMessages[] = ['id' => $replyId, 'role' => 'assistant', 'content' => '…'];
        $replyIdx = count($this->aiMessages) - 1;
        App::go(function () use ($endpoint, $model, $key, $msgs, $ctx, $replyIdx, $replyId): void {
            try {
                $reply = BrowserAIAssistant::streamChat($endpoint, $model, $key, $msgs, $ctx, function (string $_chunk, string $full) use ($replyIdx, $replyId): void {
                    if (!$this->closed && ($this->aiMessages[$replyIdx]['id'] ?? null) === $replyId) {
                        $this->aiMessages[$replyIdx]['content'] = $full;
                    }
                });
                if (!$this->closed && ($this->aiMessages[$replyIdx]['id'] ?? null) === $replyId) {
                    $this->aiMessages[$replyIdx]['content'] = $reply;
                }
            } catch (Throwable $e) {
                if (!$this->closed && ($this->aiMessages[$replyIdx]['id'] ?? null) === $replyId) {
                    $this->aiMessages[$replyIdx]['content'] = 'Error: ' . $e->getMessage();
                }
            } finally {
                if (!$this->closed) { $this->aiLoading = false; }
            }
        });
    }
    public function setDevMcpEnabled(bool $on): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->devMcpEnabled = $on;
        try { $this->profiles->setDevMcpEnabled($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        if ($this->onDevMcpToggle !== null) { ($this->onDevMcpToggle)($on); }
    }
    // --- M5.1: Browser Extensions Management & Permission Consent ---
    public function extensionsDir(): string
    {
        return rtrim(App::path(PathName::UserData), '/') . '/Extensions';
    }
    /** @return list<array{id:string,name:string,version:string,manifestVersion:int,description:string,path:string,profileId:?string,shared:bool,enabled:bool,allowInPrivate:bool,permissions:list<string>,hostPermissions:list<string>}> */
    public function extensionsForCurrentProfile(): array
    {
        $prof = $this->activeProfile();
        return array_values(array_filter($this->profiles->extensions(), function (array $e) use ($prof): bool {
            if ($this->isPrivate()) { return $e['enabled'] && $e['allowInPrivate']; }
            return $e['shared'] || $e['profileId'] === $prof;
        }));
    }
    public function pickUnpackedExtension(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $paths = Dialog::open(new OpenDialogOptions(parent: $this->window, title: 'Choose Extension Folder, .zip or .crx', canChooseFiles: true, canChooseDirectories: true,
            filters: [new FileFilter('Browser Extension', ['zip', 'crx'])]));
        if ($paths !== null && isset($paths[0])) { $this->beginInstallExtension($paths[0]); }
    }
    public function beginInstallExtension(string $dir): bool
    {
        if ($this->isPrivate() || $this->closed) { return false; }
        try {
            $meta = BrowserExtensions::inspectSource($dir);
            $meta['consentLines'] = BrowserExtensions::describePermissions($meta['permissions'], $meta['hostPermissions']);
            $this->pendingExtensionConsent = $meta;
            return true;
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return false;
        }
    }
    public function cancelInstallExtension(): void { $this->pendingExtensionConsent = null; }
    public function confirmInstallExtension(?string $stageRoot = null, bool $shared = true): ?string
    {
        if ($this->isPrivate() || $this->closed || $this->pendingExtensionConsent === null) { return null; }
        $meta = $this->pendingExtensionConsent;
        $this->pendingExtensionConsent = null;
        $id = Profile::newId();
        $dest = rtrim($stageRoot ?? $this->extensionsDir(), '/') . '/' . $id;
        try {
            BrowserExtensions::stageDirectory($meta['sourcePath'], $dest);
            $list = $this->profiles->extensions();
            $list[] = [
                'id' => $id, 'name' => $meta['name'], 'version' => $meta['version'],
                'manifestVersion' => $meta['manifestVersion'], 'description' => $meta['description'],
                'path' => $dest, 'profileId' => $shared ? null : $this->activeProfile(),
                'shared' => $shared, 'enabled' => true, 'allowInPrivate' => false,
                'popup' => $meta['popup'] ?? null,
                'permissions' => $meta['permissions'], 'hostPermissions' => $meta['hostPermissions'],
            ];
            $this->profiles->setExtensions($list);
            $this->showToast('puzzlepiece.extension', 'Installed ' . $meta['name'], 'Restart to activate in Chromium');
            return $id;
        } catch (Throwable $e) {
            BrowserExtensions::removeDirectory($dest);
            $this->report($e->getMessage());
            return null;
        }
    }
    public function setExtensionEnabled(string $id, bool $enabled): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = $this->profiles->extensions();
        foreach ($list as &$e) {
            if ($e['id'] === $id) { $e['enabled'] = $enabled; break; }
        }
        unset($e);
        $this->profiles->setExtensions($list);
    }
    public function setExtensionAllowInPrivate(string $id, bool $allow): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = $this->profiles->extensions();
        foreach ($list as &$e) {
            if ($e['id'] === $id) { $e['allowInPrivate'] = $allow; break; }
        }
        unset($e);
        $this->profiles->setExtensions($list);
    }
    public function uninstallExtension(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        if (($this->activeExtensionPopup['id'] ?? null) === $id) { $this->closeExtensionPopup(); }
        $list = $this->profiles->extensions();
        $kept = [];
        foreach ($list as $e) {
            if ($e['id'] === $id) { BrowserExtensions::removeDirectory($e['path']); continue; }
            $kept[] = $e;
        }
        $this->profiles->setExtensions($kept);
        $this->showToast('puzzlepiece.extension', 'Extension removed');
    }
    /** Opens an installed extension's default_popup HTML in a floating popover (ref: Nook Extension toolbar popup). */
    public function openExtensionPopup(string $id): bool
    {
        if ($this->closed) { return false; }
        if (($this->activeExtensionPopup['id'] ?? null) === $id) { $this->closeExtensionPopup(); return true; }
        $ext = null;
        foreach ($this->extensionsForCurrentProfile() as $e) {
            if ($e['id'] === $id && $e['enabled']) { $ext = $e; break; }
        }
        if ($ext === null) { return false; }
        $this->closeExtensionPopup();
        $popupRel = $ext['popup'] ?? null;
        $html = '';
        if ($popupRel !== null) {
            $full = rtrim($ext['path'], '/') . '/' . ltrim($popupRel, '/');
            if (is_file($full) && !is_link($full)) {
                $html = substr((string)@file_get_contents($full), 0, 131072);
            }
        }
        if ($html === '') {
            $html = '<!doctype html><html><body style="font-family:-apple-system,sans-serif;padding:16px"><h3>' . htmlspecialchars($ext['name'], ENT_QUOTES, 'UTF-8') . '</h3><p>Version ' . htmlspecialchars($ext['version'], ENT_QUOTES, 'UTF-8') . '</p></body></html>';
        }
        $view = null;
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try {
                $dataUrl = 'data:text/html;charset=utf-8,' . rawurlencode($html);
                $view = new WebView($this->window, new WebViewOptions(engine: WebEngine::Chromium, url: $dataUrl));
            } catch (Throwable) {}
        }
        $this->activeExtensionPopup = ['id' => $ext['id'], 'name' => $ext['name'], 'html' => $html, 'view' => $view];
        return true;
    }
    public function closeExtensionPopup(): void
    {
        if ($this->activeExtensionPopup === null) { return; }
        ($this->activeExtensionPopup['view'] ?? null)?->destroy();
        $this->activeExtensionPopup = null;
    }
    // --- M5.2b: MCP Client Servers & Look It Up Multi-Page Research ---
    /** @return list<array{id:string,name:string,url:string,enabled:bool}> */
    public function mcpServers(): array { return $this->isPrivate() ? [] : $this->profiles->mcpServers(); }
    public function addMcpServer(string $name, string $url): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $name = trim($name); $url = trim($url);
        if ($name === '' || !BrowserAIAssistant::validEndpoint($url)) { return null; }
        $list = $this->profiles->mcpServers();
        $id = Profile::newId();
        $list[] = ['id' => $id, 'name' => $name, 'url' => $url, 'enabled' => true];
        $this->profiles->setMcpServers($list);
        $this->newMcpName = $this->newMcpUrl = '';
        return $id;
    }
    public function deleteMcpServer(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $list = array_values(array_filter($this->profiles->mcpServers(), static fn(array $s) => $s['id'] !== $id));
        $this->profiles->setMcpServers($list);
    }
    /** Runs a Look It Up multi-page web research digest (ref: Nook v1.7.0 LookupManager). */
    public function runLookItUp(string $query, ?array $mockSources = null): void
    {
        $q = trim($query);
        if ($this->closed || $q === '') { return; }
        $this->dismissAddress();
        if ($mockSources !== null) {
            $this->lookupLoading = false;
            $this->lookupResult = BrowserLookItUp::buildDigest($q, $mockSources);
            return;
        }
        $this->lookupLoading = true;
        $this->lookupResult = ['query' => $q, 'summary' => 'Searching web sources…', 'sources' => []];
        App::go(function () use ($q): void {
            try {
                $sources = BrowserLookItUp::fetchSources($q, 4);
                $aiSum = null;
                if (!$this->isPrivate() && $this->aiAssistantEnabled && $sources !== []) {
                    $context = array_map(static fn(array $s) => $s['title'] . ' (' . $s['host'] . '): ' . $s['snippet'], $sources);
                    try {
                        $aiSum = BrowserAIAssistant::sendChat($this->aiEndpoint, $this->aiModel, $this->aiApiKey, [
                            ['id' => 'lu', 'role' => 'user', 'content' => "Synthesize a concise answer for \"{$q}\" from these sources:\n" . implode("\n", $context)],
                        ]);
                    } catch (Throwable) {}
                }
                if (!$this->closed) {
                    $this->lookupResult = BrowserLookItUp::buildDigest($q, $sources, $aiSum);
                }
            } finally {
                if (!$this->closed) { $this->lookupLoading = false; }
            }
        });
    }
    public function dismissLookItUp(): void { $this->lookupResult = null; $this->lookupLoading = false; }
    // --- M6.1: Arc Max / Tidy Suite, Media Mini-Player & Ask on Page ---
    public function setTidyTabTitles(bool $on): void
    {
        $this->tidyTabTitles = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setTidyTabTitles($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    public function setTidyDownloads(bool $on): void
    {
        $this->tidyDownloads = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setTidyDownloads($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    public function setAutoPiP(bool $on): void
    {
        $this->autoPiP = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setAutoPiP($on); } catch (Throwable $e) { $this->report($e->getMessage()); }
        }
    }
    /** Controls HTML5 media playback on $tabId (0 = play/pause, 1 = next, -1 = previous). */
    public function mediaControl(string $tabId, int $action): void
    {
        $view = $this->views[$tabId] ?? null;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'mediaControl')) {
            try { $view->page()->mediaControl($action); } catch (Throwable) {}
        }
    }
    /** Shortens a tab's title using BrowserTidy::tidyTitle() and sets it as customTitle. */
    public function tidyTabTitle(string $id): bool
    {
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) { return false; }
        $clean = BrowserTidy::tidyTitle($row['customTitle'] ?? $row['title']);
        if ($clean === '' || $clean === ($row['customTitle'] ?? $row['title'])) { return false; }
        $this->tabs->update($id, ['customTitle' => $clean]);
        if (($sid = $row['savedId'] ?? null) !== null && !$this->isPrivate()) {
            try { $this->saved->rename($sid, $clean); } catch (Throwable) {}
        }
        $this->persistSession();
        return true;
    }
    /** Computes suggested download filename, applying Tidy Downloads when enabled. */
    public function suggestedDownloadName(string $rawName, ?string $tabId = null): string
    {
        if (!$this->tidyDownloads) { return $rawName; }
        $tab = $tabId !== null ? ($this->tabs->items[$tabId] ?? null) : $this->tabs->active();
        return BrowserTidy::tidyDownloadFilename($rawName, $tab['title'] ?? '', $tab['url'] ?? '');
    }
    /** Arc Max Ask on Page: answers $this->find->query about the active tab inside Cmd+F bar. */
    public function askOnPage(?string $overrideAnswer = null): void
    {
        if ($this->isPrivate() || $this->closed || !$this->aiAssistantEnabled) { return; }
        $q = trim($this->find->query);
        if ($q === '') { return; }
        if ($overrideAnswer !== null) {
            $this->find->asking = false;
            $this->find->askAnswer = trim($overrideAnswer);
            return;
        }
        $tab = $this->tabs->active();
        $ctx = ($tab !== null && $tab['url'] !== 'about:blank') ? ['title' => $tab['title'], 'url' => $tab['url']] : null;
        $this->find->asking = true;
        $this->find->askAnswer = '…';
        $ep = $this->aiEndpoint; $model = $this->aiModel; $key = $this->aiApiKey;
        App::go(function () use ($ep, $model, $key, $q, $ctx): void {
            try {
                $ans = BrowserAIAssistant::streamChat($ep, $model, $key, [
                    ['id' => 'ask', 'role' => 'user', 'content' => $q],
                ], $ctx, function (string $_c, string $full): void {
                    if (!$this->closed && $this->find->visible) { $this->find->askAnswer = $full; }
                });
                if (!$this->closed && $this->find->visible) { $this->find->askAnswer = $ans; }
            } catch (Throwable $e) {
                if (!$this->closed && $this->find->visible) { $this->find->askAnswer = 'Error: ' . $e->getMessage(); }
            } finally {
                if (!$this->closed) { $this->find->asking = false; }
            }
        });
    }
    // --- M6.2: Multi-Window Live Workspace Sync ---
    public function notifyWorkspaceMutated(): void
    {
        if (!$this->isPrivate() && $this->onWorkspaceMutated !== null) { ($this->onWorkspaceMutated)($this); }
    }
    public function syncFromSiblingWindow(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->sidebarWidth = $this->profiles->sidebarWidth();
        $this->searchEngine = $this->profiles->searchEngine();
        $this->window?->invalidate();
    }
    // --- M6.3: Built-in Notes & Easels ---
    /** @return list<BrowserNoteRecord> */
    public function spaceNotes(): array
    {
        return $this->isPrivate() ? [] : $this->notes->forSpace($this->spaces->selection);
    }
    public function activeNote(): ?BrowserNoteRecord
    {
        return ($this->activeNoteId !== null && !$this->isPrivate()) ? $this->notes->get($this->activeNoteId) : null;
    }
    public function createNote(string $title = 'Untitled Note'): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $row = $this->notes->create($this->spaces->selection, BrowserNoteRecord::NOTE, $title);
        $this->openNote($row->noteId);
        $this->notifyWorkspaceMutated();
        return $row->noteId;
    }
    public function createEasel(string $title = 'Untitled Easel'): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        $row = $this->notes->create($this->spaces->selection, BrowserNoteRecord::EASEL, $title);
        $this->openNote($row->noteId);
        $this->notifyWorkspaceMutated();
        return $row->noteId;
    }
    public function openNote(string $noteId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $row = $this->notes->get($noteId);
        if ($row === null) { return; }
        $this->activeNoteId = $row->noteId;
        $this->noteDraftTitle = $row->title;
        $this->noteDraftBody = $row->body;
        $this->easelCardTitle = $this->easelCardText = '';
    }
    public function closeNote(): void { $this->activeNoteId = null; }
    public function saveActiveNote(): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) { return; }
        $this->notes->update($this->activeNoteId, $this->noteDraftTitle, $this->noteDraftBody);
        $this->notifyWorkspaceMutated();
        $this->showToast('doc.text', 'Note saved');
    }
    public function addCardToActiveEasel(string $title, string $text, string $url = ''): ?string
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) { return null; }
        $cid = $this->notes->addEaselCard($this->activeNoteId, $title, $text, $url);
        if ($cid !== null) {
            $this->easelCardTitle = $this->easelCardText = '';
            $this->notifyWorkspaceMutated();
        }
        return $cid;
    }
    public function removeCardFromActiveEasel(string $cardId): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) { return; }
        $this->notes->removeEaselCard($this->activeNoteId, $cardId);
        $this->notifyWorkspaceMutated();
    }
    public function deleteNote(string $noteId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        if ($this->activeNoteId === $noteId) { $this->activeNoteId = null; }
        $this->notes->remove($noteId);
        $this->notifyWorkspaceMutated();
    }
    // --- M6.4: Site-Aware Live Folders (GitHub PRs) ---
    public function setLiveGithubRepo(string $repo): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $norm = BrowserLiveFeeds::normalizeRepo($repo);
        $this->liveGithubRepo = $this->liveGithubRepoDraft = $norm;
        $this->livePrs = [];
        try { $this->profiles->setLiveGithubRepo($norm); } catch (Throwable $e) { $this->report($e->getMessage()); }
        if ($norm !== '') { $this->showToast('arrow.triangle.pull', 'Live PR folder set to ' . $norm); }
    }
    public function toggleLivePrsExpanded(): void { $this->livePrsExpanded = !$this->livePrsExpanded; }
    public function refreshLivePrs(?string $mockJson = null): void
    {
        if ($this->isPrivate() || $this->closed || $this->liveGithubRepo === '') { return; }
        if ($mockJson !== null) {
            $this->livePrsLoading = false;
            $this->livePrs = BrowserLiveFeeds::parseGitHubPrsJson($mockJson);
            return;
        }
        if ($this->livePrsLoading) { return; }
        $this->livePrsLoading = true;
        $repo = $this->liveGithubRepo;
        $tok = getenv('GITHUB_TOKEN');
        $token = is_string($tok) ? trim($tok) : '';
        App::go(function () use ($repo, $token): void {
            try {
                $prs = BrowserLiveFeeds::fetchGitHubPrs($repo, $token);
                if (!$this->closed && $this->liveGithubRepo === $repo) { $this->livePrs = $prs; }
            } finally {
                if (!$this->closed) { $this->livePrsLoading = false; }
            }
        });
    }
    // --- M3.13: Custom Keyboard Shortcuts, PiP, Link Preview & Screenshot Capture ---
    public function shortcutFor(string $actionId): string { return $this->profiles->shortcutFor($actionId); }
    public function startEditShortcut(string $actionId): void
    {
        if (!isset(BrowserShortcuts::ACTIONS[$actionId])) { return; }
        $this->shortcutEditId = $actionId;
        $this->shortcutDraft = $this->profiles->shortcutFor($actionId);
        $this->shortcutError = '';
    }
    public function saveShortcutDraft(): bool
    {
        if ($this->isPrivate() || $this->closed || $this->shortcutEditId === '') { return false; }
        $err = $this->profiles->setShortcut($this->shortcutEditId, $this->shortcutDraft);
        if ($err !== null) { $this->shortcutError = $err; return false; }
        $this->shortcutEditId = ''; $this->shortcutDraft = ''; $this->shortcutError = '';
        if ($this->onShortcutsChanged !== null) { ($this->onShortcutsChanged)(); }
        $this->showToast('keyboard', 'Shortcut updated');
        return true;
    }
    public function resetAllShortcuts(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->profiles->resetShortcuts();
        $this->shortcutEditId = ''; $this->shortcutDraft = ''; $this->shortcutError = '';
        if ($this->onShortcutsChanged !== null) { ($this->onShortcutsChanged)(); }
        $this->showToast('keyboard', 'Shortcuts reset to defaults');
    }
    public function togglePiP(?string $tabId = null): void
    {
        $id = $tabId ?? $this->tabs->selection;
        if ($id === '' || !isset($this->tabs->items[$id])) { return; }
        if ($this->pipTabId === $id) { $this->closePiP(); return; }
        $this->pipTabId = $id;
        $this->showToast('pip.enter', 'Picture-in-Picture active');
    }
    public function setPiPMode(string $mode): void
    {
        $this->pipMode = $mode === 'floating' ? 'floating' : 'docked';
    }
    public function closePiP(): void { $this->pipTabId = null; }
    /** Returns the PiP tab record when PiP is active for a background tab (not the active tab). */
    public function activePiPTab(): ?array
    {
        if ($this->pipTabId === null || $this->pipTabId === $this->tabs->selection) { return null; }
        return $this->tabs->items[$this->pipTabId] ?? null;
    }
    public function showLinkPreview(string $url, ?string $title = null, ?string $summary = null): void
    {
        if ($this->closed) { return; }
        $url = trim($url);
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return; }
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? $url));
        if ($title !== null || $summary !== null) {
            $this->linkPreview = ['url' => $url, 'host' => $host, 'title' => $title ?? $host, 'summary' => $summary ?? '', 'loading' => false];
            return;
        }
        $this->linkPreview = ['url' => $url, 'host' => $host, 'title' => $host, 'summary' => 'Loading preview…', 'loading' => true];
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $url): void {
            $meta = BrowserLinkPreview::fetch($url);
            $s = $weak->get();
            if ($s !== null && !$s->closed && ($s->linkPreview['url'] ?? null) === $url) {
                $s->linkPreview = [...$meta, 'loading' => false];
            }
        });
    }
    public function dismissLinkPreview(): void { $this->linkPreview = null; }
    public function openLinkPreviewInPeek(): void
    {
        if ($this->linkPreview === null) { return; }
        $url = $this->linkPreview['url']; $title = $this->linkPreview['title'];
        $this->dismissLinkPreview();
        $this->openPeek($url, $title);
    }
    public function openLinkPreviewInTab(): void
    {
        if ($this->linkPreview === null) { return; }
        $url = $this->linkPreview['url'];
        $this->dismissLinkPreview();
        $this->openTab($url, true);
    }
    /** Captures the active page's rendered viewport to a PNG file (ref: Nook Portrait Capture). */
    public function captureCurrentPage(?string $destPath = null): ?string
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) { return null; }
        $path = $destPath;
        if ($path === null) {
            $name = 'AGC-Capture-' . date('Ymd-His') . '.png';
            $path = Dialog::save(new SaveDialogOptions(parent: $this->window, title: 'Save Page Screenshot', defaultName: $name,
                filters: [new FileFilter('PNG Image', ['png'])]));
            if ($path === null || $path === '') { return null; }
        }
        try {
            $ok = method_exists($view->page(), 'captureToFile') && $view->page()->captureToFile($path);
            if ($ok) {
                $this->showToast('camera.viewfinder', 'Screenshot saved');
                return $path;
            }
            $this->report('Could not capture page screenshot.');
        } catch (Throwable $e) { $this->report($e->getMessage()); }
        return null;
    }
    /** Builds a dry-run preview of Organize Tabs without mutating state (for confirmation UI).
     * @return ?array{duplicates:list<array{id:string,title:string,url:string}>,groups:list<array{domain:string,name:string,tabs:list<array{id:string,title:string}>}>} */
    public function previewOrganizeTabs(): ?array
    {
        if ($this->closed) { return null; }
        $spaceId = $this->spaces->selection;
        $ordinary = array_values(array_filter($this->tabs->items, static fn(array $r) => $r['spaceId'] === $spaceId && $r['savedId'] === null));
        if (count($ordinary) < 2) { $this->organizePreview = null; return null; }
        $activeId = $this->tabs->selection;
        usort($ordinary, static fn(array $a, array $b) => ($b['id'] === $activeId ? 1 : 0) <=> ($a['id'] === $activeId ? 1 : 0));
        $seen = []; $dups = []; $survivors = [];
        foreach ($ordinary as $row) {
            $url = rtrim(strtolower((string)($row['pendingUrl'] ?? $row['url'])), '/');
            if ($url !== '' && $url !== 'about:blank' && isset($seen[$url])) {
                $dups[] = ['id' => $row['id'], 'title' => $this->tabLabel($row), 'url' => $row['pendingUrl'] ?? $row['url']];
                continue;
            }
            if ($url !== '' && $url !== 'about:blank') { $seen[$url] = true; }
            $survivors[] = $row;
        }
        $groups = [];
        if (!$this->isPrivate()) {
            $byDomain = [];
            foreach ($survivors as $row) {
                $dom = BrowserRouting::normalizeDomain((string)($row['pendingUrl'] ?? $row['url']));
                if ($dom !== '') { $byDomain[$dom][] = $row; }
            }
            foreach ($byDomain as $dom => $rows) {
                if (count($rows) < 2) { continue; }
                $groups[] = [
                    'domain' => $dom,
                    'name' => ucfirst(explode('.', $dom)[0]),
                    'tabs' => array_map(fn(array $r) => ['id' => $r['id'], 'title' => $this->tabLabel($r)], $rows),
                ];
            }
        }
        if ($dups === [] && $groups === []) {
            $this->organizePreview = null;
            $this->showToast('sparkles', 'Tabs are already tidy');
            return null;
        }
        return $this->organizePreview = ['duplicates' => $dups, 'groups' => $groups];
    }
    public function cancelOrganizePreview(): void { $this->organizePreview = null; }
    /** @return array{deduped:int,grouped:int,folders:int} */
    public function applyOrganizePreview(): array
    {
        $this->organizePreview = null;
        return $this->organizeCurrentSpaceTabs();
    }
    /** Smart offline Tab Organizer: deduplicates identical URLs and groups 2+ same-domain ordinary tabs into folders, recording Undo state.
     * @return array{deduped:int,grouped:int,folders:int} */
    public function organizeCurrentSpaceTabs(): array
    {
        $res = ['deduped' => 0, 'grouped' => 0, 'folders' => 0];
        if ($this->closed) { return $res; }
        $spaceId = $this->spaces->selection;
        $ordinary = array_values(array_filter($this->tabs->items, static fn(array $r) => $r['spaceId'] === $spaceId && $r['savedId'] === null));
        if (count($ordinary) < 2) {
            $this->showToast('sparkles', 'Tabs are already tidy');
            return $res;
        }
        $undo = ['spaceId' => $spaceId, 'closedUrls' => [], 'createdFolders' => [], 'pinnedSavedIds' => []];
        // 1. Deduplicate identical normalized URLs (prefer keeping active tab).
        $seen = [];
        $activeId = $this->tabs->selection;
        usort($ordinary, static fn(array $a, array $b) => ($b['id'] === $activeId ? 1 : 0) <=> ($a['id'] === $activeId ? 1 : 0));
        $survivors = [];
        foreach ($ordinary as $row) {
            $url = rtrim(strtolower((string)($row['pendingUrl'] ?? $row['url'])), '/');
            if ($url !== '' && $url !== 'about:blank' && isset($seen[$url])) {
                $undo['closedUrls'][] = ['url' => $row['pendingUrl'] ?? $row['url'], 'title' => $row['title']];
                $this->closeTab($row['id']);
                ++$res['deduped'];
                continue;
            }
            if ($url !== '' && $url !== 'about:blank') { $seen[$url] = true; }
            $survivors[] = $row;
        }
        // 2. Group 2+ same-domain tabs into a Space folder (regular windows only).
        if (!$this->isPrivate()) {
            $byDomain = [];
            foreach ($survivors as $row) {
                $dom = BrowserRouting::normalizeDomain((string)($row['pendingUrl'] ?? $row['url']));
                if ($dom !== '') { $byDomain[$dom][] = $row; }
            }
            foreach ($byDomain as $dom => $rows) {
                if (count($rows) < 2) { continue; }
                $label = ucfirst(explode('.', $dom)[0]);
                $folderId = null;
                foreach ($this->saved->foldersInSpace($spaceId) as $f) {
                    if (strcasecmp($f['row']->title, $label) === 0) { $folderId = $f['row']->savedId; break; }
                }
                if ($folderId === null) {
                    $folderId = $this->createFolder(null, true, $label);
                    if ($folderId !== null) { ++$res['folders']; $undo['createdFolders'][] = $folderId; }
                }
                if ($folderId === null) { continue; }
                foreach ($rows as $r) {
                    if (isset($this->tabs->items[$r['id']]) && $this->tabs->items[$r['id']]['url'] !== 'about:blank') {
                        $this->pinTab($r['id'], BrowserSavedItems::PINNED, $folderId);
                        if (($sid = $this->tabs->items[$r['id']]['savedId'] ?? null) !== null) {
                            $undo['pinnedSavedIds'][] = $sid;
                        }
                        ++$res['grouped'];
                    }
                }
            }
        }
        if ($res['deduped'] > 0 || $res['grouped'] > 0) { $this->lastOrganizeUndo = $undo; }
        $parts = [];
        if ($res['deduped'] > 0) { $parts[] = "removed {$res['deduped']} duplicate" . ($res['deduped'] === 1 ? '' : 's'); }
        if ($res['grouped'] > 0) { $parts[] = "grouped {$res['grouped']} tabs"; }
        $this->showToast('sparkles', $parts === [] ? 'Tabs are already tidy' : 'Organized: ' . implode(', ', $parts));
        return $res;
    }
    /** Reverts the last Organize Tabs action (unpins grouped tabs, removes created folders, reopens deduplicated tabs). */
    public function undoLastOrganize(): bool
    {
        if ($this->closed || $this->lastOrganizeUndo === null) { return false; }
        $u = $this->lastOrganizeUndo;
        $this->lastOrganizeUndo = null;
        foreach ($u['pinnedSavedIds'] as $sid) {
            if (isset($this->saved->items[$sid])) { $this->removeSaved($sid); }
        }
        foreach ($u['createdFolders'] as $fid) {
            if (isset($this->saved->items[$fid])) { $this->removeSaved($fid); }
        }
        foreach ($u['closedUrls'] as $item) {
            $id = $this->tabs->add($item['url'], false, $this->activeProfile(), $u['spaceId'], null, null, true, $item['title']);
            if ($item['title'] !== '') { $this->tabs->titleChanged($id, $item['title']); }
        }
        $this->persistSession();
        $this->showToast('arrow.uturn.backward', 'Undid tab organization');
        return true;
    }
    /** Translates current http(s) page or restores the original URL when already translated. */
    public function toggleTranslatePage(?string $targetLang = 'zh-CN'): void
    {
        if ($this->closed || ($tab = $this->tabs->active()) === null) { return; }
        $id = $tab['id'];
        if (isset($this->translatedOriginals[$id])) {
            $orig = $this->translatedOriginals[$id];
            unset($this->translatedOriginals[$id]);
            if ($this->window !== null && !$this->window->isDestroyed()) {
                try { $this->navigateTab($id, $orig); } catch (Throwable $e) { $this->report($e->getMessage()); }
            } else {
                $this->tabs->commit($id, $orig);
            }
            $this->showToast('translate', 'Showing original page');
            return;
        }
        $url = $this->tabs->displayAddress();
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return; }
        $this->translatedOriginals[$id] = $url;
        $translated = 'https://translate.google.com/translate?sl=auto&tl=' . rawurlencode($targetLang ?? 'zh-CN') . '&u=' . rawurlencode($url);
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try { $this->navigateTab($id, $translated); } catch (Throwable $e) { $this->report($e->getMessage()); }
        } else {
            $this->tabs->commit($id, $translated);
        }
        $this->showToast('translate', 'Translating page…');
    }
    public function isCurrentTabTranslated(): bool
    {
        return isset($this->translatedOriginals[$this->tabs->selection]);
    }
    /** Pauses ad blocker for current host and reloads immediately (Chromium equivalent of Nook's reload without protection). */
    public function reloadWithoutAdBlocker(): void
    {
        $host = $this->currentHost();
        if ($host === '') { return; }
        if (!$this->isPrivate()) { $this->setHostBlockingAds($host, false); }
        if ($this->tabs->selection !== '') { $this->applyCosmeticBlockerToTab($this->tabs->selection); }
        $this->reloadIgnoringCache();
    }
    /** Fine-grained Cookie clearing without restarting the browser (per-site or whole active Profile context). */
    public function clearCookies(bool $currentSiteOnly = true): bool
    {
        $view = $this->activeView();
        $target = '';
        if ($currentSiteOnly) {
            $origin = FaviconCache::origin($this->tabs->displayAddress());
            if ($origin === null) { return false; }
            $target = $origin;
        }
        $ok = true;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'clearCookies')) {
            $ok = $view->page()->clearCookies($target);
        }
        $this->showToast('trash', $currentSiteOnly ? 'Cleared cookies for ' . ($this->currentHost() ?: 'site') : 'Cleared all cookies in profile');
        return $ok;
    }
    public function clearFaviconCache(): void
    {
        $this->favicons->clear();
        foreach ($this->tabs->items as $id => $_) {
            $this->tabs->update($id, ['favicon' => null, 'faviconOrigin' => null]);
        }
        $this->showToast('globe', 'Favicon cache cleared');
    }
    public function openCookieInspector(): void
    {
        if ($this->closed || $this->currentHost() === '') { return; }
        $this->closeSiteSettings();
        $this->deleteCookieNameDraft = '';
        $this->inspectedCookies = [];
        $this->cookieInspectorVisible = true;
        $this->refreshSiteCookies();
    }
    public function refreshSiteCookies(): void
    {
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($view === null || $view->isDestroyed() || $origin === null || !method_exists($view->page(), 'fetchCookies')) { return; }
        $view->page()->fetchCookies($origin);
        $weak = WeakReference::create($this);
        App::after(0.15, static function () use ($weak, $view): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->cookieInspectorVisible && !$view->isDestroyed() && method_exists($view->page(), 'cookiesSnapshot')) {
                $s->inspectedCookies = $view->page()->cookiesSnapshot();
            }
        });
    }
    public function closeCookieInspector(): void { $this->cookieInspectorVisible = false; $this->inspectedCookies = []; }
    public function deleteNamedSiteCookie(string $name): bool
    {
        $name = trim($name);
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($name === '' || $origin === null) { return false; }
        $view = $this->activeView();
        $ok = true;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'deleteCookie')) {
            $ok = $view->page()->deleteCookie($origin, $name);
        }
        $this->inspectedCookies = array_values(array_filter($this->inspectedCookies, static fn(array $c) => ($c['name'] ?? '') !== $name));
        $this->deleteCookieNameDraft = '';
        $this->showToast('trash', "Deleted cookie \"{$name}\"");
        return $ok;
    }
    public function openPrivacyCleanup(): void
    {
        if ($this->closed) { return; }
        $this->dismissAddress();
        $this->privacyCleanupVisible = true;
    }
    public function cleanupSinceTimestamp(?int $now = null): int
    {
        $ts = $now ?? time();
        return match ($this->cleanupRange) {
            '1h' => $ts - 3600,
            '24h' => $ts - 86400,
            '7d' => $ts - 7 * 86400,
            default => 0,
        };
    }
    public function runPrivacyCleanup(?int $now = null): array
    {
        $since = $this->cleanupSinceTimestamp($now);
        $done = [];
        if ($this->cleanupHistory && !$this->isPrivate()) { $this->history->clearProfile($this->activeProfile(), $since); $done[] = 'history'; }
        if ($this->cleanupArchive && !$this->isPrivate()) { $this->archive->clearProfile($this->activeProfile(), $since); $done[] = 'archive'; }
        if ($this->cleanupDownloads && !$this->isPrivate()) { $this->downloadHistory->clear($since); $done[] = 'downloads'; }
        if ($this->cleanupFavicons) { $this->clearFaviconCache(); $done[] = 'favicons'; }
        if ($this->cleanupCookies) { $this->clearCookies(false); $done[] = 'cookies'; }
        $this->privacyCleanupVisible = false;
        if ($done !== []) { $this->showToast('checkmark.shield', 'Privacy cleanup complete', implode(', ', $done)); }
        return $done;
    }
    public function makeDefaultBrowser(): bool
    {
        $ok = method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'setAsDefaultBrowser')
            && \MyPHP\Plugins\Chromium\Runtime::setAsDefaultBrowser();
        $this->showToast('safari', $ok ? 'Requested macOS default browser change' : 'Open macOS System Settings > Desktop & Dock to set Default Browser');
        return $ok;
    }
    public function leaveFailedLoad(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || ($tab['loadError'] ?? null) === null) { return; }
        $this->tabs->update($id, ['loadError' => null]);
        if ($tab['url'] === 'about:blank') {
            $this->tabs->update($id, ['showWeb' => false]);
        }
        $this->syncAddress($id);
    }
    public function showHistory(): void
    {
        if ($this->closed || $this->window?->isDestroyed()) { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->historyQuery = '';
        $this->historyVisible = true;
    }
    /** @return list<BrowserHistoryRecord> */
    public function historyEntries(): array
    {
        return $this->isPrivate() ? [] : $this->history->search($this->activeProfile(), $this->historyQuery, 100);
    }
    public function openHistoryEntry(string $entryId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $entry = $this->history->items[$entryId] ?? null;
        if ($entry === null || $entry->profileId !== $this->activeProfile()) { return; }
        $this->historyVisible = false;
        $this->openTab($entry->url);
    }
    public function deleteHistoryEntry(string $entryId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $entry = $this->history->items[$entryId] ?? null;
        if ($entry === null || $entry->profileId !== $this->activeProfile()) { return; }
        try { $this->history->delete($entryId); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function clearCurrentProfileHistory(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->history->clearProfile($this->activeProfile()); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function confirmClearHistory(): void
    {
        if ($this->isPrivate() || $this->closed || $this->window === null || $this->window->isDestroyed()) { return; }
        $name = $this->profiles->name($this->activeProfile());
        $r = Dialog::message(new MessageOptions(parent: $this->window, type: 'warning', title: 'Clear Browsing History?',
            message: 'Remove saved local history for profile ' . $name . '?',
            detail: 'Only local history entries for this profile are removed. Open tabs, saved favorites/folders, other profiles and cookies are kept.',
            buttons: ['Cancel', 'Clear History'], defaultButton: 0, cancelButton: 0));
        if ($r->button === 1) { $this->clearCurrentProfileHistory(); }
    }

    public function openOnboarding(int $stage = 0): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->historyVisible = false; $this->settingsVisible = false;
        $this->onboardingStage = max(0, min(3, $stage));
        $this->importSummary = '';
        $this->onboardingVisible = true;
    }
    public function advanceOnboarding(): void
    {
        if (!$this->onboardingVisible) { return; }
        if ($this->onboardingStage === 1) { $this->runOnboardingImport(); return; }
        if ($this->onboardingStage >= 3) { $this->completeOnboarding(); return; }
        ++$this->onboardingStage;
    }
    public function skipOnboardingImport(): void
    {
        if (!$this->onboardingVisible) { return; }
        $this->importSummary = '';
        $this->onboardingStage = 2;
    }
    public function backOnboarding(): void
    {
        if (!$this->onboardingVisible || $this->onboardingStage <= 0) { return; }
        --$this->onboardingStage;
    }
    public function completeOnboarding(): void
    {
        $this->onboardingVisible = false;
        if (!$this->isPrivate() && !$this->closed) {
            try { $this->profiles->setOnboardingCompleted(true); }
            catch (Throwable) { Logger::warn('Browser could not save onboarding state', 'browser'); }
        }
    }
    public function runOnboardingImport(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $counts = match ($this->importSource) {
                'arc' => $this->importFromArc(is_file(BrowserImporter::defaultArcDirectory() . '/StorableSidebar.json')
                    ? BrowserImporter::defaultArcDirectory() : $this->pickImportPath('Select Arc Data Folder', true)),
                'dia' => $this->importFromDia(is_file(BrowserImporter::defaultDiaFile())
                    ? BrowserImporter::defaultDiaFile() : $this->pickImportPath('Select Dia StorableProfileContainers.json', false)),
                'safari' => $this->importFromSafari($this->pickImportPath('Select Safari Export Folder or Bookmarks.html', false, true)),
                default => ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0],
            };
            $parts = [];
            foreach (['spaces' => 'spaces', 'favorites' => 'favorites', 'folders' => 'folders', 'pinned' => 'pinned tabs', 'tabs' => 'tabs', 'history' => 'history entries'] as $k => $label) {
                if (($counts[$k] ?? 0) > 0) { $parts[] = $counts[$k] . ' ' . $label; }
            }
            $this->importSummary = $parts === [] ? 'No browser data found to import.' : 'Imported ' . implode(', ', $parts) . '.';
            $this->onboardingStage = 2;
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    private function pickImportPath(string $title, bool $directoriesOnly, bool $both = false): ?string
    {
        if ($this->window === null || $this->window->isDestroyed()) { return null; }
        $files = Dialog::open(new OpenDialogOptions(title: $title, directories: $directoriesOnly || $both, multiple: false, parent: $this->window));
        return $files[0] ?? null;
    }
    /** @return array{spaces:int,favorites:int,pinned:int,folders:int,tabs:int,history:int} */
    public function importFromArc(?string $dir = null): array
    {
        $counts = ['spaces' => 0, 'favorites' => 0, 'pinned' => 0, 'folders' => 0, 'tabs' => 0, 'history' => 0];
        if ($this->isPrivate() || $dir === null || $dir === '') { return $counts; }
        $parsed = BrowserImporter::parseArcDirectory($dir);
        $profileMap = ['default' => null];
        foreach ($parsed['spaces'] as $sp) {
            $pkey = $sp['profile'];
            if (!array_key_exists($pkey, $profileMap)) {
                $wanted = $parsed['profileNames'][$pkey] ?? $pkey;
                $existing = null;
                foreach ($this->profiles->items as $pid => $prow) {
                    if (mb_strtolower($prow->name) === mb_strtolower($wanted)) { $existing = $pid; break; }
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
                        try { $this->saved->create($spaceId, BrowserSavedItems::FAVORITE, $fav['url'], $fav['title']); ++$counts['favorites']; } catch (Throwable) {}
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
        if ($this->isPrivate() || $file === null || $file === '') { return $counts; }
        $parsed = BrowserImporter::parseDiaFile($file);
        $spaceId = $this->spaces->selection; $profileId = $this->activeProfile();
        foreach ($parsed['favorites'] as $fav) {
            try { $this->saved->create($spaceId, BrowserSavedItems::FAVORITE, $fav['url'], $fav['title']); ++$counts['favorites']; } catch (Throwable) {}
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
        if ($this->isPrivate() || $path === null || $path === '') { return $counts; }
        $parsed = BrowserImporter::parseSafariPath($path);
        $spaceId = $this->spaces->selection; $profileId = $this->activeProfile();
        $this->importSavedNodes($spaceId, $parsed['bookmarks'], null, 0, $counts);
        foreach ($parsed['history'] as $h) {
            if ($this->history->recordVisit($profileId, $h['url'], $h['title']) !== null) { ++$counts['history']; }
        }
        return $counts;
    }
    /** @param list<array<string,mixed>> $nodes */
    private function importSavedNodes(string $spaceId, array $nodes, ?string $parentId, int $depth, array &$counts): void
    {
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'folder') {
                if ($depth >= BrowserSavedItems::MAX_FOLDER_DEPTH) {
                    $this->importSavedNodes($spaceId, $node['children'] ?? [], $parentId, $depth, $counts);
                    continue;
                }
                try {
                    $fid = $this->saved->createFolder($spaceId, mb_substr($node['title'] ?: 'Folder', 0, 64), $parentId);
                    ++$counts['folders'];
                    $this->importSavedNodes($spaceId, $node['children'] ?? [], $fid, $depth + 1, $counts);
                } catch (Throwable) {}
            } elseif (($node['type'] ?? '') === 'tab') {
                try { $this->saved->create($spaceId, BrowserSavedItems::PINNED, $node['url'], $node['title'], null, $parentId); ++$counts['pinned']; } catch (Throwable) {}
            }
        }
    }

    public function checkForUpdates(): void
    {
        if ($this->closed || !\MyPHP\Plugins\Updater\Updater::isActive()) { return; }
        \MyPHP\Plugins\Updater\Updater::checkForUpdates();
    }
    public function showSettings(): void
    {
        if ($this->closed || $this->window?->isDestroyed()) { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->historyVisible = false;
        $this->settingsVisible = true;
    }
    public function setSearchEngine(string $engine): void
    {
        if (!isset(BrowserPreferences::SEARCH_ENGINES[$engine])) { return; }
        $this->searchEngine = $engine;
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->profiles->setSearchEngine($engine); }
        catch (Throwable $e) { $this->searchEngine = $this->profiles->searchEngine(); $this->report($e->getMessage()); }
    }
    public function setRestoreSession(bool $on): void
    {
        $this->restoreSession = $on;
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->profiles->setRestoreSession($on); }
        catch (Throwable $e) { $this->restoreSession = $this->profiles->restoreSession(); $this->report($e->getMessage()); }
    }
    public function setIdleUnloadMinutes(int $minutes): void
    {
        if (!isset(BrowserPreferences::IDLE_UNLOAD_OPTIONS[$minutes])) { return; }
        $this->idleUnloadMinutes = $minutes;
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->profiles->setIdleUnloadMinutes($minutes); }
        catch (Throwable $e) { $this->idleUnloadMinutes = $this->profiles->idleUnloadMinutes(); $this->report($e->getMessage()); }
    }
    public function setAutoArchiveHours(int $hours): void
    {
        if (!isset(BrowserPreferences::AUTO_ARCHIVE_OPTIONS[$hours])) { return; }
        $this->autoArchiveHours = $hours;
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->profiles->setAutoArchiveHours($hours); }
        catch (Throwable $e) { $this->autoArchiveHours = $this->profiles->autoArchiveHours(); $this->report($e->getMessage()); }
    }
    public function openLibrary(string $tab = 'archive'): void
    {
        if ($this->closed || $this->window?->isDestroyed()) { return; }
        $this->dismissAddress();
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->siteSettingsVisible = false;
        $allowed = $this->isPrivate() ? ['history', 'downloads'] : ['history', 'archive', 'spaces', 'downloads'];
        $this->libraryTab = in_array($tab, $allowed, true) ? $tab : $allowed[0];
        $this->libraryQuery = '';
        $this->libraryVisible = true;
    }
    public function closeLibrary(): void
    {
        $this->libraryVisible = false;
        $this->libraryQuery = '';
    }
    public function toggleLibrary(?string $tab = null): void
    {
        if ($this->libraryVisible && ($tab === null || $this->libraryTab === $tab)) { $this->closeLibrary(); }
        else { $this->openLibrary($tab ?? ($this->isPrivate() ? 'downloads' : 'archive')); }
    }
    /** @return list<BrowserArchiveRecord> */
    public function archiveEntries(?string $query = null): array
    {
        return $this->isPrivate() ? [] : $this->archive->entries($this->activeProfile(), $query ?? $this->libraryQuery);
    }
    /** Explicitly archive an ordinary tab (closes live renderer and saves to 30-day Archive). */
    public function archiveTab(string $id): bool
    {
        if ($this->isPrivate() || $this->closed) { return false; }
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null || $row['savedId'] !== null || !$this->mayCloseDownloads($id)) { return false; }
        $url = $row['pendingUrl'] ?? $row['url'];
        if ($url === '' || $url === 'about:blank') { return false; }
        $this->closeTab($id);
        $this->showToast('archivebox', 'Tab archived');
        return true;
    }
    /** Automatically archives non-selected ordinary tabs idle past autoArchiveHours (private excluded). */
    public function autoArchiveStaleTabs(?float $now = null): int
    {
        if ($this->isPrivate() || $this->closed || $this->autoArchiveHours <= 0) { return 0; }
        $cutoff = ($now ?? (hrtime(true) / 1e9)) - $this->autoArchiveHours * 3600.0;
        $archived = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            $row = $this->tabs->items[$id] ?? null;
            if ($row === null || $id === $this->tabs->selection || $row['savedId'] !== null || $this->downloads->active($id) > 0 || ($row['audible'] ?? false)) { continue; }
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
        if ($this->isPrivate() || $this->closed) { return; }
        $row = $this->archive->get($archiveId);
        if ($row === null || $row->profileId !== $this->activeProfile()) { return; }
        $url = $row->url; $title = $row->title; $spaceId = $row->spaceId;
        $this->archive->remove($archiveId);
        $this->closeLibrary();
        if ($spaceId !== null && isset($this->spaces->items[$spaceId]) && $spaceId !== $this->spaces->selection) {
            $this->switchSpace($spaceId);
        }
        $this->openTab($url, true);
        if (($active = $this->tabs->selection) !== '' && $title !== '') {
            $this->tabs->titleChanged($active, $title);
        }
    }
    public function removeArchivedTab(string $archiveId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->archive->remove($archiveId);
    }
    public function clearArchive(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->archive->clearProfile($this->activeProfile());
        $this->showToast('archivebox', 'Archive cleared');
    }
    public function liveViewCount(): int { return count($this->views); }
    public function isTabLoaded(string $id): bool { return isset($this->views[$id]); }
    public function touchTab(string $id, ?float $now = null): void
    {
        if (isset($this->tabs->items[$id])) { $this->tabLastActive[$id] = $now ?? (hrtime(true) / 1e9); }
    }
    /** Releases a tab's CEF renderer while keeping its tab row, URL, title and saved identity intact. */
    public function unloadTab(string $id): bool
    {
        if (!isset($this->tabs->items[$id]) || $this->downloads->active($id) > 0 || ($this->tabs->items[$id]['audible'] ?? false)) { return false; }
        $hadView = isset($this->views[$id]);
        if ($hadView) {
            ($this->views[$id] ?? null)?->destroy();
            unset($this->views[$id], $this->iconRequests[$id], $this->navigationRequests[$id]);
        }
        $wasShown = (bool)($this->tabs->items[$id]['showWeb'] ?? false);
        if (!$hadView && !$wasShown) { return false; }
        if ($this->find->visible && $this->find->tab === $id) { $this->closeFind(false); }
        $this->tabs->update($id, ['showWeb' => false, 'loading' => false, 'back' => false, 'forward' => false]);
        return true;
    }
    /** Unloads every non-selected live tab with no active downloads to reclaim memory. */
    public function unloadInactiveTabs(): int
    {
        $unloaded = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            if ($id === $this->tabs->selection) { continue; }
            if ($this->unloadTab($id)) { ++$unloaded; }
        }
        $this->showToast('moon.zzz', $unloaded > 0
            ? 'Unloaded ' . $unloaded . ' inactive tab' . ($unloaded === 1 ? '' : 's')
            : 'No inactive tabs to unload');
        return $unloaded;
    }
    /** Automatic hibernation for background tabs idle past the configured threshold. */
    public function hibernateIdleTabs(?float $now = null): int
    {
        if ($this->closed || $this->idleUnloadMinutes <= 0) { return 0; }
        $cutoff = ($now ?? (hrtime(true) / 1e9)) - $this->idleUnloadMinutes * 60.0;
        $unloaded = 0;
        foreach (array_keys($this->tabs->items) as $id) {
            if ($id === $this->tabs->selection) { continue; }
            $last = $this->tabLastActive[$id] ?? null;
            if ($last !== null && $last <= $cutoff && $this->unloadTab($id)) { ++$unloaded; }
        }
        return $unloaded;
    }
    /** @return list<BrowserDownloadRecord> */
    public function pastDownloads(): array
    {
        return $this->isPrivate() ? [] : $this->downloadHistory->ordered();
    }
    public function removeDownloadHistory(string $recordId): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->downloadHistory->remove($recordId); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function clearDownloadHistory(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->downloadHistory->clear(); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function revealPastDownload(string $recordId): void
    {
        if ($this->isPrivate()) { return; }
        $row = $this->downloadHistory->items[$recordId] ?? null;
        if ($row !== null && $row->status === 'completed' && $row->quarantined && is_file($row->path)) {
            Shell::showItemInFolder($row->path);
        }
    }
    public function downloadProgressed(string $tab, DownloadProgress $e): void
    {
        $this->downloads->update($tab, $e);
        if ($this->isPrivate() || $e->status->active() || isset($this->recordedDownloads[$e->id])) { return; }
        $row = $this->downloads->items[$e->id] ?? null;
        if ($row === null) { return; }
        $this->recordedDownloads[$e->id] = true;
        $status = match ($row['status']) {
            DownloadStatus::Completed => 'completed',
            DownloadStatus::Canceled => 'canceled',
            default => 'interrupted',
        };
        try { $this->downloadHistory->record($row['name'], $row['path'], max($row['received'], $row['total']), $status, $row['quarantined']); }
        catch (Throwable) { Logger::warn('Browser could not persist download history', 'browser'); }
    }

    public function isPinnedCollapsed(?string $spaceId = null): bool
    {
        return $this->collapsedPinnedBySpace[$spaceId ?? $this->spaces->selection] ?? false;
    }
    /**
     * Unified Nook-style ordinary section outline below "+ New Tab":
     * mixes TAB_FOLDERs (and their open nested subtrees) with loose ordinary tabs in exact shared order.
     * @return list<array{key:string,type:string,depth:int,entry?:array{row:BrowserSavedRecord,depth:int,open:bool,count:int},tab?:array<string,mixed>}>
     */
    public function ordinaryOutline(): array
    {
        $space = $this->spaces->selection;
        $roots = [];
        if (!$this->isPrivate()) {
            foreach ($this->saved->children($space, null, [BrowserSavedItems::TAB_FOLDER]) as $f) {
                $roots[] = ['kind' => 'saved', 'id' => $f->savedId, 'pos' => $f->position, 'tie' => '0:' . $f->savedId, 'row' => $f];
            }
        }
        $seq = 0;
        foreach ($this->visibleTabs() as $tab) {
            $pos = is_int($tab['ordPos'] ?? null) ? $tab['ordPos'] : (1_000_000 + $seq);
            $roots[] = ['kind' => 'tab', 'id' => $tab['id'], 'pos' => $pos, 'tie' => sprintf('1:%06d', $seq), 'tab' => $tab];
            ++$seq;
        }
        usort($roots, static fn(array $a, array $b) => $a['pos'] <=> $b['pos'] ?: ($a['tie'] <=> $b['tie']));
        $out = [];
        $walkSaved = function (BrowserSavedRecord $row, int $depth) use (&$walkSaved, &$out, $space): void {
            if (BrowserSavedItems::isFolder($row->kind)) {
                $kids = $this->saved->children($space, $row->savedId);
                $out[] = ['key' => 'saved:' . $row->savedId, 'type' => 'saved', 'depth' => $depth,
                    'entry' => ['row' => $row, 'depth' => $depth, 'open' => $row->open, 'count' => count($kids)]];
                if ($row->open) { foreach ($kids as $k) { $walkSaved($k, $depth + 1); } }
            } else {
                $out[] = ['key' => 'saved:' . $row->savedId, 'type' => 'saved', 'depth' => $depth,
                    'entry' => ['row' => $row, 'depth' => $depth, 'open' => false, 'count' => 0]];
            }
        };
        foreach ($roots as $r) {
            if ($r['kind'] === 'saved') { $walkSaved($r['row'], 0); }
            else { $out[] = ['key' => 'tab:' . $r['id'], 'type' => 'tab', 'depth' => 0, 'tab' => $r['tab']]; }
        }
        return $out;
    }
    /** @param list<array{kind:string,id:string}> $orderedRoots Persists shared 0..N order across TAB_FOLDERs and ordinary tabs. */
    private function resequenceOrdinaryRoots(array $orderedRoots): void
    {
        $savedPos = []; $tabOrder = [];
        foreach ($orderedRoots as $pos => $r) {
            if ($r['kind'] === 'saved') { $savedPos[$r['id']] = $pos; }
            else {
                $this->tabs->update($r['id'], ['ordPos' => $pos]);
                $tabOrder[] = $r['id'];
            }
        }
        $prev = null;
        foreach ($tabOrder as $tid) { $this->tabs->reorder($tid, $prev); $prev = $tid; }
        if (!$this->isPrivate() && $savedPos !== []) { $this->saved->setPositions($savedPos); }
        $this->persistSession();
    }
    /** @return list<string> Ordinary tabs in the current space other than the active tab (Nook SpaceSeparator Clear). */
    public function clearableOrdinaryTabs(): array
    {
        $active = $this->tabs->selection;
        $out = [];
        foreach ($this->visibleTabs() as $row) {
            if ($row['id'] !== $active) { $out[] = $row['id']; }
        }
        return $out;
    }
    public function clearInactiveOrdinaryTabs(): void
    {
        if ($this->closed) { return; }
        $ids = $this->clearableOrdinaryTabs();
        foreach ($ids as $id) { $this->closeTab($id); }
        if ($ids !== []) {
            $n = count($ids);
            $this->showToast('arrow.down.circle', 'Cleared ' . $n . ' tab' . ($n === 1 ? '' : 's'));
        }
    }
    /** @return list<string> Ordinary tab IDs positioned above $tabId in the current space. */
    public function tabsAbove(string $tabId): array
    {
        $above = [];
        foreach ($this->ordinaryOutline() as $item) {
            if ($item['type'] !== 'tab') { continue; }
            $id = $item['tab']['id'];
            if ($id === $tabId) { return $above; }
            $above[] = $id;
        }
        return [];
    }
    public function closeTabsAbove(string $tabId): int
    {
        if ($this->closed) { return 0; }
        $ids = $this->tabsAbove($tabId);
        foreach ($ids as $id) { $this->closeTab($id); }
        $n = count($ids);
        if ($n > 0) { $this->showToast('xmark.circle', 'Closed ' . $n . ' tab' . ($n === 1 ? '' : 's')); }
        return $n;
    }
    public function toggleTabSelection(string $id): void
    {
        if (!isset($this->tabs->items[$id]) || $this->tabs->items[$id]['savedId'] !== null) { return; }
        if (isset($this->selectedTabIds[$id])) { unset($this->selectedTabIds[$id]); }
        else { $this->selectedTabIds[$id] = true; }
    }
    public function selectTabRange(string $fromId, string $toId): void
    {
        $ordered = [];
        foreach ($this->ordinaryOutline() as $item) {
            if ($item['type'] === 'tab') { $ordered[] = $item['tab']['id']; }
        }
        $a = array_search($fromId, $ordered, true);
        $b = array_search($toId, $ordered, true);
        if ($a === false || $b === false) { return; }
        $lo = min($a, $b); $hi = max($a, $b);
        for ($i = $lo; $i <= $hi; ++$i) { $this->selectedTabIds[$ordered[$i]] = true; }
    }
    public function clearTabSelection(): void { $this->selectedTabIds = []; }
    public function selectedTabsCount(): int
    {
        $n = 0;
        foreach (array_keys($this->selectedTabIds) as $id) {
            if (isset($this->tabs->items[$id])) { ++$n; }
        }
        return $n;
    }
    public function closeSelectedTabs(): int
    {
        if ($this->closed) { return 0; }
        $ids = array_values(array_filter(array_keys($this->selectedTabIds), fn(string $id) => isset($this->tabs->items[$id])));
        $this->selectedTabIds = [];
        foreach ($ids as $id) { $this->closeTab($id); }
        $n = count($ids);
        if ($n > 0) { $this->showToast('xmark.circle', 'Closed ' . $n . ' tab' . ($n === 1 ? '' : 's')); }
        return $n;
    }
    public function unloadSelectedTabs(): int
    {
        if ($this->closed) { return 0; }
        $ids = array_values(array_filter(array_keys($this->selectedTabIds), fn(string $id) => isset($this->tabs->items[$id])));
        $this->selectedTabIds = [];
        $n = 0;
        foreach ($ids as $id) { if ($this->unloadTab($id)) { ++$n; } }
        if ($n > 0) { $this->showToast('moon.zzz', 'Unloaded ' . $n . ' tab' . ($n === 1 ? '' : 's')); }
        return $n;
    }
    public function pinSelectedTabs(string $kind = BrowserSavedItems::PINNED): int
    {
        if ($this->isPrivate() || $this->closed) { return 0; }
        $ids = array_values(array_filter(array_keys($this->selectedTabIds), fn(string $id) => isset($this->tabs->items[$id]) && $this->tabs->items[$id]['url'] !== 'about:blank'));
        $this->selectedTabIds = [];
        $n = 0;
        foreach ($ids as $id) {
            $this->pinTab($id, $kind);
            if (($this->tabs->items[$id]['savedId'] ?? null) !== null) { ++$n; }
        }
        if ($n > 0) { $this->showToast('pin', 'Pinned ' . $n . ' tab' . ($n === 1 ? '' : 's')); }
        return $n;
    }
    /** @param list<BrowserSavedRecord> $favorites @return list<array{id:string,row:?BrowserSavedRecord}> */
    public function favoriteGridItems(array $favorites): array
    {
        $previewing = $this->dropTargetSection === 'favorite' && $this->draggingRowId !== null && $this->dropIndex !== null;
        if (!$previewing) {
            return array_map(static fn(BrowserSavedRecord $r) => ['id' => $r->savedId, 'row' => $r], $favorites);
        }
        $dragged = null; $others = [];
        foreach ($favorites as $r) {
            if ($r->savedId === $this->draggingRowId) { $dragged = $r; }
            else { $others[] = $r; }
        }
        $pos = max(0, min(count($others), (int)$this->dropIndex));
        $insert = $dragged !== null ? ['id' => $dragged->savedId, 'row' => $dragged] : ['id' => '__fav_placeholder__', 'row' => null];
        $out = [];
        foreach ($others as $i => $r) {
            if ($i === $pos) { $out[] = $insert; }
            $out[] = ['id' => $r->savedId, 'row' => $r];
        }
        if ($pos >= count($others)) { $out[] = $insert; }
        return $out;
    }
    public function togglePinnedCollapsed(): void
    {
        $spaceId = $this->spaces->selection;
        if ($this->isPrivate() || $this->saved->pinnedOutline($spaceId) === []) { return; }
        $this->collapsedPinnedBySpace[$spaceId] = !$this->isPinnedCollapsed($spaceId);
    }
    public function copyCurrentURL(): void
    {
        $url = $this->tabs->displayAddress();
        if ($url === '') { return; }
        Clipboard::writeText($url);
        $this->copiedLinkBadge = true;
        $this->showToast('link', 'Copied URL');
        $weak = WeakReference::create($this);
        App::after(1.5, static function () use ($weak): void {
            if (($s = $weak->get()) !== null) { $s->copiedLinkBadge = false; }
        });
    }

    public function activeView(): ?WebView
    {
        $tab = $this->tabs->active();
        return $tab !== null && $tab['spaceId'] === $this->spaces->selection ? ($this->views[$tab['id']] ?? null) : null;
    }

    public function isPrivate(): bool { return $this->private !== null; }
    public function activeProfile(): ?string { return $this->spaces->active()->profileId; }
    public function spaceName(): string { return $this->isPrivate() ? 'Private' : $this->spaces->active()->name; }
    public function spaceIcon(): string { return $this->isPrivate() ? 'eye.slash' : $this->spaces->active()->icon; }
    public function setSpaceIcon(string $id, string $symbol): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->spaces->setIcon($id, $symbol); } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function activeTheme(): ?BrowserTheme
    {
        if ($this->isPrivate()) { return null; }
        return $this->themePreview && $this->themeSpace === $this->spaces->selection ? $this->themeDraft : $this->spaces->active()->theme();
    }
    public function openThemeEditor(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        $this->dismissAddress();
        $this->themeGrabOffset = null;
        $this->themeSpace = $this->spaces->selection;
        $this->themeDraft = $this->spaces->active()->theme() ?? new BrowserTheme();
        $this->themePreview = false; $this->themeEditorVisible = true; $this->themePresetPage = 0;
    }
    public function moveThemePoint(float $x, float $y): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null || !is_finite($x) || !is_finite($y)) { return; }
        $x = max(0, min(1, $x)); $y = max(0, min(1, $y));
        if ($x !== $this->themeDraft->x || $y !== $this->themeDraft->y) { $this->themeDraft->tone = null; }
        $this->themeDraft->x = $x; $this->themeDraft->y = $y;
        $this->themePreview = true;
    }
    public function dragThemePoint(\MyPHP\UI\Declarative\DragGestureValue $v, float $w, float $h): void
    {
        if ($this->themeDraft === null || $w <= 40 || $h <= 40) { return; }
        if ($this->themeGrabOffset === null) {
            $dx = 20 + $this->themeDraft->x * ($w - 40) - $v->startLocation->x;
            $dy = 20 + $this->themeDraft->y * ($h - 40) - $v->startLocation->y;
            $this->themeGrabOffset = hypot($dx, $dy) <= 20 ? [$dx, $dy] : [0.0, 0.0];
        }
        $this->moveThemePoint(($v->location->x + $this->themeGrabOffset[0] - 20) / ($w - 40), ($v->location->y + $this->themeGrabOffset[1] - 20) / ($h - 40));
    }
    public function changeThemePresetPage(int $delta): void { $this->themePresetPage = max(0, min(2, $this->themePresetPage + $delta)); }
    public function chooseThemePreset(int $index): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null) { return; }
        $this->themeDraft->applyPreset($this->themePresetPage, $index); $this->commitTheme();
    }
    public function cycleThemeTexture(): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null) { return; }
        $index = array_search($this->themeDraft->texture, BrowserTheme::TEXTURES, true);
        $this->themeDraft->texture = BrowserTheme::TEXTURES[($index + 1) % count(BrowserTheme::TEXTURES)];
        $this->commitTheme();
    }
    public function setThemeGrain(float $value): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null || !is_finite($value)) { return; }
        $this->themeDraft->grain = max(0, min(1, $value)); $this->themePreview = true;
    }
    public function dragThemeGrain(\MyPHP\UI\Declarative\DragGestureValue $v): void
    {
        $draft = $this->themeDraft;
        if ($draft === null) { return; }
        $angle = rad2deg(atan2($v->location->x - 28, 28 - $v->location->y));
        $this->setThemeGrain(abs($angle) > 135 ? ($draft->grain > 0.5 ? 1 : 0) : ($angle + 135) / 270);
    }

    public function commitTheme(): void
    {
        $this->themeGrabOffset = null;
        if ($this->isPrivate() || $this->themeDraft === null || !isset($this->spaces->items[$this->themeSpace])) { return; }
        try { $this->spaces->setTheme($this->themeSpace, $this->themeDraft); $this->themePreview = false; }
        catch (Throwable $e) { $this->themePreview = false; $this->report($e->getMessage()); }
    }
    public function closeThemeEditor(): void
    {
        if ($this->themePreview) { $this->commitTheme(); }
        $this->themeEditorVisible = false; $this->themeDraft = null; $this->themeSpace = '';
    }
    public function resetTheme(): void
    {
        if ($this->isPrivate() || !isset($this->spaces->items[$this->themeSpace])) { return; }
        try { $this->spaces->setTheme($this->themeSpace, null); $this->themePreview = false; $this->closeThemeEditor(); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    /** Nook's desktop geometry: clamp 164...500, hide under 82, and
     * stick to 260 within 14pt until movement leaves the snap. */
    public function resizeSidebar(float $delta, float $velocity): void
    {
        if ($this->visibility === \NavigationSplitViewVisibility::detailOnly || !is_finite($delta) || !is_finite($velocity)) { return; }
        if ($this->sidebarDragStart === null) {
            $this->sidebarDragStart = $this->sidebarWidth;
            $this->sidebarSnapped = abs($this->sidebarWidth - 260) < 0.001; $this->sidebarReleasedSnap = false;
        }
        $raw = $this->sidebarDragStart + $delta;
        if ($raw < 82) {
            $this->sidebarWidth = $this->sidebarDragStart; $this->finishSidebarResize();
            $this->sidebarResizeHovered = false; $this->visibility = \NavigationSplitViewVisibility::detailOnly;
            return;
        }
        $width = min(500, max(164, $raw));
        if (abs($raw - 260) > 14) { $this->sidebarSnapped = $this->sidebarReleasedSnap = false; }
        elseif ($this->sidebarSnapped) {
            if (abs($velocity) >= 50 && ($raw - 260) * $velocity > 0) { $this->sidebarSnapped = false; $this->sidebarReleasedSnap = true; }
            else { $width = 260; }
        } elseif (!$this->sidebarReleasedSnap) { $width = 260; $this->sidebarSnapped = true; }
        $this->sidebarWidth = $width;
    }
    public function finishSidebarResize(): void
    {
        if ($this->sidebarDragStart === null) { return; }
        $this->sidebarDragStart = null;
        try { $this->profiles->setSidebarWidth($this->sidebarWidth); }
        catch (Throwable $e) { $this->sidebarWidth = $this->profiles->sidebarWidth(); $this->report($e->getMessage()); }
    }
    public function resetSidebarWidth(): void
    {
        $this->sidebarDragStart = $this->sidebarWidth; $this->sidebarWidth = 260; $this->finishSidebarResize();
    }

    public function visibleTabs(): array
    {
        return array_values(array_filter($this->tabs->items, fn(array $row) => $row['spaceId'] === $this->spaces->selection && $row['savedId'] === null));
    }
    public function tabLabel(array $row): string
    {
        $title = $row['customTitle'] ?? $row['title'];
        return $this->isPrivate() ? '[Private] ' . $title : $title;
    }

    public function startRename(string $id, string $current): void
    {
        if ($this->closed) { return; }
        $this->dismissAddress();
        $this->renamingId = $id;
        $this->renameDraft = $current;
        $this->renameFocused = true;
    }
    public function cancelRename(): void
    {
        $this->renamingId = null; $this->renameDraft = ''; $this->renameFocused = false;
    }
    public function commitRename(): void
    {
        $id = $this->renamingId;
        if ($id === null) { return; }
        $draft = trim($this->renameDraft);
        $this->renamingId = null; $this->renameDraft = ''; $this->renameFocused = false;
        try {
            if (isset($this->saved->items[$id])) {
                if ($draft !== '') { $this->saved->rename($id, $draft); }
                $live = $this->savedTab($id);
                if ($live !== null && $draft !== '') { $this->tabs->update($live, ['customTitle' => $draft]); }
            } elseif (isset($this->tabs->items[$id])) {
                $this->tabs->update($id, ['customTitle' => $draft === '' ? null : mb_substr($draft, 0, 512)]);
                $this->persistSession();
            }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function renameFocusChanged(): void
    {
        if (!$this->renameFocused && $this->renamingId !== null) { $this->commitRename(); }
    }
    public function resetTabName(string $tabId): void
    {
        if (!isset($this->tabs->items[$tabId])) { return; }
        $this->tabs->update($tabId, ['customTitle' => null]);
        $this->persistSession();
    }

    /** Returns the adjacent Space ID without wrapping (null at first/last Space for rubber-band). */
    private function adjacentSpaceId(int $delta): ?string
    {
        $keys = array_keys($this->spaces->items);
        $idx = array_search($this->spaces->selection, $keys, true);
        if ($idx === false) { return null; }
        return $keys[$idx + $delta] ?? null;
    }

    /** Continuous 0..1 selection progress for bottom Space dots (follows live swipe like Nook SpacesList). */
    public function spaceDotProgress(string $spaceId): float
    {
        $p = $this->spaceSwipeNeighbor !== null ? min(1.0, abs($this->spaceSwipeOffset) / max(1.0, $this->sidebarWidth)) : 0.0;
        if ($spaceId === $this->spaces->selection) { return 1.0 - $p; }
        if ($spaceId === $this->spaceSwipeNeighbor) { return $p; }
        return 0.0;
    }

    /** Arc/Nook rubber-band curve (PlatformPageView+macOS.swift): asymptotic 255pt cap past ends. */
    private static function spaceRubberBand(float $raw, float $upper): float
    {
        $clamped = min(max($raw, 0.0), $upper);
        $over = abs($raw - $clamped);
        if ($over <= 0.0) { return $raw; }
        return $clamped + ($raw < $clamped ? -1.0 : 1.0) * 255.0 * (1.0 - 1.0 / ($over * 0.15 / 255.0 + 1.0));
    }

    /** Nook PlatformPageView+macOS.swift exact constants: 0.5x delta, 0.1s velocity window, 5pt/s fling, 0.25s critically damped spring. */
    public function handleSidebarScroll(float $dx, float $dy, bool $precise, bool $momentum, int $phase = 0, ?float $now = null): bool
    {
        if ($this->isPrivate() || $this->closed || count($this->spaces->items) <= 1) { return false; }
        // Swallow diagonal momentum after a horizontal Space swipe ends so vertical list never nudges/bounces.
        if ($momentum) { return $this->spaceSwipeAxis === 1 || $this->spaceSwipeWasHoriz; }
        $t = $now ?? (hrtime(true) / 1e9);
        $keys = array_keys($this->spaces->items);
        $selIdx = array_search($this->spaces->selection, $keys, true);
        if ($selIdx === false) { return false; }
        $w = max(164.0, $this->sidebarWidth);
        $maxPos = (count($keys) - 1) * $w;

        if ($phase === 128) { // NSEventPhaseMayBegin
            $this->spaceSwipeAxis = 0; $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            return false;
        }
        if ($phase === 1) { // NSEventPhaseBegan
            $this->spaceSwipeAxis = 0; $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            $this->spaceSwipeAdopted = abs($this->spaceSwipeOffset) > 0.5;
            $this->spaceSwipeRaw = $selIdx * $w - $this->spaceSwipeOffset;
            $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
            ++$this->spaceSwipeToken;
        }
        if ($phase === 8 || $phase === 16) { // Ended / Cancelled
            $wasHoriz = $this->spaceSwipeAxis === 1;
            $this->spaceSwipeAxis = 0;
            $this->spaceSwipeWasHoriz = $wasHoriz;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            if ($wasHoriz) { $this->finishSpaceSwipe($phase === 16); return true; }
            return false;
        }
        if ($phase === 0 && $t - $this->spaceSwipeLast > 0.25) {
            $this->spaceSwipeAxis = 0; $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            $this->spaceSwipeAdopted = false;
            $this->spaceSwipeRaw = $selIdx * $w;
            $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
        }
        if ($this->spaceSwipeAxis === -1) { return false; }
        if ($this->spaceSwipeAxis === 0) {
            $this->spaceSwipeAccumX += abs($dx);
            $this->spaceSwipeAccumY += abs($dy);
            if ($this->spaceSwipeAccumY >= 6.0 && $this->spaceSwipeAccumY > $this->spaceSwipeAccumX * 1.15) {
                $this->spaceSwipeAxis = -1;
                return false;
            }
            if ($this->spaceSwipeAccumX < 2.0 || $this->spaceSwipeAccumX <= $this->spaceSwipeAccumY * 1.15) {
                // While axis is undecided on a trackpad gesture, absorb small diagonal jitter if horizontal is present.
                return $precise && abs($dx) > 0.0 && $this->spaceSwipeAccumX >= $this->spaceSwipeAccumY * 0.5;
            }
            $this->spaceSwipeAxis = 1;
            if ($phase === 0) {
                $this->spaceSwipeRaw = $selIdx * $w - $this->spaceSwipeOffset;
                $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
            }
            ++$this->spaceSwipeToken;
        }
        $this->spaceSwipeLast = $t;
        // PlatformPageView+macOS.swift: raw += scrollingDeltaX * -0.5 (our $dx is -scrollingDeltaX).
        $this->spaceSwipeRaw += $dx * 0.5;
        $this->spaceSwipeSamples[] = [$t, $this->spaceSwipeRaw];
        while (count($this->spaceSwipeSamples) > 1 && ($t - $this->spaceSwipeSamples[0][0]) > 0.1) {
            array_shift($this->spaceSwipeSamples);
        }
        $shown = self::spaceRubberBand($this->spaceSwipeRaw, $maxPos);
        $this->spaceSwipeOffset = $selIdx * $w - $shown;
        if ($shown < $selIdx * $w && $selIdx > 0) {
            $this->spaceSwipeNeighbor = $keys[$selIdx - 1]; $this->spaceSwipeSide = -1;
        } elseif ($shown > $selIdx * $w && $selIdx + 1 < count($keys)) {
            $this->spaceSwipeNeighbor = $keys[$selIdx + 1]; $this->spaceSwipeSide = 1;
        } else {
            $this->spaceSwipeNeighbor = null; $this->spaceSwipeSide = 0;
        }
        if ($phase === 0) {
            $tok = ++$this->spaceSwipeToken; $weak = WeakReference::create($this);
            App::after(0.10, static function () use ($weak, $tok): void {
                $s = $weak->get();
                if ($s !== null && !$s->closed && $s->spaceSwipeToken === $tok) { $s->spaceSwipeAxis = 0; $s->finishSpaceSwipe(false); }
            });
        }
        return true;
    }

    /** Points/second over the last 100ms of raw strip positions (PlatformPageView+macOS.swift). */
    public function spaceSwipeVelocity(): float
    {
        if (count($this->spaceSwipeSamples) < 2) { return 0.0; }
        [$t0, $p0] = $this->spaceSwipeSamples[0];
        [$t1, $p1] = array_last($this->spaceSwipeSamples);
        $elapsed = $t1 - $t0;
        if ($elapsed <= 0.0 || $elapsed >= 0.1) { return 0.0; }
        return ($p1 - $p0) / $elapsed;
    }

    public function finishSpaceSwipe(bool $cancelled = false): void
    {
        $keys = array_keys($this->spaces->items);
        $count = count($keys);
        $selIdx = array_search($this->spaces->selection, $keys, true);
        if ($selIdx === false || $count <= 1) { return; }
        $w = max(164.0, $this->sidebarWidth);
        $raw = $this->spaceSwipeRaw;
        $velocity = $cancelled ? 0.0 : $this->spaceSwipeVelocity();
        $this->spaceSwipeSamples = [];

        if ($cancelled || $raw < 0.0) {
            $target = $cancelled ? $selIdx : 0;
        } else {
            $floor = min((int)floor($raw / $w), $count - 1);
            if (abs($velocity) >= 5.0) { // PlatformPageView.flingVelocity = 5
                $pick = $this->spaceSwipeAdopted ? $floor + ($velocity > 0 ? 1 : -1) : ($velocity > 0 ? $floor + 1 : $floor);
            } else {
                $pick = (int)round($raw / $w);
            }
            $target = min(max($pick, $floor - 1, 0), $floor + 1, $count - 1);
        }
        $targetPos = $target * $w;
        // Carry the flick into the spring only when it heads for the target.
        if (($velocity >= 0.0) === ($targetPos < $raw)) { $velocity = 0.0; }

        $changed = $target !== $selIdx;
        if ($changed) {
            $prev = $this->spaces->selection;
            $this->switchSpace($keys[$target]);
            $this->spaceSwipeNeighbor = $prev;
            $this->spaceSwipeSide = $selIdx < $target ? -1 : 1;
        }
        $this->spaceSwipeOffset = $targetPos - self::spaceRubberBand($raw, ($count - 1) * $w);
        $this->spaceSwipeRaw = $targetPos;
        $this->animateSpaceSpring(-$velocity);
    }

    /** Critically damped spring matching NookDesign.Motion.pageSettle (response: 0.25, dampingFraction: 1). */
    private function animateSpaceSpring(float $v0): void
    {
        $x0 = $this->spaceSwipeOffset;
        if (abs($x0) < 0.1 && abs($v0) < 1.0) {
            $this->spaceSwipeOffset = 0.0; $this->spaceSwipeNeighbor = null; $this->spaceSwipeSide = 0;
            $this->window?->invalidate();
            return;
        }
        $tok = ++$this->spaceSwipeToken;
        $t0 = hrtime(true) / 1e9;
        $omega = 2.0 * M_PI / 0.25;
        $weak = WeakReference::create($this);
        $step = static function () use (&$step, $weak, $tok, $x0, $v0, $t0, $omega): void {
            $s = $weak->get();
            if ($s === null || $s->closed || $s->spaceSwipeToken !== $tok) { $step = null; return; }
            $dt = max(0.0, (hrtime(true) / 1e9) - $t0);
            $decay = exp(-$omega * $dt);
            $x = ($x0 + ($v0 + $omega * $x0) * $dt) * $decay;
            $v = ($v0 - $omega * ($v0 + $omega * $x0) * $dt) * $decay;
            if ($dt >= 0.6 || (abs($x) < 0.1 && abs($v) < 1.0)) {
                $s->spaceSwipeOffset = 0.0; $s->spaceSwipeNeighbor = null; $s->spaceSwipeSide = 0;
                $step = null;
            } else {
                $s->spaceSwipeOffset = $x;
                App::after(0.008, $step);
            }
            $s->window?->invalidate();
        };
        App::after(0.008, $step);
    }

    /** New Tab starts an address draft, not a visible or native blank tab. */
    public function openTab(string $url = 'about:blank', bool $background = false, ?string $folderId = null): void
    {
        if ($this->closed || $this->window?->isDestroyed()) { return; }
        if ($url === 'about:blank') {
            if (!$background) { $this->beginAddress(true, true, $folderId); }
            return;
        }
        $targetFolder = !$background ? ($folderId ?? $this->draftFolderId) : $folderId;
        if (!$background) { $this->draftNewTab = false; $this->addressFocused = false; $this->draftFolderId = null; }
        if ($targetFolder !== null && !$this->isPrivate()) {
            try {
                $url = NavigationInput::url($url);
                $savedId = $this->saved->create($this->spaces->selection, BrowserSavedItems::PINNED, $url, $url, null, $targetFolder);
                $this->saved->toggleFolder($targetFolder, true);
                $this->addTab($url, $background, $this->spaces->selection, $savedId);
                return;
            } catch (Throwable $e) { $this->report($e->getMessage()); return; }
        }
        $this->addTab($url, $background, $this->spaces->selection);
    }

    private function addTab(string $url, bool $background, string $spaceId, ?string $savedId = null): void
    {
        if ($this->closed || $this->window?->isDestroyed()) { return; }
        try {
            $url = NavigationInput::url($url);
            if ($url !== 'about:blank' && $this->window === null) { throw new \LogicException('Browser window is not ready.'); }
            $profileId = $this->spaces->get($spaceId)->profileId;
            if ($this->isPrivate() && $profileId !== null) { throw new \LogicException('Private tabs cannot use a persistent profile'); }
            $this->profiles->name($profileId); // unknown named identities never fall back to Default
            $id = $this->tabs->add('about:blank', !$background, $profileId, $spaceId, $savedId);
            if ($savedId !== null && ($seed = $this->savedIcon($savedId)) !== null) {
                $this->tabs->update($id, ['favicon' => $seed, 'faviconPng' => $this->saved->items[$savedId]->favicon?->bytes]);
            }
            if ($this->tabs->selection === $id) { $this->selectionChanged(); }
            if ($url === 'about:blank') { return; }
            if ($savedId === null) { $this->tabs->update($id, ['pendingUrl' => $url]); $this->persistSession(); }
            App::go(function () use ($id, $url): void {
                try {
                    $view = $this->navigateTab($id, $url);
                    if ($view !== null && $this->tabs->selection === $id) { $this->addressFocused = false; $this->selectionChanged(); }
                } catch (Throwable $e) { if ($this->tabs->selection === $id) { $this->report($e->getMessage()); } }
            });
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    private function createView(string $id): WebView
    {
        $window = $this->window ?? throw new \LogicException('Browser window is not ready.');
        // CEF creates its own blank page. Attach listeners before requesting
        // the first real URL; there is no extra about:blank navigation.
        $view = $window->newWebView(new WebViewOptions(page: new PageOptions(untrusted: true), engine: WebEngine::Chromium,
            chromiumProfile: $this->tabs->items[$id]['profileId'], chromiumPrivate: $this->private));
        $this->views[$id] = $view;
        $this->touchTab($id);
        $weak = WeakReference::create($this);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak, $id): void { $weak->get()?->titled($id, $e->title); });
        $view->page()->on('didNavigate', static function (string $url) use ($weak, $id): void { $weak->get()?->navigated($id, $url); });
        $view->page()->on('addressChanged', static function (string $url) use ($weak, $id): void { $weak->get()?->addressChanged($id, $url); });
        $view->page()->on('faviconChanged', static function (string $url, string $png) use ($weak, $id): void { $weak->get()?->faviconChanged($id, $url, $png); });
        $view->page()->on('newTabRequested', static function (string $url, bool $background) use ($weak, $id): void {
            App::later(static fn() => $weak->get()?->newTabRequested($id, $url, $background));
        });
        $view->page()->on('loadingChanged', static function (bool $loading, bool $back, bool $forward) use ($weak, $id): void { $weak->get()?->loading($id, $loading, $back, $forward); });
        $view->page()->on('didFinishLoad', static function () use ($weak, $id): void { $weak->get()?->finished($id); });
        $view->page()->on('didFailLoad', static function (LoadError $e) use ($weak, $id): void { $weak->get()?->failed($id, $e); });
        $view->page()->setPermissionHandler(static fn(PermissionRequest $request) => $weak->get()?->permissionRequested($id, $request) ?? PermissionDecision::Dismiss);
        $view->page()->setAuthHandler(static fn(AuthRequest $request) => $weak->get()?->authRequested($id, $request) ?? new AuthResponse());
        $view->page()->setFileSelectionHandler(static fn(FileSelectionRequest $request) => $weak->get()?->fileSelectionRequested($id, $request) ?? []);
        $view->page()->on('willDownload', static function (DownloadEvent $e) use ($weak, $id): void {
            $state = $weak->get();
            if ($state === null) { $e->preventDefault(); return; }
            $state->chooseDownload($id, $e);
        });
        $view->page()->on('downloadProgress', static function (DownloadProgress $e) use ($weak, $id): void { $weak->get()?->downloadProgressed($id, $e); });
        Logger::debug("Browser $id Chromium page created on first navigation", 'browser');
        return $view;
    }

    private function navigateTab(string $id, string $url): ?WebView
    {
        if (!isset($this->tabs->items[$id])) { return null; }
        if ($url !== 'about:blank') {
            $url = BrowserContentBlocker::sanitizeUrl($url, $this->stripTrackingParams);
            if (BrowserContentBlocker::shouldBlockNavigation($url, $this->adBlockerEnabled, $this->adBlockerAllowlist(), array_keys($this->sessionBlockedBypass))) {
                $this->tabs->update($id, ['blockedUrl' => $url, 'loading' => false]);
                return null;
            }
        }
        if ($url !== 'about:blank' && $this->window === null) { throw new \LogicException('Browser window is not ready.'); }
        $token = $this->navigationRequests[$id] = ($this->navigationRequests[$id] ?? 0) + 1;
        $view = $this->views[$id] ?? null;
        if ($url === 'about:blank' && $this->find->visible && $this->find->tab === $id) { $this->closeFind(false); }
        if ($view === null && $url === 'about:blank') { $this->tabs->cancelNavigation($id); $this->syncFavicon($id); return null; }
        // Record the destination/title before entering any native creation or
        // load call. A URL-only new tab must never render a New Tab caption.
        $before = $this->tabs->items[$id];
        $this->tabs->beginNavigation($id, $url);
        $this->syncFavicon($id);
        try {
            if ($view === null && $before['profileId'] !== null) { Profile::prepare($before['profileId']); }
            if ($this->closed || $this->window === null || $this->window->isDestroyed() || !isset($this->tabs->items[$id]) || ($this->navigationRequests[$id] ?? null) !== $token) { return null; }
            $view ??= $this->createView($id);
            $view->page()->loadURL($url);
        } catch (Throwable $e) {
            if (($this->navigationRequests[$id] ?? null) !== $token || !isset($this->tabs->items[$id])) { return null; }
            $this->tabs->update($id, $before);
            throw $e;
        }
        Logger::debug("Browser $id navigation requested; WebView " . ($url === 'about:blank' ? 'placeholder requested' : 'surface requested for loading'), 'browser');
        return $view;
    }

    private function syncFavicon(string $id): void
    {
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null) { return; }
        $origin = FaviconCache::origin($tab['pendingUrl'] ?? $tab['url']);
        if ($origin === $tab['faviconOrigin']) { return; }
        $this->iconRequests[$id] = ($this->iconRequests[$id] ?? 0) + 1;
        $key = FaviconCache::scoped($tab['profileId'], $origin);
        $cached = $this->favicons->get($key); $png = $this->favicons->png($key);
        if ($cached === null && $tab['savedId'] !== null && ($saved = $this->saved->items[$tab['savedId']] ?? null) !== null && FaviconCache::origin($saved->url) === $origin) {
            $cached = $this->savedIcon($tab['savedId']); $png = $saved->favicon?->bytes;
        }
        $this->tabs->update($id, ['faviconOrigin' => $origin, 'favicon' => $cached, 'faviconPng' => $png]);
    }

    private function faviconChanged(string $id, string $url, string $png): void
    {
        $origin = FaviconCache::origin($url);
        if ($origin === null || ($this->tabs->items[$id]['faviconOrigin'] ?? null) !== $origin) { return; }
        $token = $this->iconRequests[$id] = ($this->iconRequests[$id] ?? 0) + 1;
        $digest = hash('xxh64', $png);
        $key = FaviconCache::scoped($this->tabs->items[$id]['profileId'], $origin);
        $cached = $this->favicons->matching($key, $digest);
        if ($cached !== null) { $this->tabs->update($id, ['favicon' => $cached, 'faviconPng' => $png]); $this->updateSavedIcon($id, $url, $png, $cached); Logger::debug("Browser $id favicon reused", 'browser'); return; }
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $id, $origin, $url, $key, $token, $png, $digest): void {
            try { $image = Image::fromBytes($png, 128); }
            catch (Throwable $e) { Logger::debug('Browser favicon decode failed', 'browser'); return; }
            $state = $weak->get();
            if ($state === null || ($state->iconRequests[$id] ?? null) !== $token || ($state->tabs->items[$id]['faviconOrigin'] ?? null) !== $origin) { return; }
            $state->favicons->put($key, $image, $digest, $png);
            $state->tabs->update($id, ['favicon' => $image, 'faviconPng' => $png]);
            $state->updateSavedIcon($id, $url, $png, $image);
            Logger::debug("Browser $id favicon decoded", 'browser');
        });
    }

    private function updateSavedIcon(string $tab, string $url, string $png, Image $image): void
    {
        $id = $this->tabs->items[$tab]['savedId'] ?? null;
        $row = $id === null ? null : ($this->saved->items[$id] ?? null);
        if ($row === null || $row->url !== $url) { return; }
        $this->savedImages[$id] = $image;
        try { $this->saved->setFavicon($id, $png); } catch (Throwable) { Logger::warn('Could not save destination icon', 'browser'); }
    }
    public function prepareSavedIcons(): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        foreach ($this->saved->items as $id => $row) {
            $bytes = $row->favicon?->bytes;
            if ($bytes === null || isset($this->savedImages[$id])) { continue; }
            try {
                if (strlen($bytes) > 131072 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) { throw new \RuntimeException('Invalid icon'); }
                $this->savedImages[$id] = Image::fromBytes($bytes, 128);
            } catch (Throwable) { Logger::warn('Could not decode saved destination icon', 'browser'); }
        }
        $this->window?->invalidate();
    }
    /** @return list<string> Space IDs belonging to the active profile (shared Favorites scope). */
    public function profileSpaceIds(): array
    {
        if ($this->isPrivate()) { return []; }
        $profile = $this->activeProfile();
        $ids = [];
        foreach ($this->spaces->items as $sp) {
            if ($sp->profileId === $profile) { $ids[] = $sp->spaceId; }
        }
        return $ids;
    }
    /** @return list<BrowserSavedRecord> Favorites shared across all spaces of the active profile. */
    public function profileFavorites(): array
    {
        return $this->isPrivate() ? [] : $this->saved->favoritesInSpaces($this->profileSpaceIds());
    }
    private function isAccessibleSaved(BrowserSavedRecord $row): bool
    {
        if ($row->spaceId === $this->spaces->selection) { return true; }
        return $row->kind === BrowserSavedItems::FAVORITE && in_array($row->spaceId, $this->profileSpaceIds(), true);
    }
    private function resequenceFavorites(string $movingId, string|bool|null $afterId): void
    {
        $favs = $this->profileFavorites();
        $others = array_values(array_filter($favs, static fn(BrowserSavedRecord $r) => $r->savedId !== $movingId));
        if (!isset($this->saved->items[$movingId])) { return; }
        $target = $this->saved->items[$movingId];
        if ($afterId === true) { $others[] = $target; }
        elseif ($afterId === null) { array_unshift($others, $target); }
        else {
            $idx = array_find_key($others, static fn(BrowserSavedRecord $r) => $r->savedId === $afterId);
            if ($idx === null) { $others[] = $target; }
            else { array_splice($others, $idx + 1, 0, [$target]); }
        }
        $pos = [];
        foreach ($others as $i => $r) { $pos[$r->savedId] = $i; }
        $this->saved->setPositions($pos);
    }
    public function savedIcon(string $id): ?Image { return $this->savedImages[$id] ?? null; }
    public function savedTab(string $id): ?string
    {
        foreach ($this->tabs->items as $tab) { if ($tab['savedId'] === $id) { return $tab['id']; } }
        return null;
    }
    public function savedLoaded(string $id): bool
    {
        $live = $this->savedTab($id);
        return $live !== null && (isset($this->views[$live]) || ($this->tabs->items[$live]['showWeb'] ?? false));
    }
    public function savedTag(string $id): string { return $this->savedTab($id) ?? 'saved:' . $id; }
    public function savedActive(string $id): bool { return ($this->tabs->active()['savedId'] ?? null) === $id; }
    public function savedDisplayTitle(string $id): string
    {
        $live = $this->savedTab($id);
        if ($live !== null) { return $this->tabs->items[$live]['customTitle'] ?? $this->tabs->items[$live]['title']; }
        return $this->saved->get($id)->title;
    }
    public function savedDisplayIcon(string $id): ?Image
    {
        $live = $this->savedTab($id);
        return ($live !== null ? $this->tabs->items[$live]['favicon'] : null) ?? $this->savedIcon($id);
    }
    /** Nook ignores query/fragment and trailing slash for the reset affordance.
     * Keep origin identity stricter: a different scheme or port is not home. */
    public function savedHasLeftHome(string $id): bool
    {
        $live = $this->savedTab($id); $saved = $this->saved->items[$id] ?? null;
        if ($live === null || $saved === null) { return false; }
        $tab = $this->tabs->items[$live]; $current = $tab['pendingUrl'] ?? $tab['url'];
        if ($current === 'about:blank') { return false; }
        $path = static fn(string $url) => rtrim((string)parse_url($url, PHP_URL_PATH), '/');
        return FaviconCache::origin($current) !== FaviconCache::origin($saved->url) || $path($current) !== $path($saved->url);
    }
    public function resetSavedHome(string $id): void
    {
        $saved = $this->saved->items[$id] ?? null; $live = $this->savedTab($id);
        if ($this->isPrivate() || $this->closed || $saved === null || $live === null || !$this->isAccessibleSaved($saved)) { return; }
        App::go(function () use ($live, $saved): void {
            if (($this->tabs->items[$live]['savedId'] ?? null) !== $saved->savedId) { return; }
            try { $this->navigateTab($live, $saved->url); }
            catch (Throwable $e) { $this->report($e->getMessage()); }
        });
    }
    /** Loaded saved rows unload; an already unloaded row can be removed. */
    public function closeSavedRow(string $id): void
    {
        $saved = $this->saved->items[$id] ?? null;
        if ($this->isPrivate() || $this->closed || $saved === null || !$this->isAccessibleSaved($saved)) { return; }
        $live = $this->savedTab($id);
        if ($live !== null && $this->savedLoaded($id)) { $this->closeTab($live); } else { if ($live !== null) { $this->closeTab($live); } $this->removeSaved($id); }
    }
    public function updateSavedMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== $this->window) { return; }
        $row = $this->tabs->active(); $item = App::menu()?->itemById('browser-pin-tab');
        if ($item === null) { return; }
        $label = ($row['savedId'] ?? null) !== null ? 'Unpin Tab' : 'Pin Tab';
        $enabled = !$this->isPrivate() && $row !== null && $row['url'] !== 'about:blank';
        if ($item->label !== $label) { $item->setLabel($label); }
        if ($item->isEnabled() !== $enabled) { $item->setEnabled($enabled); }
    }
    public function togglePinCurrentTab(): void
    {
        if ($this->isPrivate() || ($row = $this->tabs->active()) === null) { return; }
        if ($row['savedId'] !== null) {
            $this->removeSaved($row['savedId']);
            $this->showToast('pin.slash', 'Unpinned tab');
        } else {
            $this->pinTab($row['id'], BrowserSavedItems::PINNED);
            if (($this->tabs->items[$row['id']]['savedId'] ?? null) !== null) {
                $this->showToast('pin', 'Pinned tab');
            }
        }
    }
    public function pinTab(string $tab, string $kind, ?string $parentId = null, string|bool|null $afterId = true): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $row = $this->tabs->items[$tab] ?? throw new \RuntimeException('Tab is closed.');
            if ($row['spaceId'] !== $this->spaces->selection || $row['url'] === 'about:blank') { throw new \RuntimeException('Open a website before pinning it.'); }
            if ($row['savedId'] !== null) {
                $this->saved->move($row['savedId'], $kind, $parentId, $afterId, $this->spaces->selection);
                if ($kind === BrowserSavedItems::FAVORITE) { $this->resequenceFavorites($row['savedId'], $afterId); }
                if ($parentId !== null) { $this->saved->toggleFolder($parentId, true); }
                return;
            }
            $id = $this->saved->create($row['spaceId'], $kind, $row['url'], $row['title'], $row['faviconPng'], $parentId, $afterId);
            if ($kind === BrowserSavedItems::FAVORITE) { $this->resequenceFavorites($id, $afterId); }
            if ($parentId !== null) { $this->saved->toggleFolder($parentId, true); }
            $this->tabs->update($tab, ['savedId' => $id]);
            if ($row['favicon'] !== null) { $this->savedImages[$id] = $row['favicon']; }
            $this->updateSavedMenu(); $this->persistSession();
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function openSaved(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $row = $this->saved->get($id);
            if (!$this->isAccessibleSaved($row)) { throw new \RuntimeException('Saved destination belongs to another space.'); }
            if (BrowserSavedItems::isFolder($row->kind)) { $this->saved->toggleFolder($id); return; }
            $this->draftNewTab = false; $this->addressFocused = false; $this->draftFolderId = null;
            $live = $this->savedTab($id);
            if ($live !== null) { $this->tabs->selection = $live; $this->selectionChanged(); return; }
            $this->addTab($row->url, false, $this->spaces->selection, $id);
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function moveSaved(string $id, string $kind, ?string $parentId = null, string|bool|null $afterId = true): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $row = $this->saved->get($id);
            if ($this->isAccessibleSaved($row)) {
                $destSpace = $kind === BrowserSavedItems::FAVORITE ? $row->spaceId : $this->spaces->selection;
                $this->saved->move($id, $kind, $parentId, $afterId, $destSpace);
                if ($kind === BrowserSavedItems::FAVORITE) { $this->resequenceFavorites($id, $afterId); }
                else {
                    $live = $this->savedTab($id);
                    if ($live !== null) { $this->tabs->update($live, ['spaceId' => $destSpace]); }
                }
                if ($parentId !== null) { $this->saved->toggleFolder($parentId, true); }
            }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function removeSaved(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            $target = $this->saved->get($id);
            if (!$this->isAccessibleSaved($target)) { return; }
            $isFolder = BrowserSavedItems::isFolder($target->kind);
            $removed = $this->saved->remove($id);
            foreach ($removed as $rid) {
                unset($this->savedImages[$rid]);
                $live = $this->savedTab($rid);
                if ($live !== null) {
                    if ($isFolder) { $this->closeTab($live); }
                    else { $this->tabs->update($live, ['savedId' => null]); }
                }
            }
            $this->updateSavedMenu(); $this->persistSession();
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function createFolder(?string $parentId = null, string|bool|null $afterId = true, string $title = 'New Folder'): ?string
    {
        if ($this->isPrivate() || $this->closed) { return null; }
        try { return $this->saved->createFolder($this->spaces->selection, $title, $parentId, $afterId); }
        catch (Throwable $e) { $this->report($e->getMessage()); return null; }
    }
    public function promptRenameFolder(string $id): void
    {
        if ($this->isPrivate() || $this->closed || $this->window === null || $this->window->isDestroyed()) { return; }
        $row = $this->saved->items[$id] ?? null;
        if ($row === null || !BrowserSavedItems::isFolder($row->kind) || $row->spaceId !== $this->spaces->selection) { return; }
        $name = Dialog::prompt($this->window, 'Rename Folder', $row->title);
        if ($name === null || $this->window === null || $this->window->isDestroyed()) { return; }
        try { $this->saved->renameFolder($id, $name); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function toggleFolder(string $id, ?bool $open = null): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            if (($this->saved->items[$id]->spaceId ?? null) === $this->spaces->selection) { $this->saved->toggleFolder($id, $open); }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function setAllFoldersOpen(bool $open): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try { $this->saved->setAllFoldersOpen($this->spaces->selection, $open); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function alphabetizeFolder(string $id): void
    {
        if ($this->isPrivate() || $this->closed) { return; }
        try {
            if (($this->saved->items[$id]->spaceId ?? null) === $this->spaces->selection) { $this->saved->alphabetizeFolder($id); }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function cancelDrag(): void { $this->clearDragIndicators(); }
    private function clearDragIndicators(): void
    {
        $this->draggingRowId = $this->dropTargetFolderId = $this->dropTargetSection = $this->dropIndicatorId = null;
        $this->dropLineY = null; $this->dropIndex = null; $this->dropDepth = 0;
        $this->dropIndicatorSide = $this->dropPlacement = $this->dragCardTitle = $this->lastHapticKey = '';
        $this->dragCardIcon = null;
    }
    /** Plays a trackpad haptic tick once whenever the canonical drop destination changes (Nook NookDragSessionManager). */
    private function tickDropHaptic(): void
    {
        $key = match ($this->dropTargetSection) {
            'favorite' => 'fav:' . (int)$this->dropIndex,
            'space-title' => 'space-title',
            'folder' => 'folder:' . (string)$this->dropTargetFolderId,
            'pinned' => 'pinned:' . ((int)$this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0)) . ':' . $this->dropDepth,
            'tab-folder' => 'tab-folder:' . ((int)$this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0)) . ':' . $this->dropDepth,
            'ordinary' => 'ord:' . ((int)$this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0)),
            default => 'none',
        };
        if ($key === $this->lastHapticKey) { return; }
        $prev = $this->lastHapticKey;
        $this->lastHapticKey = $key;
        if ($this->window === null || ($key === 'none' && $prev === '')) { return; }
        \MyPHP\Haptics::selection();
    }
    private function updateDragPointer(string $title, ?Image $icon, string $symbol, ?float $grabX = null, ?float $grabY = null): void
    {
        $this->dragCardTitle = $title; $this->dragCardIcon = $icon; $this->dragCardSymbol = $symbol;
        if ($grabX !== null && is_finite($grabX)) { $this->dragGrabX = max(12.0, min(180.0, $grabX)); }
        if ($grabY !== null && is_finite($grabY)) { $this->dragGrabY = max(8.0, min(32.0, $grabY)); }
        if ($this->window?->runtime !== null) {
            $this->dragX = $this->window->runtime->input->mouseX;
            $this->dragY = $this->window->runtime->input->mouseY;
        }
    }
    /** Resolves Nook-style drop zone, placement (.before/.after/.into), depth and line Y from live pointer coordinates. */
    private function resolvePointerDrop(string $id, string $sourceKind, float $px, float $py): bool
    {
        $ntR = $this->dropRects['new-tab'] ?? null;
        $favR = $this->dropRects['favorites'] ?? null;
        $stR = $this->dropRects['space-title'] ?? null;
        if ($ntR === null && $favR === null && $stR === null) { return false; }
        $this->dropTargetSection = $this->dropTargetFolderId = $this->dropIndicatorId = null;
        $this->dropLineY = null; $this->dropIndex = null; $this->dropDepth = 0; $this->dropPlacement = $this->dropIndicatorSide = '';
        $sideR = $this->dropRects['sidebar'] ?? null;
        if ($sideR !== null && ($px < $sideR[0] - 16.0 || $px > $sideR[0] + $sideR[2] + 24.0)) { return true; }
        $isFolder = BrowserSavedItems::isFolder($sourceKind);
        $canPin = !$this->isPrivate() && ($sourceKind !== 'ordinary' || ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank');
        // 1. Favorites drop zone (Nook PinnedGrid): grid column/row index, never accepts folders.
        if ($canPin && !$isFolder && $favR !== null && $py >= $favR[1] - 12.0 && $py <= $favR[1] + $favR[3] + 8.0) {
            $favs = $this->profileFavorites();
            $this->dropTargetSection = 'favorite'; $this->dropPlacement = 'before';
            if ($favs === []) { $this->dropIndex = 0; return true; }
            $width = max(1.0, $favR[2]);
            $count = count($favs) + ($sourceKind === BrowserSavedItems::FAVORITE ? 0 : 1);
            $cols = min(4, max(1, $count), max(1, (int)floor(($width + 8.0) / (48.0 + 8.0))));
            $colW = max(1.0, ($width + 8.0) / $cols);
            $col = min(max(0, (int)round(($px - $favR[0]) / $colW)), $cols);
            $row = max(0, (int)floor(($py - $favR[1]) / 56.0));
            $idx = min(max(0, $row * $cols + $col), count($favs));
            $this->dropIndex = $idx;
            $hit = $favs[min($idx, count($favs) - 1)]->savedId;
            $this->dropIndicatorId = $hit === $id ? null : $hit;
            return true;
        }
        // 2. Space title header (Nook SpaceSwitcherTitle): drops into the space's Pinned root.
        if ($canPin && $stR !== null && $py >= $stR[1] && $py <= $stR[1] + $stR[3]) {
            $this->dropTargetSection = 'space-title'; $this->dropIndex = 0; $this->dropPlacement = 'before';
            return true;
        }
        $stride = 38.0;
        // 3. Pinned section (above New Tab button).
        if ($canPin && $ntR !== null && $py < $ntR[1]) {
            $outline = $this->saved->pinnedOutline($this->spaces->selection);
            if ($outline === []) {
                $this->dropTargetSection = 'pinned'; $this->dropIndex = 0; $this->dropPlacement = 'before';
                return true;
            }
            $pinnedTopY = $ntR[1] - 27.5 - count($outline) * $stride;
            $relY = max(0.0, $py - $pinnedTopY);
            if ($relY >= count($outline) * $stride) {
                $this->dropTargetSection = 'pinned'; $this->dropIndex = count($outline); $this->dropPlacement = 'before';
                $this->dropLineY = $pinnedTopY + count($outline) * $stride;
                return true;
            }
            $idx = max(0, min(count($outline) - 1, (int)floor($relY / $stride)));
            $frac = ($relY - $idx * $stride) / $stride;
            $entry = $outline[$idx]; $row = $entry['row']; $depth = $entry['depth'];
            if ($isFolder && ($row->savedId === $id || in_array($id, $this->saved->folderChain($row->savedId) ?? [], true))) { return true; }
            if (BrowserSavedItems::isFolder($row->kind)) {
                if ($frac < 1.0 / 3.0) {
                    $this->dropTargetSection = 'pinned'; $this->dropIndex = $idx; $this->dropPlacement = 'before'; $this->dropDepth = $depth;
                    $this->dropLineY = $pinnedTopY + $idx * $stride;
                } elseif ($frac > 2.0 / 3.0) {
                    $next = $outline[$idx + 1] ?? null;
                    $this->dropTargetSection = 'pinned'; $this->dropIndex = $idx; $this->dropPlacement = 'after';
                    $this->dropDepth = ($next !== null && $next['depth'] > $depth) ? $next['depth'] : $depth;
                    $this->dropLineY = $pinnedTopY + ($idx + 1) * $stride;
                } elseif ($row->savedId !== $id) {
                    $this->dropTargetSection = 'folder'; $this->dropTargetFolderId = $row->savedId; $this->dropIndex = $idx; $this->dropPlacement = 'into';
                }
            } else {
                $before = $frac < 0.5;
                $this->dropTargetSection = 'pinned'; $this->dropIndex = $idx; $this->dropPlacement = $before ? 'before' : 'after'; $this->dropDepth = $depth;
                $this->dropLineY = $pinnedTopY + ($before ? $idx : $idx + 1) * $stride;
            }
            // Hide no-op drop line immediately adjacent to the dragged row itself.
            if ($this->dropTargetSection === 'pinned' && $sourceKind !== 'ordinary') {
                $srcIdx = array_find_key($outline, static fn(array $r) => $r['row']->savedId === $id);
                $gap = $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0);
                if ($srcIdx !== null && ($gap === $srcIdx || $gap === $srcIdx + 1)) { $this->dropLineY = null; }
            }
            return true;
        }
        // 4. Unified ordinary section below "+ New Tab" (Nook TabTree .tabs: folders and loose tabs interleaved).
        $ordOutline = $this->ordinaryOutline();
        $ordTopY = $ntR !== null ? $ntR[1] + 30.5 : $py;
        if ($ordOutline === []) {
            if ($isFolder && $this->isPrivate()) { return true; }
            $this->dropTargetSection = 'ordinary'; $this->dropIndex = 0; $this->dropPlacement = 'before'; $this->dropDepth = 0;
            $this->dropLineY = $ordTopY;
            return true;
        }
        $relY = max(0.0, $py - $ordTopY);
        if ($relY >= count($ordOutline) * $stride) {
            if ($isFolder && $this->isPrivate()) { return true; }
            $this->dropTargetSection = 'ordinary'; $this->dropIndex = count($ordOutline); $this->dropPlacement = 'before'; $this->dropDepth = 0;
            $this->dropLineY = $ordTopY + count($ordOutline) * $stride;
            return true;
        }
        $idx = max(0, min(count($ordOutline) - 1, (int)floor($relY / $stride)));
        $frac = ($relY - $idx * $stride) / $stride;
        $item = $ordOutline[$idx]; $depth = $item['depth'];
        if ($item['type'] === 'saved') {
            /** @var BrowserSavedRecord $row */
            $row = $item['entry']['row'];
            if ($isFolder && ($row->savedId === $id || in_array($id, $this->saved->folderChain($row->savedId) ?? [], true))) { return true; }
            if (BrowserSavedItems::isFolder($row->kind)) {
                if ($frac < 1.0 / 3.0) {
                    $this->dropTargetSection = 'ordinary'; $this->dropIndex = $idx; $this->dropPlacement = 'before'; $this->dropDepth = $depth;
                    $this->dropLineY = $ordTopY + $idx * $stride;
                } elseif ($frac > 2.0 / 3.0) {
                    $next = $ordOutline[$idx + 1] ?? null;
                    $this->dropTargetSection = 'ordinary'; $this->dropIndex = $idx; $this->dropPlacement = 'after';
                    $this->dropDepth = ($next !== null && $next['depth'] > $depth) ? $next['depth'] : $depth;
                    $this->dropLineY = $ordTopY + ($idx + 1) * $stride;
                } elseif ($row->savedId !== $id) {
                    $this->dropTargetSection = 'folder'; $this->dropTargetFolderId = $row->savedId; $this->dropIndex = $idx; $this->dropPlacement = 'into';
                }
            } else {
                $before = $frac < 0.5;
                $this->dropTargetSection = 'ordinary'; $this->dropIndex = $idx; $this->dropPlacement = $before ? 'before' : 'after'; $this->dropDepth = $depth;
                $this->dropLineY = $ordTopY + ($before ? $idx : $idx + 1) * $stride;
            }
        } else {
            if ($isFolder && $this->isPrivate()) { return true; }
            $before = $frac < 0.5;
            $this->dropTargetSection = 'ordinary'; $this->dropIndex = $idx; $this->dropPlacement = $before ? 'before' : 'after'; $this->dropDepth = 0;
            $this->dropLineY = $ordTopY + ($before ? $idx : $idx + 1) * $stride;
        }
        // Hide no-op drop line immediately adjacent to the dragged row itself.
        if ($this->dropTargetSection === 'ordinary') {
            $srcKey = ($sourceKind === 'ordinary' ? 'tab:' : 'saved:') . $id;
            $srcIdx = array_find_key($ordOutline, static fn(array $r) => $r['key'] === $srcKey);
            $gap = $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0);
            if ($srcIdx !== null && ($gap === $srcIdx || $gap === $srcIdx + 1)) { $this->dropLineY = null; }
        }
        return true;
    }
    /** Commits a resolved pointer drop using Nook TabsController+Sidebar semantics. */
    private function commitPointerDrop(string $id, string $sourceKind): void
    {
        $sec = $this->dropTargetSection; $idx = $this->dropIndex; $place = $this->dropPlacement; $folder = $this->dropTargetFolderId;
        $this->clearDragIndicators();
        if ($sec === null || $this->closed) { return; }
        if ($sec === 'favorite') {
            if ($this->isPrivate() || BrowserSavedItems::isFolder($sourceKind)) { return; }
            $favs = $this->profileFavorites();
            $before = array_slice($favs, 0, max(0, (int)$idx));
            $afterId = null;
            foreach ($before as $r) { if ($r->savedId !== $id) { $afterId = $r->savedId; } }
            if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::FAVORITE, null, $afterId); }
            else { $this->moveSaved($id, BrowserSavedItems::FAVORITE, null, $afterId); }
            return;
        }
        if ($sec === 'space-title') {
            if ($this->isPrivate()) { return; }
            if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::PINNED, null, null); }
            else { $this->moveSaved($id, BrowserSavedItems::isFolder($sourceKind) ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED, null, null); }
            return;
        }
        if ($sec === 'folder' && $folder !== null && $folder !== $id && isset($this->saved->items[$folder])) {
            if ($this->isPrivate()) { return; }
            if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::PINNED, $folder, true); }
            else { $this->moveSaved($id, BrowserSavedItems::isFolder($sourceKind) ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED, $folder, true); }
            return;
        }
        if ($sec === 'pinned' || $sec === 'tab-folder') {
            if ($this->isPrivate()) { return; }
            $inTabFolders = $sec === 'tab-folder';
            $outline = $inTabFolders ? $this->saved->ordinaryFolderOutline($this->spaces->selection) : $this->saved->pinnedOutline($this->spaces->selection);
            $destKind = BrowserSavedItems::isFolder($sourceKind)
                ? ($inTabFolders ? BrowserSavedItems::TAB_FOLDER : BrowserSavedItems::FOLDER)
                : BrowserSavedItems::PINNED;
            $destParent = null; $afterId = true;
            if ($idx !== null && $idx < count($outline)) {
                $row = $outline[$idx]['row'];
                if ($row->savedId === $id) { return; }
                if ($place === 'after' && $idx + 1 < count($outline) && $outline[$idx + 1]['depth'] > $outline[$idx]['depth']) {
                    // Open folder: right below its header is its first child.
                    $destParent = $row->savedId; $afterId = null;
                } elseif ($place === 'after') {
                    $destParent = $row->parentId; $afterId = $row->savedId;
                } else {
                    $destParent = $row->parentId;
                    $sibKinds = $destParent === null && $inTabFolders ? [BrowserSavedItems::TAB_FOLDER] : null;
                    $siblings = array_values(array_filter($this->saved->children($this->spaces->selection, $destParent, $sibKinds), static fn(BrowserSavedRecord $r) => $r->savedId !== $id));
                    $sibIdx = array_find_key($siblings, static fn(BrowserSavedRecord $r) => $r->savedId === $row->savedId);
                    $afterId = ($sibIdx === null || $sibIdx === 0) ? null : $siblings[$sibIdx - 1]->savedId;
                }
            }
            if ($destParent !== null && BrowserSavedItems::isFolder($sourceKind)) { $destKind = BrowserSavedItems::FOLDER; }
            if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::PINNED, $destParent, $afterId); }
            else { $this->moveSaved($id, $destKind, $destParent, $afterId); }
            return;
        }
        if ($sec === 'ordinary') {
            $ordOutline = $this->ordinaryOutline();
            $isFolder = BrowserSavedItems::isFolder($sourceKind);
            if ($isFolder && $this->isPrivate()) { return; }
            // Check if dropping inside a nested TAB_FOLDER (after an open folder header, or beside a depth>0 child).
            if ($idx !== null && $idx < count($ordOutline) && $ordOutline[$idx]['type'] === 'saved') {
                /** @var BrowserSavedRecord $targetRow */
                $targetRow = $ordOutline[$idx]['entry']['row'];
                if ($place === 'after' && $idx + 1 < count($ordOutline) && $ordOutline[$idx + 1]['depth'] > $ordOutline[$idx]['depth']) {
                    if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::PINNED, $targetRow->savedId, null); }
                    else { $this->moveSaved($id, $isFolder ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED, $targetRow->savedId, null); }
                    return;
                }
                if ($ordOutline[$idx]['depth'] > 0) {
                    $destParent = $targetRow->parentId;
                    if ($place === 'after') { $afterId = $targetRow->savedId; }
                    else {
                        $siblings = array_values(array_filter($this->saved->children($this->spaces->selection, $destParent), static fn(BrowserSavedRecord $r) => $r->savedId !== $id));
                        $sibIdx = array_find_key($siblings, static fn(BrowserSavedRecord $r) => $r->savedId === $targetRow->savedId);
                        $afterId = ($sibIdx === null || $sibIdx === 0) ? null : $siblings[$sibIdx - 1]->savedId;
                    }
                    if ($sourceKind === 'ordinary') { $this->pinTab($id, BrowserSavedItems::PINNED, $destParent, $afterId); }
                    else { $this->moveSaved($id, $isFolder ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED, $destParent, $afterId); }
                    return;
                }
            }
            // Root-level placement in the unified ordinary section (mixing TAB_FOLDERs and loose ordinary tabs).
            $movingKind = $isFolder ? 'saved' : 'tab';
            $movingId = $id;
            if ($isFolder) {
                $this->moveSaved($id, BrowserSavedItems::TAB_FOLDER, null, true);
            } elseif ($sourceKind !== 'ordinary') {
                $live = $this->savedTab($id);
                $saved = $this->saved->items[$id] ?? null;
                if ($live === null && $saved !== null) {
                    $this->openSaved($id);
                    $live = $this->savedTab($id);
                }
                $this->removeSaved($id);
                if ($live === null) { return; }
                $movingId = $live;
            }
            // Collect current depth-0 roots in display order, excluding the moving item, and compute exact root slot.
            $roots = []; $insertAt = 0; $seenMoving = false;
            $targetSlot = ($idx === null || $idx >= count($ordOutline)) ? count($ordOutline) : ($idx + ($place === 'after' ? 1 : 0));
            foreach ($ordOutline as $i => $item) {
                if ($item['depth'] !== 0) { continue; }
                $rKind = $item['type'] === 'saved' ? 'saved' : 'tab';
                $rId = $item['type'] === 'saved' ? $item['entry']['row']->savedId : $item['tab']['id'];
                if ($rKind === $movingKind && $rId === $movingId) { $seenMoving = true; continue; }
                if ($i < $targetSlot) { $insertAt = count($roots) + 1; }
                $roots[] = ['kind' => $rKind, 'id' => $rId];
            }
            if (!$seenMoving && $targetSlot >= count($ordOutline)) { $insertAt = count($roots); }
            array_splice($roots, max(0, min(count($roots), $insertAt)), 0, [['kind' => $movingKind, 'id' => $movingId]]);
            $this->resequenceOrdinaryRoots($roots);
        }
    }
    public function dragFavorite(string $id, float $dx, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if ($this->isPrivate() || $this->closed || !is_finite($dx) || !is_finite($dy) || !isset($this->saved->items[$id])) { return; }
        $this->draggingRowId = $id;
        $this->updateDragPointer($this->savedDisplayTitle($id), $this->savedDisplayIcon($id), 'globe', $grabX, $grabY);
        if ($this->window?->runtime !== null && $this->resolvePointerDrop($id, BrowserSavedItems::FAVORITE, $this->dragX, $this->dragY)) { $this->tickDropHaptic(); return; }
        $this->dropTargetFolderId = null;
        if ($dy >= 44.0 && abs($dy) > abs($dx)) {
            $this->dropTargetSection = 'pinned'; $this->dropIndicatorId = null; $this->dropIndicatorSide = '';
            return;
        }
        $favs = $this->profileFavorites();
        $idx = array_find_key($favs, static fn(BrowserSavedRecord $r) => $r->savedId === $id);
        $steps = (int)round($dx / 56.0);
        if ($idx === null || $steps === 0 || count($favs) <= 1) {
            $this->dropTargetSection = 'favorite'; $this->dropIndicatorId = null; $this->dropIndicatorSide = '';
            return;
        }
        $target = max(0, min(count($favs) - 1, $idx + $steps));
        $this->dropTargetSection = 'favorite';
        $this->dropIndicatorId = $target === $idx ? null : $favs[$target]->savedId;
        $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
    }
    public function reorderFavorite(string $id, float $dx, float $dy = 0.0): void
    {
        if ($this->window?->runtime !== null && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, BrowserSavedItems::FAVORITE);
            return;
        }
        $this->clearDragIndicators();
        if ($this->isPrivate() || $this->closed || !is_finite($dx) || !is_finite($dy)) { return; }
        // Cross-section drag: dragging a favorite tile downward moves it into Pinned.
        if ($dy >= 44.0 && abs($dy) > abs($dx)) {
            $this->moveSaved($id, BrowserSavedItems::PINNED, null, null);
            return;
        }
        $favs = $this->profileFavorites();
        $idx = array_find_key($favs, static fn(BrowserSavedRecord $r) => $r->savedId === $id);
        if ($idx === null || count($favs) <= 1) { return; }
        $steps = (int)round($dx / 56.0);
        if ($steps === 0) { return; }
        $target = max(0, min(count($favs) - 1, $idx + $steps));
        if ($target === $idx) { return; }
        $others = array_values(array_filter($favs, static fn(BrowserSavedRecord $r) => $r->savedId !== $id));
        $afterId = $target === 0 ? null : $others[$target - 1]->savedId;
        $this->moveSaved($id, BrowserSavedItems::FAVORITE, null, $afterId);
    }
    public function dragPinnedRow(string $id, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if ($this->isPrivate() || $this->closed || !is_finite($dy) || !isset($this->saved->items[$id])) { return; }
        $this->draggingRowId = $id;
        $moving = $this->saved->items[$id];
        $this->updateDragPointer(BrowserSavedItems::isFolder($moving->kind) ? $moving->title : $this->savedDisplayTitle($id),
            BrowserSavedItems::isFolder($moving->kind) ? null : $this->savedDisplayIcon($id),
            BrowserSavedItems::isFolder($moving->kind) ? 'folder.fill' : 'globe', $grabX, $grabY);
        if ($this->window?->runtime !== null && $this->resolvePointerDrop($id, $moving->kind, $this->dragX, $this->dragY)) { $this->tickDropHaptic(); return; }
        $this->dropTargetFolderId = $this->dropIndicatorId = null; $this->dropIndicatorSide = '';
        $outline = $this->saved->pinnedOutline($this->spaces->selection);
        $idx = array_find_key($outline, static fn(array $r) => $r['row']->savedId === $id);
        if ($idx === null) { $this->dropTargetSection = null; return; }
        $steps = (int)round($dy / 38.0);
        if ($moving->kind === BrowserSavedItems::PINNED) {
            if ($idx + $steps < 0 && $dy <= -48.0) { $this->dropTargetSection = 'favorite'; return; }
            if ($idx + $steps >= count($outline) && $dy >= 48.0) { $this->dropTargetSection = 'ordinary'; return; }
        }
        $targetIdx = max(0, min(count($outline) - 1, $idx + $steps));
        $targetRow = $outline[$targetIdx]['row'];
        $offset = $dy - ($targetIdx - $idx) * 38.0;
        if ($targetRow->savedId !== $id && $targetRow->kind === BrowserSavedItems::FOLDER && abs($offset) <= 12.0
            && !in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true)) {
            $this->dropTargetSection = 'folder';
            $this->dropTargetFolderId = $targetRow->savedId;
            return;
        }
        $this->dropTargetSection = 'pinned';
        if ($targetIdx !== $idx && $targetRow->savedId !== $id && !in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true)) {
            $this->dropIndicatorId = $targetRow->savedId;
            $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
        }
    }
    public function endDragPinnedRow(string $id, float $dy): void
    {
        if ($this->window?->runtime !== null && isset($this->saved->items[$id]) && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, $this->saved->items[$id]->kind);
            return;
        }
        $dropFolder = $this->dropTargetFolderId;
        $this->clearDragIndicators();
        if ($this->isPrivate() || $this->closed || !is_finite($dy) || !isset($this->saved->items[$id])) { return; }
        $moving = $this->saved->items[$id];
        if ($dropFolder !== null && $dropFolder !== $id && isset($this->saved->items[$dropFolder])) {
            $this->moveSaved($id, $moving->kind, $dropFolder, true);
            return;
        }
        $outline = $this->saved->pinnedOutline($this->spaces->selection);
        $idx = array_find_key($outline, static fn(array $r) => $r['row']->savedId === $id);
        if ($idx === null) { return; }
        $steps = (int)round($dy / 38.0);
        if ($moving->kind === BrowserSavedItems::PINNED) {
            if ($idx + $steps < 0 && $dy <= -48.0) { $this->moveSaved($id, BrowserSavedItems::FAVORITE); return; }
            if ($idx + $steps >= count($outline) && $dy >= 48.0) { $this->removeSaved($id); return; }
        }
        if (count($outline) <= 1 || $steps === 0) { return; }
        $targetIdx = max(0, min(count($outline) - 1, $idx + $steps));
        if ($targetIdx === $idx) { return; }
        $targetRow = $outline[$targetIdx]['row'];
        if (in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true) || $targetRow->savedId === $id) { return; }
        $destParent = $targetRow->parentId;
        $siblings = array_values(array_filter($this->saved->children($this->spaces->selection, $destParent), static fn(BrowserSavedRecord $r) => $r->savedId !== $id));
        if ($steps > 0) {
            $afterId = $targetRow->savedId;
        } else {
            $sibIdx = array_find_key($siblings, static fn(BrowserSavedRecord $r) => $r->savedId === $targetRow->savedId);
            $afterId = ($sibIdx === null || $sibIdx === 0) ? null : $siblings[$sibIdx - 1]->savedId;
        }
        $this->moveSaved($id, $moving->kind, $destParent, $afterId);
    }
    public function dragOrdinaryTab(string $id, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if ($this->closed || !is_finite($dy) || !isset($this->tabs->items[$id])) { return; }
        $this->draggingRowId = $id;
        $tabRow = $this->tabs->items[$id];
        $this->updateDragPointer($this->tabLabel($tabRow), $tabRow['favicon'], 'globe', $grabX, $grabY);
        if ($this->window?->runtime !== null && $this->resolvePointerDrop($id, 'ordinary', $this->dragX, $this->dragY)) { $this->tickDropHaptic(); return; }
        $this->dropTargetFolderId = $this->dropIndicatorId = null; $this->dropIndicatorSide = '';
        $tabs = $this->visibleTabs();
        $idx = array_find_key($tabs, static fn(array $r) => $r['id'] === $id);
        if ($idx === null) { $this->dropTargetSection = null; return; }
        $steps = (int)round($dy / 38.0);
        if (!$this->isPrivate() && ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank' && $idx + $steps < -1 && $dy <= -56.0) {
            $outline = $this->saved->pinnedOutline($this->spaces->selection);
            $above = abs($idx + $steps) - 2;
            if ($above >= count($outline) + 1) {
                $this->dropTargetSection = 'favorite';
                return;
            }
            $pinIdx = count($outline) - 1 - $above;
            if ($pinIdx >= 0 && $pinIdx < count($outline) && $outline[$pinIdx]['row']->kind === BrowserSavedItems::FOLDER) {
                $this->dropTargetSection = 'folder';
                $this->dropTargetFolderId = $outline[$pinIdx]['row']->savedId;
            } else {
                $this->dropTargetSection = 'pinned';
            }
            return;
        }
        $this->dropTargetSection = 'ordinary';
        if (count($tabs) > 1 && $steps !== 0) {
            $target = max(0, min(count($tabs) - 1, $idx + $steps));
            if ($target !== $idx) {
                $this->dropIndicatorId = $tabs[$target]['id'];
                $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
            }
        }
    }
    public function reorderOrdinaryTab(string $id, float $dy): void
    {
        if ($this->window?->runtime !== null && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, 'ordinary');
            return;
        }
        $targetSec = $this->dropTargetSection;
        $this->clearDragIndicators();
        if ($this->closed || !is_finite($dy) || !isset($this->tabs->items[$id])) { return; }
        $tabs = $this->visibleTabs();
        $idx = array_find_key($tabs, static fn(array $r) => $r['id'] === $id);
        if ($idx === null) { return; }
        $steps = (int)round($dy / 38.0);
        // Cross-section drag: upward into Favorites, Folder, or Pinned section.
        if (!$this->isPrivate() && $idx + $steps < -1 && $dy <= -56.0 && ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank') {
            $outline = $this->saved->pinnedOutline($this->spaces->selection);
            $above = abs($idx + $steps) - 2;
            if ($targetSec === 'favorite' || $above >= count($outline) + 1) {
                $this->pinTab($id, BrowserSavedItems::FAVORITE);
                return;
            }
            $pinIdx = count($outline) - 1 - $above;
            if ($pinIdx >= 0 && $pinIdx < count($outline) && $outline[$pinIdx]['row']->kind === BrowserSavedItems::FOLDER) {
                $this->pinTab($id, BrowserSavedItems::PINNED, $outline[$pinIdx]['row']->savedId);
            } else {
                $this->pinTab($id, BrowserSavedItems::PINNED);
            }
            return;
        }
        if (count($tabs) <= 1 || $steps === 0) { return; }
        $target = max(0, min(count($tabs) - 1, $idx + $steps));
        if ($target === $idx) { return; }
        $others = array_values(array_filter($tabs, static fn(array $r) => $r['id'] !== $id));
        $afterId = $target === 0 ? null : $others[$target - 1]['id'];
        $this->tabs->reorder($id, $afterId);
        $this->persistSession();
    }

    private function newTabRequested(string $source, string $url, bool $background): void
    {
        // Renderer requests from a tab closed or hidden in the meantime are
        // not allowed to steal selection or create unexpected tabs.
        if ($source !== $this->tabs->selection || !isset($this->views[$source])) { return; }
        Logger::debug('Browser user tab request accepted (' . ($background ? 'background' : 'foreground') . ')', 'browser');
        $this->addTab($url, $background, $this->tabs->items[$source]['spaceId']);
    }

    /** Native Profiles menu: selection never changes an existing tab's context. */
    public function profileMenu(): array
    {
        if ($this->isPrivate()) { return [new MenuItem('Private window — no persistent profiles', disabled: true)]; }
        $reset = $delete = [];
        $entries = [new MenuItem('Default', $this->profileAction(fn() => $this->switchProfile(null)),
            type: MenuItem::RADIO, checked: $this->activeProfile() === null)];
        foreach ($this->profiles->items as $id => $row) {
            $entries[] = new MenuItem($row->name, $this->profileAction(fn() => $this->switchProfile($id)),
                type: MenuItem::RADIO, checked: $this->activeProfile() === $id);
            $reset[] = new MenuItem($row->name, $this->profileAction(fn() => $this->confirmNamedProfileAction($id, false)));
            $delete[] = new MenuItem($row->name, $this->profileAction(fn() => $this->confirmNamedProfileAction($id, true)));
        }
        $entries[] = MenuItem::separator();
        $entries[] = new MenuItem('New Profile…', $this->profileAction($this->createProfile(...)));
        $entries[] = new MenuItem('Rename Current Profile…', $this->profileAction($this->renameCurrentProfile(...)), disabled: $this->activeProfile() === null);
        $entries[] = MenuItem::separator();
        $entries[] = new MenuItem('Reset Profile Data…', submenu: $reset, disabled: $reset === []);
        $entries[] = new MenuItem('Delete Profile…', submenu: $delete, disabled: $delete === []);
        return $entries;
    }

    /** Reject a stale regular Profiles submenu click from a private window. */
    private function profileAction(\Closure $action): \Closure
    {
        return function (MenuItem $item, ?Window $owner) use ($action): void {
            if ($this->window === null || $this->window->isDestroyed() || ($owner ?? Window::focused()) !== $this->window) { return; }
            App::later(function () use ($action): void {
                if ($this->window !== null && !$this->window->isDestroyed()) { App::go($action); }
            });
        };
    }

    public function switchProfile(?string $id): void
    {
        if ($this->isPrivate() || $this->closed || $this->window?->isDestroyed()) { return; }
        try {
            $name = $this->profiles->name($id);
            if ($this->activeProfile() === $id) { $this->switchSpace($this->spaces->selection); return; }
            $space = $this->spaces->forProfile($id);
            if ($space !== null) { $this->switchSpace($space->spaceId); return; }
            if ($this->window !== null && Profile::resetPending()) { throw new \RuntimeException('Finish or cancel the pending profile reset first.'); }
            // Selecting a previously unused profile creates its first space;
            // existing space/profile ownership is never changed implicitly.
            $this->switchSpace($this->spaces->create($this->spaces->availableName($name), $id));
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    private function tabVisibleInSpace(array $tab, string $spaceId): bool
    {
        if ($tab['spaceId'] === $spaceId) { return true; }
        $savedId = $tab['savedId'] ?? null;
        if ($savedId === null) { return false; }
        $saved = $this->saved->items[$savedId] ?? null;
        if ($saved === null || $saved->kind !== BrowserSavedItems::FAVORITE) { return false; }
        $spProfile = $this->spaces->items[$spaceId]->profileId ?? null;
        $savedProfile = $this->spaces->items[$saved->spaceId]->profileId ?? null;
        return !$this->isPrivate() && $spProfile === $savedProfile;
    }
    public function switchSpace(string $id): void
    {
        if ($this->isPrivate() || $this->closed || $this->window?->isDestroyed()) { return; }
        try {
            $this->spaces->get($id);
            if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
            $old = $this->tabs->active();
            if ($old !== null && $this->tabVisibleInSpace($old, $this->spaces->selection)) {
                $this->selectedBySpace[$this->spaces->selection] = $old['id'];
                if ($id === $this->spaces->selection) { return; }
            }
            $this->spaces->select($id);
            $next = $this->selectedBySpace[$id] ?? '';
            if (!isset($this->tabs->items[$next]) || !$this->tabVisibleInSpace($this->tabs->items[$next], $id)) {
                $live = array_values(array_filter($this->tabs->items, static fn(array $row) => $row['spaceId'] === $id));
                $next = (array_last($live))['id'] ?? '';
            }
            $this->tabs->selection = $next;
            $this->addressFocused = false;
            $this->draftNewTab = false;
            $this->selectedTabIds = [];
            $this->tabSwitcher = null;
            $this->siteSettingsVisible = false;
            $this->dismissPeek();
            if (!$this->isSplit()) { $this->splitLeftId = $this->splitRightId = null; }
            $this->selectionChanged();
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    /** Native menu complements the Arc-style sidebar space switcher. */
    public function spaceMenu(): array
    {
        if ($this->isPrivate()) { return [new MenuItem('Private window — temporary space', disabled: true)]; }
        $items = [
            new MenuItem('Next Space', $this->profileAction(fn() => $this->switchAdjacentSpace(1)), 'CmdOrCtrl+Alt+Right', disabled: count($this->spaces->items) <= 1),
            new MenuItem('Previous Space', $this->profileAction(fn() => $this->switchAdjacentSpace(-1)), 'CmdOrCtrl+Alt+Left', disabled: count($this->spaces->items) <= 1),
            MenuItem::separator(),
        ];
        $idx = 0;
        foreach ($this->spaces->items as $id => $row) {
            ++$idx;
            $items[] = new MenuItem($row->name, $this->profileAction(fn() => $this->switchSpace($id)),
                $idx <= 9 ? 'Ctrl+' . $idx : null, type: MenuItem::RADIO, checked: $this->spaces->selection === $id);
        }
        $new = [new MenuItem('Use Default Profile', $this->profileAction(fn() => $this->createSpace(null)))];
        foreach ($this->profiles->items as $id => $row) { $new[] = new MenuItem('Use ' . $row->name, $this->profileAction(fn() => $this->createSpace($id))); }
        $items[] = MenuItem::separator();
        $items[] = new MenuItem('New Space…', submenu: $new);
        $items[] = new MenuItem('Rename Current Space…', $this->profileAction($this->renameCurrentSpace(...)));
        $icons = []; $selected = $this->spaces->selection;
        foreach (BrowserSpaces::ICONS as $symbol => $name) {
            $icons[] = new MenuItem($name, $this->profileAction(fn() => $this->setSpaceIcon($selected, $symbol)), type: MenuItem::RADIO, checked: $this->spaceIcon() === $symbol);
        }
        $items[] = new MenuItem('Space Icon', submenu: $icons);
        $items[] = new MenuItem('Delete Current Space…', $this->profileAction($this->deleteCurrentSpace(...)), disabled: count($this->spaces->items) <= 1);
        return $items;
    }

    public function createSpace(?string $profileId): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || Profile::resetPending()) { return; }
        $name = Dialog::prompt($this->window, 'New Space', '', 'Website sign-ins are shared with profile ' . $this->profiles->name($profileId) . '.');
        if ($name === null || $this->window === null || $this->window->isDestroyed() || Profile::resetPending()) { return; }
        try { $this->switchSpace($this->spaces->create($name, $profileId)); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function renameCurrentSpace(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed()) { return; }
        $id = $this->spaces->selection;
        $name = Dialog::prompt($this->window, 'Rename Space', $this->spaceName());
        if ($name === null || $this->window === null || $this->window->isDestroyed()) { return; }
        try { $this->spaces->rename($id, $name); } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    public function deleteCurrentSpace(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || count($this->spaces->items) <= 1) { return; }
        $id = $this->spaces->selection;
        $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'warning', title: 'Delete Space?', message: 'Delete ' . $this->spaceName() . '?',
            detail: 'Its open tabs will close and its favorites and pinned items will be removed. The associated browser profile and website data are kept.', buttons: ['Delete Space', 'Cancel'], defaultButton: 1, cancelButton: 1, destructiveButtons: [0]));
        if ($choice->button !== 0 || $this->window === null || $this->window->isDestroyed() || $this->spaces->selection !== $id) { return; }
        try { $this->removeConfirmedSpace($id); } catch (Throwable $e) { $this->report($e->getMessage()); }
    }
    /** Confirmed space removal never deletes its shared profile. */
    public function removeConfirmedSpace(string $id): void
    {
        if ($this->closed || $this->isPrivate() || count($this->spaces->items) <= 1) { throw new \RuntimeException('Keep at least one regular space.'); }
        $this->spaces->get($id);
        $wasActive = $this->spaces->selection === $id;
        $ids = array_keys(array_filter($this->tabs->items, static fn(array $tab) => $tab['spaceId'] === $id));
        foreach ($ids as $tab) { if (!$this->mayCloseDownloads($tab)) { throw new \RuntimeException('Finish or cancel the space downloads first.'); } }
        foreach ($ids as $tab) { $this->closeTab($tab); }
        if (array_any($this->tabs->items, static fn(array $tab) => $tab['spaceId'] === $id)) { throw new \RuntimeException('Space tabs have not closed.'); }
        foreach ($this->saved->items as $savedId => $saved) { if ($saved->spaceId === $id) { unset($this->savedImages[$savedId]); } }
        $this->spaces->remove($id); $this->saved->reload(); unset($this->selectedBySpace[$id]);
        if ($wasActive) { $this->switchSpace($this->spaces->selection); }
    }

    public function createProfile(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || Profile::resetPending()) { return; }
        $name = Dialog::prompt($this->window, 'New Profile', '', 'Give this independent website login context a name.');
        if ($name === null || $this->window->isDestroyed()) { return; }
        try { $this->switchProfile($this->profiles->create($name)); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    public function renameCurrentProfile(): void
    {
        $id = $this->activeProfile();
        if ($this->isPrivate() || $id === null || $this->window === null || $this->window->isDestroyed()) { return; }
        $name = Dialog::prompt($this->window, 'Rename Profile', $this->profiles->name($id));
        if ($name === null || $this->window->isDestroyed()) { return; }
        try { $this->profiles->rename($id, $name); }
        catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    private function chooseDownload(string $tab, DownloadEvent $event): void
    {
        if ($this->window === null || $this->window->isDestroyed() || !isset($this->views[$tab])) { $event->preventDefault(); return; }
        $path = Dialog::save(new SaveDialogOptions(parent: $this->window, title: 'Save Download',
            defaultPath: rtrim(App::path(PathName::Downloads), '/') . '/' . $this->suggestedDownloadName($event->suggestedName, $tab)));
        if ($path === '') { $event->preventDefault(); }
        else { $event->path = $path; }
    }

    public function showDownloads(): void { $this->downloads->visible = true; }

    /** Only paths returned by the actual system picker leave the app. */
    private function fileSelectionRequested(string $id, FileSelectionRequest $request): array
    {
        $view = $this->views[$id] ?? null;
        $origin = FaviconCache::origin($request->origin);
        if ($this->filePrompt || $this->authPrompt || $this->permissionPrompt || $this->window === null || $this->window->isDestroyed()
            || !$this->window->isVisible() || !$this->window->isFocused() || $this->tabs->selection !== $id || $view === null || $view->isDestroyed()
            || $origin === null || FaviconCache::origin($view->page()->url()) !== $origin) { return []; }
        $this->filePrompt = true;
        try {
            $filters = $request->extensions === [] ? [] : [new FileFilter('Website file types', $request->extensions)];
            $paths = Dialog::open(new OpenDialogOptions(parent: $this->window, title: 'Choose Files to Upload', buttonLabel: 'Choose',
                message: 'Files you select will be shared with ' . $origin . '.', filters: $filters, multiple: $request->multiple, createDirectories: false));
            if ($this->window === null || $this->window->isDestroyed() || $this->tabs->selection !== $id || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed() || FaviconCache::origin($view->page()->url()) !== $origin) { return []; }
            return $paths;
        } finally { $this->filePrompt = false; }
    }

    private function authRequested(string $id, AuthRequest $request): AuthResponse
    {
        $view = $this->views[$id] ?? null;
        if ($this->authPrompt || $this->filePrompt || $this->permissionPrompt || $request->isProxy || !in_array($request->scheme, ['basic', 'digest'], true) || $request->origin === ''
            || $this->window === null || $this->window->isDestroyed() || !$this->window->isVisible() || !$this->window->isFocused()
            || $this->tabs->selection !== $id || $view === null || $view->isDestroyed()) { return new AuthResponse(); }
        $this->authPrompt = true;
        try {
            $detail = 'Sign in to ' . $request->origin . ' (' . ucfirst($request->scheme) . ').';
            if ($request->realm !== '') { $detail .= "\nServer realm: " . $request->realm; }
            $detail .= "\nOnly enter credentials for the site you expect. AGC Browser does not save them.";
            $answer = Dialog::login($this->window, 'Website Sign In', $detail, 'Username', 'Password');
            if ($answer === null || $this->window === null || $this->window->isDestroyed() || $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view || $view->isDestroyed()) { return new AuthResponse(); }
            return new AuthResponse($answer[0], $answer[1]);
        } finally { $this->authPrompt = false; }
    }

    private const PERMISSION_LABELS = [PermissionRequest::CAMERA => 'Camera', PermissionRequest::MICROPHONE => 'Microphone',
        PermissionRequest::GEOLOCATION => 'Location', PermissionRequest::NOTIFICATIONS => 'Notifications'];

    private function permissionRequested(string $id, PermissionRequest $request): PermissionDecision
    {
        $view = $this->views[$id] ?? null;
        $origin = FaviconCache::origin($request->origin);
        if ($this->permissionPrompt || $this->filePrompt || $this->authPrompt || $this->window === null || $this->window->isDestroyed() || !$this->window->isVisible() || !$this->window->isFocused()
            || $this->tabs->selection !== $id || $view === null || $view->isDestroyed() || $origin === null || FaviconCache::origin($view->page()->url()) !== $origin) {
            return PermissionDecision::Dismiss; // hidden/stale sites never prompt
        }
        $labels = [];
        foreach ($request->permissions as $kind) {
            if (!isset(self::PERMISSION_LABELS[$kind])) { return PermissionDecision::Deny; }
            $labels[] = self::PERMISSION_LABELS[$kind];
        }
        $this->permissionPrompt = true;
        try {
            $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'question', title: 'Website Permission',
                message: $origin . ' wants to use ' . implode(' and ', $labels) . '.',
                detail: 'Only allow if you trust this site. Chromium may remember your choice ' . ($this->isPrivate() ? 'until this private window closes.' : 'in this browser profile.') . ' macOS may also require system authorization.',
                buttons: ['Allow', 'Block', 'Cancel'], defaultButton: 2, cancelButton: 2));
            if ($this->window === null || $this->window->isDestroyed() || $this->tabs->selection !== $id || ($this->views[$id] ?? null) !== $view || $view->isDestroyed()
                || FaviconCache::origin($view->page()->url()) !== $origin) { return PermissionDecision::Dismiss; }
            return match ($choice->button) { 0 => PermissionDecision::Allow, 1 => PermissionDecision::Deny, default => PermissionDecision::Dismiss };
        } finally { $this->permissionPrompt = false; }
    }

    public function showSitePermissions(): void
    {
        if ($this->window === null || $this->window->isDestroyed() || $this->permissionPrompt) { return; }
        $id = $this->tabs->selection; $view = $this->views[$id] ?? null;
        $url = $view === null || $view->isDestroyed() ? '' : $view->page()->url();
        $origin = FaviconCache::origin($url);
        if ($origin === null || $view->page()->isLoading()) { $this->report('Open a loaded website to inspect its permissions.'); return; }
        try {
            $lines = [];
            foreach ($view->page()->sitePermissions($url) as $kind => $state) { $lines[] = self::PERMISSION_LABELS[$kind] . ': ' . ucfirst($state->value); }
            $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'info', title: 'Site Permissions', message: $origin,
                detail: implode("\n", $lines) . "\n\nThese are Chromium site settings; macOS and embedding rules may still deny access. Reset removes remembered choices, not active captures. Close related tabs to stop existing access.",
                buttons: ['Reset Permissions', 'Done'], defaultButton: 1, cancelButton: 1));
            if ($choice->button !== 0 || $this->window === null || $this->window->isDestroyed() || $this->tabs->selection !== $id || ($this->views[$id] ?? null) !== $view || $view->isDestroyed()) { return; }
            $this->resetConfirmedSitePermissions($id, $url);
            Dialog::message(new MessageOptions(parent: $this->window, title: 'Site Permissions Reset', message: 'Remembered site permissions were reset.', detail: 'Close related tabs to stop any already active capture.'));
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    /** The confirmed current-tab boundary, also exercised by the packaged
     * permission fixture; native code checks the exact origin again. */
    public function resetConfirmedSitePermissions(string $id, string $url): void
    {
        $view = $this->views[$id] ?? null;
        if ($this->window === null || $this->window->isDestroyed() || $this->tabs->selection !== $id || $view === null || $view->isDestroyed() || $view->page()->isLoading()) {
            throw new \RuntimeException('The selected site changed; confirm again.');
        }
        $view->page()->resetSitePermissions($url);
        Logger::info('Browser site permissions reset acknowledged', 'browser');
    }

    public function clearCurrentSiteData(): void
    {
        if ($this->clearingSiteData || $this->window === null || $this->window->isDestroyed()) { return; }
        $id = $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        $url = $view === null || $view->isDestroyed() ? '' : $view->page()->url();
        $origin = FaviconCache::origin($url);
        if ($origin === null || $view->page()->isLoading()) {
            $this->report('Open a loaded HTTP(S) website before clearing its data.'); return;
        }
        if (!$this->mayCloseDownloads($id)) { return; }
        $this->clearingSiteData = true;
        try {
            $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'warning', title: 'Clear Current Site Data?',
                message: 'Remove stored data for ' . $origin . '?',
                detail: 'Cookies and website storage may be removed, including sign-in state. Cookies shared with related sites may also be affected. This is not a full browsing-data or HTTP cache reset. Open pages can create new data again; close other tabs for this site first.',
                buttons: ['Clear Site Data', 'Cancel'], defaultButton: 1, cancelButton: 1, destructiveButtons: [0]));
            if ($choice->button !== 0) { $this->clearingSiteData = false; return; }
            if ($this->tabs->selection !== $id || ($this->views[$id] ?? null) !== $view || $view->isDestroyed() || $view->page()->isLoading() || !$this->mayCloseDownloads($id)) {
                throw new \RuntimeException('The selected site changed; confirm again.');
            }
            $weak = \WeakReference::create($this);
            $view->page()->clearSiteData($url, static function (bool $ok) use ($weak, $origin): void {
                $self = $weak->get();
                if ($self === null) { return; }
                $self->clearingSiteData = false;
                if (!$ok) { $self->report('Site data clearing was not confirmed.'); return; }
                Logger::info('Browser site data clear acknowledged', 'browser');
                App::go(static function () use ($weak, $origin): void {
                    $state = $weak->get();
                    if ($state?->window === null || $state->window->isDestroyed()) { return; }
                    Dialog::message(new MessageOptions(parent: $state->window, title: 'Site Data Cleared', message: 'Chromium completed the stored-data clear for ' . $origin . '.',
                        detail: 'Open pages may create new data. Close and reopen the site to start a new visit.'));
                });
            });
        } catch (Throwable $e) { $this->clearingSiteData = false; $this->report($e->getMessage()); }
    }

    public function confirmNamedProfileAction(string $id, bool $delete): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || Profile::resetPending() || $this->clearingSiteData || !$this->mayCloseDownloads()) { return; }
        try {
            $name = $this->profiles->name($id);
            if ($delete && $this->spaces->referencesProfile($id)) { throw new \RuntimeException('Delete the spaces using this profile before deleting its login data and identity.'); }
            $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'warning',
                title: $delete ? 'Delete Profile and Quit?' : 'Reset Profile Data and Quit?',
                message: ($delete ? 'Delete profile ' : 'Reset all data in profile ') . $name . '?',
                detail: 'All tabs will close while Chromium shuts down. Only this named profile’s engine data is removed; Default, other profiles, downloaded files and application settings are kept. ' . ($delete ? 'The name is removed only after disk cleanup succeeds.' : 'The name and ID are kept; its website data will start empty.') . ' Reopen AGC Browser to see the result. This cannot be undone.',
                buttons: [$delete ? 'Delete and Quit' : 'Reset and Quit', 'Cancel'], defaultButton: 1, cancelButton: 1, destructiveButtons: [0]));
            if ($choice->button !== 0 || $this->window->isDestroyed()) { return; }
            $this->requestNamedProfileAction($id, $delete);
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    /** After explicit confirmation (also used by the isolated lifecycle smoke). */
    public function requestNamedProfileAction(string $id, bool $delete): void
    {
        $this->profiles->name($id);
        if ($delete && $this->spaces->referencesProfile($id)) { throw new \RuntimeException('A space still uses this profile.'); }
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || Profile::resetPending() || $this->clearingSiteData || !$this->mayCloseDownloads()) {
            throw new \RuntimeException('Profile action is not available while the browser is busy.');
        }
        if ($delete) { Profile::deleteNamedOnQuit($id); } else { Profile::resetNamedOnQuit($id); }
        App::menu()?->itemById('profile-reset-cancel')?->setEnabled(true);
        App::quit();
    }

    /** Save the app catalog first, then acknowledge the native disk result. */
    public function consumeNamedProfileResetResult(): ?NamedProfileResetResult
    {
        if ($this->isPrivate()) { throw new \LogicException('Private window cannot acknowledge persistent catalog changes'); }
        $result = Profile::namedResetResult();
        if ($result === null) { return null; }
        $this->profiles->applyNamedResetResult($result);
        Profile::ackNamedResetResult($result->token);
        return $result;
    }

    public function resetProfileAndQuit(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed() || Profile::resetPending() || $this->clearingSiteData || !$this->mayCloseDownloads()) { return; }
        $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'warning', title: 'Reset All Browser Profiles and Quit?',
            message: 'Delete Chromium data in Default and every named profile?',
            detail: 'This removes website sign-ins, cookies, website storage, cache, browser-engine settings and other data held in all profiles. All tabs will close. Profile names are kept, but their website data will start empty. Downloaded files, AGC Browser settings, crash reports and the system Safe Storage key outside the profile are kept. The reset runs only after a normal quit. If quit is delayed, Privacy > Cancel Pending Profile Reset cancels the request. Reopen the app to see the result. This cannot be undone.',
            buttons: ['Reset and Quit', 'Cancel'], defaultButton: 1, cancelButton: 1, destructiveButtons: [0]));
        if ($choice->button !== 0 || $this->window->isDestroyed() || $this->clearingSiteData || !$this->mayCloseDownloads()) { return; }
        try {
            Profile::resetOnQuit();
            App::menu()?->itemById('profile-reset-cancel')?->setEnabled(true);
            App::quit();
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    public function cancelProfileReset(): void
    {
        try {
            Profile::cancelResetOnQuit();
            App::menu()?->itemById('profile-reset-cancel')?->setEnabled(false);
            Logger::info('Browser pending profile reset canceled', 'browser');
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    public function showProfileResetResult(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed()) { return; }
        try {
            $named = Profile::namedResetResult();
            $name = $named === null ? '' : ($this->profiles->items[$named->id]->name ?? 'Profile');
            $named = $this->consumeNamedProfileResetResult();
            $result = Profile::takeResetResult();
        } catch (Throwable $e) { $this->report('Could not apply the previous profile reset result; reopen to retry.'); return; }
        if ($named !== null) {
            Dialog::message(new MessageOptions(parent: $this->window, type: $named->completed ? 'info' : 'warning',
                title: $named->completed ? ($named->deleteIdentity ? 'Profile Deleted' : 'Profile Data Reset') : 'Profile Cleanup Incomplete',
                message: $named->completed ? ($name . ($named->deleteIdentity ? ' was deleted.' : ' has fresh website storage.')) : 'Cleanup for ' . $name . ' was not completed; the profile name was kept.',
                detail: $named->completed ? 'Other profiles and application settings were kept.' : 'Close other running copies and retry this profile’s reset or deletion.'));
        }
        if ($result === null || $this->window === null || $this->window->isDestroyed()) { return; }
        Dialog::message(new MessageOptions(parent: $this->window, type: $result ? 'info' : 'warning',
            title: $result ? 'Browser Profiles Reset' : 'Browser Profile Reset Incomplete',
            message: $result ? 'The previous Chromium profile data was removed. This launch uses fresh profile storage.' : 'The previous profile reset was not completed; old data may remain.',
            detail: $result ? 'Browser settings, downloaded files, crash reports and the system Safe Storage key outside the profile were kept.' : 'Close any other running copies, then try Reset All Browser Profiles and Quit again.'));
    }

    public function shareCrashReport(): void
    {
        if (!CrashReporter::canShare()) {
            Dialog::message(new MessageOptions(parent: $this->window, title: 'Crash Report', message: 'No local crash report is available to share.'));
            return;
        }
        $choice = Dialog::message(new MessageOptions(parent: $this->window, type: 'question', title: 'Share Crash Report?',
            message: 'Upload one sanitized crash report to the developer server?',
            detail: 'The report contains app and engine versions, OS architecture and code stack symbols. No browsing history, cookies, passwords, logs or file paths. Anyone with the generated link can view the report until it expires.',
            buttons: ['Share Report', 'Cancel'], defaultButton: 1, cancelButton: 1));
        if ($choice->button !== 0) { return; }
        $link = CrashReporter::shareLatest();
        if ($link === null) {
            Dialog::message(new MessageOptions(parent: $this->window, type: 'warning', title: 'Crash Report', message: 'Could not share the report. It remains on this Mac; try again later.'));
            return;
        }
        $message = 'The report link was copied. Send it to the developer.';
        try { Clipboard::writeText($link); }
        catch (Throwable $e) { $message = 'Report shared. Copy the link below and send it to the developer.'; }
        Dialog::message(new MessageOptions(parent: $this->window, title: 'Crash Report Shared', message: $message, detail: $link));
    }

    /** This preview keeps downloads with their source page; do not tear it down while active. */
    public function mayCloseDownloads(?string $tab = null): bool
    {
        if ($this->downloads->active($tab) === 0) { return true; }
        foreach ($this->downloads->items as $row) {
            if ($row['status'] === DownloadStatus::AwaitingDestination) { return false; } // the save panel is already visible
        }
        $this->showDownloads();
        Logger::warn('Browser close deferred until downloads finish or are canceled', 'browser');
        return false;
    }

    public function downloadControl(int $id, string $action): void
    {
        $row = $this->downloads->items[$id] ?? null;
        if ($row === null || !$row['status']->active()) { return; }
        $view = $this->views[$row['tab']] ?? null;
        if ($view === null || $view->isDestroyed()) { return; }
        try {
            $page = $view->page();
            $ok = match ($action) { 'cancel' => $page->cancelDownload($id), 'pause' => $page->pauseDownload($id), 'resume' => $page->resumeDownload($id) };
            if (!$ok) { Logger::warn('Browser download control not available yet', 'browser'); }
        } catch (Throwable $e) { Logger::warn('Browser download control failed', 'browser'); }
    }

    public function revealDownload(int $id): void
    {
        $row = $this->downloads->items[$id] ?? null;
        if ($row !== null && $row['status'] === DownloadStatus::Completed && $row['quarantined'] && is_file($row['path'])) {
            Shell::showItemInFolder($row['path']); // explicit reveal, never open/execute
        }
    }

    public function selectionChanged(): void
    {
        if (str_starts_with($this->tabs->selection, 'folder:')) {
            $id = substr($this->tabs->selection, 7);
            $this->tabs->selection = $this->selectedBySpace[$this->spaces->selection] ?? '';
            $this->toggleFolder($id);
            return;
        }
        if (str_starts_with($this->tabs->selection, 'saved:')) {
            $id = substr($this->tabs->selection, 6); $this->tabs->selection = ''; $this->openSaved($id); return;
        }
        $tab = $this->tabs->active();
        if ($tab !== null) {
            if ($this->tabVisibleInSpace($tab, $this->spaces->selection)) {
                $prevActive = $this->recentTabIds[0] ?? null;
                if ($this->autoPiP && $prevActive !== null && $prevActive !== $tab['id'] && $this->pipTabId === null) {
                    $prevRow = $this->tabs->items[$prevActive] ?? null;
                    if ($prevRow !== null && ($prevRow['audible'] ?? false) && BrowserTidy::allowsAutoPiP((string)($prevRow['pendingUrl'] ?? $prevRow['url']))) {
                        $this->pipTabId = $prevActive;
                        $this->pipMode = 'docked';
                    }
                }
                $this->selectedBySpace[$this->spaces->selection] = $tab['id'];
                $this->touchTab($tab['id']);
                $this->recordRecentTab($tab['id']);
            }
            else { $this->tabs->selection = ''; } // never show a tab from another space
        }
        $this->draftNewTab = false;
        $this->activeNoteId = null;
        $this->address = $this->tabs->displayAddress();
        $this->syncLoadingBar((bool)($this->tabs->active()['loading'] ?? false));
        $this->updateFindMenu(); $this->updateSavedMenu(); $this->updateClosedMenu();
        $this->ensureActiveLoaded();
        $this->persistSession();
        if ($this->find->visible && $this->find->tab !== $this->tabs->selection) {
            App::later($this->findTabChanged(...));
        }
    }

    public function showFind(): void
    {
        if ($this->activeView() === null || !($this->tabs->active()['showWeb'] ?? false)) { return; }
        if (!$this->find->visible) { $this->find->visible = true; $this->find->tab = $this->tabs->selection; }
        $this->addressFocused = false;
        $this->find->focused = true;
        $this->updateFindMenu();
    }

    public function closeFind(bool $returnFocus = true): void
    {
        if (!$this->find->visible) { return; }
        $this->stopFindPage($this->find->tab);
        $this->find->close();
        $this->updateFindMenu();
        if ($returnFocus) { $this->activeView()?->focus(); }
    }

    private function stopFindPage(string $id): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) { return; }
        try { $view->page()->stopFindInPage(); }
        catch (Throwable $e) { Logger::warn('Browser could not clear page find', 'browser'); }
    }

    private function findTabChanged(): void
    {
        if (!$this->find->visible || $this->find->tab === $this->tabs->selection) { return; }
        $this->stopFindPage($this->find->tab);
        $this->find->invalidate();
        $this->find->tab = $this->tabs->selection;
        if ($this->activeView() === null || !($this->tabs->active()['showWeb'] ?? false)) { $this->closeFind(false); return; }
        $this->searchFind();
    }

    public function searchFind(bool $next = false, bool $backward = false): void
    {
        if (!$this->find->visible) { return; }
        if ($this->find->tab !== $this->tabs->selection) { $this->findTabChanged(); return; }
        $view = $this->activeView();
        if ($view === null) { $this->closeFind(false); return; }
        if ($this->find->query === '') {
            $this->stopFindPage($this->find->tab);
            $this->find->invalidate();
            $this->updateFindMenu();
            return;
        }
        if ($next && !$this->find->canAdvance()) { return; }
        $id = $this->find->tab;
        $token = $this->find->begin($id, $next);
        $this->updateFindMenu();
        $weak = WeakReference::create($this);
        try {
            $view->page()->findInPageAsync($this->find->query, static function (FindResult $result) use ($weak, $id, $token): void {
                $state = $weak->get();
                if ($state !== null && $state->tabs->selection === $id && $state->find->accept($id, $token, $result)) {
                    $state->updateFindMenu();
                }
            }, new FindOptions(matchCase: $this->find->matchCase, backward: $backward, findNext: $next));
        } catch (Throwable $e) {
            $this->find->invalidate();
            $this->updateFindMenu();
            Logger::warn('Browser page find failed', 'browser');
        }
    }

    public function updateFindMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== $this->window) { return; }
        $menu = App::menu();
        if ($menu === null) { return; }
        $canAdvance = $this->find->tab === $this->tabs->selection && $this->find->canAdvance();
        foreach (['find-open' => $this->activeView() !== null && ($this->tabs->active()['showWeb'] ?? false),
            'find-close' => $this->find->visible, 'find-next' => $canAdvance, 'find-previous' => $canAdvance] as $id => $enabled) {
            $item = $menu->itemById($id);
            if ($item !== null && $item->isEnabled() !== $enabled) { $item->setEnabled($enabled); }
        }
    }

    /** Native events must not replace text the user is editing. */
    private function syncAddress(string $id): void
    {
        if ($this->tabs->selection === $id && !$this->addressFocused) { $this->selectionChanged(); }
    }

    /** Compact browser chrome shows the authority and path separately;
     * full URL remains the editing value. Non-default ports are identity. */
    public function addressDisplay(): array
    {
        $url = $this->tabs->displayAddress();
        $parts = parse_url($url);
        if ($url === '' || !is_array($parts) || ($parts['host'] ?? '') === '') { return ['host' => $url, 'path' => '', 'insecure' => false]; }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host']; $port = $parts['port'] ?? null;
        if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) { $host .= ':' . $port; }
        $path = $parts['path'] ?? '';
        return ['host' => $host, 'path' => $path === '/' ? '' : $path, 'insecure' => $scheme === 'http'];
    }

    public function focusAddress(): void
    {
        if (!$this->addressFocused || $this->addressPalette) { $this->beginAddress(false, false); }
    }

    /** Nook's Open Command Bar (Cmd+L), separate from the clicked URL bar. */
    public function openCommandBar(): void { $this->beginAddress($this->tabs->selection === '', true); }

    private function beginAddress(bool $new, bool $palette, ?string $folderId = null): void
    {
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->draftNewTab = $new; $this->addressPalette = $palette; $this->draftFolderId = $new ? $folderId : null;
        ++$this->draftGeneration;
        $this->address = $this->addressPrefill = $new ? '' : $this->tabs->displayAddress();
        $this->addressChoice = $this->addressHoverChoice = null;
        $this->find->focused = false; $this->addressFocused = true;
    }

    public function addressFieldId(): string { return 'address-' . $this->draftGeneration; }
    public function addressFocusChanged(): void
    {
        if (!$this->addressFocused) { $this->dismissAddress(); }
    }

    public function dismissAddress(): void
    {
        $this->addressFocused = false; $this->draftNewTab = false; $this->addressPalette = false; $this->draftFolderId = null;
        $this->addressChoice = $this->addressHoverChoice = null; $this->address = $this->tabs->displayAddress();
    }

    /** Local suggestions only: this window's live tabs in the active Profile.
     * A draft is never sent to a suggestion service or another profile. */
    public function addressSuggestions(): array
    {
        $typed = trim($this->address);
        $initial = $typed === '' || (!$this->addressPalette && $this->address === $this->addressPrefill);
        $rows = []; $lead = null;
        if (!$initial) {
            $rows[] = ['id' => 'typed', 'title' => $typed, 'detail' => 'Open or Search', 'host' => '', 'symbol' => NavigationInput::isAddress($typed) ? 'link' : 'magnifyingglass', 'favicon' => null];
        }
        $seenUrls = [];
        foreach (array_reverse($this->tabs->items, true) as $id => $tab) {
            if ($tab['profileId'] !== $this->activeProfile() || (!$this->draftNewTab && $id === $this->tabs->selection)
                || (!$this->addressPalette && $tab['spaceId'] !== $this->spaces->selection)) { continue; }
            $url = $tab['pendingUrl'] ?? $tab['url'];
            if ($url === 'about:blank' || (!$initial && mb_stripos($tab['title'] . ' ' . $url, $typed) === false)) { continue; }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $seenUrls[$url] = true;
            $row = ['id' => $id, 'title' => $tab['title'], 'detail' => $tab['spaceId'] === $this->spaces->selection ? 'Switch to Tab' : $this->spaces->get($tab['spaceId'])->name,
                'host' => $host, 'symbol' => 'globe', 'favicon' => $tab['favicon']];
            // For a new tab the command bar prioritizes an existing prefix
            // match. Editing an existing URL must instead prioritize typed input.
            if ($lead === null && $this->addressPalette && $this->draftNewTab && !$initial
                && (mb_stripos($tab['title'], $typed) === 0 || mb_stripos($host, $typed) === 0)) { $lead = $row; }
            elseif (count($rows) < ($this->addressPalette ? 5 : 6)) { $rows[] = $row; }
        }
        $limit = $this->addressPalette ? 5 : 6;
        if (!$initial && !$this->isPrivate() && count($rows) < $limit) {
            foreach ($this->history->search($this->activeProfile(), $typed, $limit) as $entry) {
                if (isset($seenUrls[$entry->url])) { continue; }
                $host = parse_url($entry->url, PHP_URL_HOST) ?: '';
                $rows[] = ['id' => 'history:' . $entry->entryId, 'title' => $entry->title, 'detail' => $host !== '' ? $host : $entry->url,
                    'host' => $host, 'symbol' => 'clock', 'favicon' => null];
                if (count($rows) >= $limit) { break; }
            }
        }
        if ($lead !== null) { array_unshift($rows, $lead); }
        return array_slice($rows, 0, $limit);
    }

    public function selectedAddressSuggestion(array $rows): ?string
    {
        $ids = array_column($rows, 'id');
        if (in_array($this->addressChoice, $ids, true)) { return $this->addressChoice; }
        return $this->addressPalette || ($this->address !== $this->addressPrefill && trim($this->address) !== '') ? ($ids[0] ?? null) : null;
    }

    public function moveAddressSuggestion(int $direction): void
    {
        $rows = $this->addressSuggestions();
        if ($rows === []) { return; }
        $index = array_search($this->selectedAddressSuggestion($rows), array_column($rows, 'id'), true);
        $this->addressChoice = $rows[max(0, min(count($rows) - 1, ($index === false ? -1 : $index) + $direction))]['id'];
    }

    public function chooseAddressSuggestion(?string $id = null): void
    {
        if (!$this->addressFocused) { return; }
        $id ??= $this->selectedAddressSuggestion($this->addressSuggestions());
        if ($id === null || $id === 'typed') { $this->navigate(); return; }
        if (str_starts_with($id, 'history:')) {
            $entry = $this->history->items[substr($id, 8)] ?? null;
            if ($entry === null || $this->isPrivate() || $entry->profileId !== $this->activeProfile()) { return; }
            $this->address = $entry->url;
            $this->navigate();
            return;
        }
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || $tab['profileId'] !== $this->activeProfile() || (!$this->addressPalette && $tab['spaceId'] !== $this->spaces->selection)) { return; }
        $this->dismissAddress();
        if ($tab['spaceId'] !== $this->spaces->selection) { $this->switchSpace($tab['spaceId']); }
        if ($tab['spaceId'] !== $this->spaces->selection) { return; }
        $this->tabs->selection = $id; $this->selectionChanged();
    }

    public function navigate(): void
    {
        $draft = $this->address; $id = $this->tabs->selection; $new = $this->draftNewTab || $id === '';
        App::go(function () use ($draft, $id, $new): void {
            try {
                $url = NavigationInput::resolve($draft, $this->searchEngine, $this->siteSearches());
                if ($new) {
                    if ($url !== 'about:blank') { $this->openTab($url); }
                    return;
                }
                $view = $this->navigateTab($id, $url);
                if ($view !== null && $this->tabs->selection === $id) {
                    $this->addressFocused = false; $this->syncAddress($id); $view->focus();
                }
            } catch (Throwable $e) { if ($this->tabs->selection === $id) { $this->report($e->getMessage()); } }
        });
    }

    public function back(): void { $this->navigateHistory('back'); }
    public function forward(): void { $this->navigateHistory('forward'); }
    public function reload(?string $id = null): void
    {
        $target = $id ?? $this->tabs->selection;
        if ($target !== '' && !isset($this->views[$target]) && ($this->tabs->items[$target]['url'] ?? 'about:blank') !== 'about:blank') {
            $this->ensureActiveLoaded();
            return;
        }
        $this->navigateHistory('reload', $id);
    }
    public function reloadIgnoringCache(): void { $this->navigateHistory('forceReload'); }

    public function stop(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        if ($view === null) {
            if ($this->tabs->items[$id]['loading'] ?? false) {
                $this->navigationRequests[$id] = ($this->navigationRequests[$id] ?? 0) + 1;
                $this->tabs->cancelNavigation($id); $this->syncFavicon($id); $this->syncAddress($id);
            }
            return;
        }
        try {
            $page = $view->page();
            $wasLoading = $page->isLoading();
            $before = $page->url();
            $page->stop();
            // Stop is never a navigation or a reload. Keep the committed
            // title/URL and the current WebView, including partial content.
            $this->tabs->cancelNavigation($id);
            $this->syncFavicon($id);
            $this->tabs->update($id, ['loading' => $page->isLoading()]);
            $this->syncAddress($id);
            Logger::debug('Browser stop: was loading ' . ($wasLoading ? 'yes' : 'no') . ', committed URL unchanged ' . ($before === $page->url() ? 'yes' : 'no'), 'browser');
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    public function zoom(int $direction): void
    {
        $tab = $this->tabs->active();
        if ($tab === null) { return; }
        $view = $this->activeView();
        $current = $tab['zoom'] ?? 1.0;
        if ($view !== null && !$view->isDestroyed()) {
            try { $current = $view->page()->zoomFactor(); } catch (Throwable) {}
        }
        $next = self::nextZoomPreset($current, $direction);
        $this->setSiteZoomFactor($next);
        Logger::debug(sprintf('Browser zoom command %d: %.1f%% -> %.1f%%', $direction, $current * 100, $next * 100), 'browser');
    }

    private function navigateHistory(string $action, ?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        if ($view === null) { return; }
        try {
            $page = $view->page();
            if ($action === 'back') {
                if (!$page->canGoBack()) { return; }
                $page->goBack();
            } elseif ($action === 'forward') {
                if (!$page->canGoForward()) { return; }
                $page->goForward();
            } elseif ($action === 'forceReload') { $page->reloadIgnoringCache(); }
            else { $page->reload(); }
            $this->tabs->update($id, ['loading' => $page->url() !== 'about:blank']);
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    public function closeTab(string $id): void
    {
        if (!isset($this->tabs->items[$id]) || !$this->mayCloseDownloads($id)) { return; }
        try {
            $closing = $this->tabs->items[$id];
            $wasSelected = $this->tabs->selection === $id;
            ($this->views[$id] ?? null)?->destroy();
            unset($this->views[$id], $this->iconRequests[$id], $this->navigationRequests[$id], $this->tabLastActive[$id], $this->selectedTabIds[$id]);
            $this->recentTabIds = array_values(array_filter($this->recentTabIds, static fn(string $x) => $x !== $id));
            if ($this->splitLeftId === $id || $this->splitRightId === $id) {
                $survivor = $this->splitLeftId === $id ? $this->splitRightId : $this->splitLeftId;
                $this->splitLeftId = $this->splitRightId = null;
                if ($wasSelected && $survivor !== null && isset($this->tabs->items[$survivor])) {
                    $this->tabs->selection = $survivor;
                }
            }
            if ($this->pipTabId === $id) { $this->pipTabId = null; }
            unset($this->translatedOriginals[$id]);
            $this->tabs->remove($id);
            $closedUrl = $closing['pendingUrl'] ?? $closing['url'];
            if ($closing['savedId'] === null && $closedUrl !== 'about:blank') {
                $this->closedTabs[] = ['spaceId' => $closing['spaceId'], 'url' => $closedUrl, 'title' => $closing['title']];
                if (count($this->closedTabs) > 50) { array_shift($this->closedTabs); }
                $this->updateClosedMenu();
                if (!$this->isPrivate()) {
                    try { $this->archive->record($closing['profileId'], $closing['spaceId'], $closedUrl, $closing['title']); }
                    catch (Throwable) {}
                }
            }
            if ($wasSelected) { $this->selectionChanged(); } else { $this->persistSession(); }
        } catch (Throwable $e) { $this->report($e->getMessage()); }
    }

    private function titled(string $id, string $title): void
    {
        $this->tabs->titleChanged($id, $title);
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab !== null && !$this->isPrivate() && $tab['url'] !== 'about:blank') {
            $this->history->updateTitle($tab['profileId'], $tab['url'], $title);
        }
        if (($tab['savedId'] ?? null) === null) { $this->persistSession(); }
    }

    private function navigated(string $id, string $url): void
    {
        $this->tabs->commit($id, $url);
        $this->syncFavicon($id);
        if ($url !== 'about:blank') { $this->applySavedZoom($id, $url); }
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab !== null && !$this->isPrivate() && $url !== 'about:blank') {
            $this->history->recordVisit($tab['profileId'], $url, $tab['titleIsFallback'] ? '' : $tab['title']);
        }
        if (($tab['savedId'] ?? null) === null) { $this->persistSession(); }
        if ($this->find->visible && $this->find->tab === $id) {
            $this->find->invalidate();
            $this->updateFindMenu();
        }
        Logger::debug("Browser $id document committed (" . ($url === 'about:blank' ? 'blank' : 'web') . ')', 'browser');
        $this->syncAddress($id);
    }

    private function addressChanged(string $id, string $url): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) { return; }
        $page = $view->page();
        $this->tabs->addressChanged($id, $url);
        $this->syncFavicon($id);
        $this->tabs->update($id, ['back' => $page->canGoBack(), 'forward' => $page->canGoForward()]);
        $this->syncAddress($id);
        Logger::debug("Browser $id main-frame address changed", 'browser');
    }

    private function loading(string $id, bool $loading, bool $back, bool $forward): void
    {
        $this->tabs->update($id, ['loading' => $loading, 'back' => $back, 'forward' => $forward]);
        if ($this->tabs->selection === $id) { $this->syncLoadingBar($loading); }
        Logger::debug("Browser $id loading " . ($loading ? 'started' : 'ended'), 'browser');
    }

    private function finished(string $id): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) { return; }
        $page = $view->page();
        // Only a commit changes the document used by the view. In particular,
        // a canceled load may still deliver a finish callback.
        $this->tabs->update($id, ['loading' => $page->isLoading(), 'back' => $page->canGoBack(), 'forward' => $page->canGoForward(), 'zoom' => $page->zoomFactor()]);
        Logger::debug("Browser $id main frame finished", 'browser');
        $this->syncAddress($id);
        $this->applyBoostsToTab($id);
        $this->applyCosmeticBlockerToTab($id);
        if ($this->find->visible && $this->find->tab === $id && $this->tabs->selection === $id && $this->find->query !== '') {
            $this->searchFind();
        }
    }

    private function failed(string $id, LoadError $e): void
    {
        $page = ($this->views[$id] ?? null)?->page();
        $loading = $page?->isLoading() ?? false;
        // An older aborted request can arrive while its replacement is loading.
        if (!$loading || $e->getCode() !== -3 || ($this->tabs->items[$id]['pendingUrl'] ?? null) === $e->url) {
            $this->tabs->cancelNavigation($id);
            $this->syncFavicon($id);
        }
        $this->tabs->update($id, ['loading' => $loading]);
        if ($this->tabs->selection === $id) { $this->syncLoadingBar($loading); }
        $this->syncAddress($id);
        if ($e->getCode() === -3) { return; } // canceled navigation: retain the committed page
        $failedUrl = $e->url !== '' ? $e->url : ($this->tabs->items[$id]['pendingUrl'] ?? $this->tabs->items[$id]['url'] ?? '');
        $classified = BrowserTabs::classifyLoadError($e->getCode(), $failedUrl, $e->description);
        $this->tabs->update($id, ['loadError' => $classified]);
        Logger::warn('Browser page load failed', 'browser');
    }

    /** Native Window::closed follows CEF page acknowledgements. Discard
     * private state regardless of any callbacks still holding this object. */
    public function windowClosed(): void
    {
        if ($this->themeEditorVisible) { $this->closeThemeEditor(); }
        $this->finishSidebarResize();
        $this->persistSession();
        $this->closed = true;
        $this->window = null;
        $this->views = []; $this->iconRequests = []; $this->navigationRequests = []; $this->selectedBySpace = []; $this->closedTabs = []; $this->tabLastActive = []; $this->recentTabIds = []; $this->selectedTabIds = [];
        $this->tabSwitcher = null; $this->toast = null; ++$this->toastGen; $this->loadingBarVisible = false; $this->loadingProgress = 0.0; ++$this->loadingBarGen; $this->hoverSidebarVisible = false; $this->siteSettingsVisible = false; $this->siteSettingsPermissions = []; $this->privateZoomLevels = []; $this->splitLeftId = $this->splitRightId = null; $this->dismissPeek(); $this->sessionBlockedBypass = []; $this->boostEditorVisible = false; $this->aiSidebarVisible = false; $this->aiMessages = []; $this->aiApiKey = ''; $this->pendingExtensionConsent = null; $this->closeExtensionPopup(); $this->pipTabId = null; $this->linkPreview = null; $this->lookupResult = null; $this->lookupLoading = false; $this->privacyCleanupVisible = false; $this->cookieInspectorVisible = false; $this->organizePreview = null; $this->lastOrganizeUndo = null; $this->activeNoteId = null; $this->translatedOriginals = [];
        $this->tabs->items = []; $this->tabs->selection = '';
        $this->favicons->clear(); $this->savedImages = [];
        $this->downloads->items = []; $this->downloads->visible = false; $this->recordedDownloads = [];
        $this->historyVisible = false; $this->historyQuery = ''; $this->settingsVisible = false; $this->libraryVisible = false; $this->libraryQuery = ''; $this->cancelRename(); $this->clearDragIndicators();
        if ($this->unsubscribeUpdater !== null) { ($this->unsubscribeUpdater)(); $this->unsubscribeUpdater = null; }
        $this->address = ''; $this->error = ''; $this->showError = false; $this->spaceHeaderHovered = false; $this->addressHovered = false; $this->newTabHovered = false; $this->draftNewTab = false; $this->addressPalette = false;
        $this->find->query = ''; $this->find->visible = false;
        $this->private?->close();
    }

    private function report(string $message): void
    {
        $this->error = $message;
        $this->showError = true;
        Logger::warn('Browser action failed', 'browser'); // do not log browsing URLs or user-entered text
    }
}
