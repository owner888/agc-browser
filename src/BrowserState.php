<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{
    App,
    Clipboard,
    CrashReporter,
    Dialog,
    DownloadStatus,
    FileFilter,
    FindOptions,
    FindResult,
    LoadError,
    Logger,
    MenuItem,
    MessageOptions,
    OpenDialogOptions,
    PathName,
    Point,
    SaveDialogOptions,
    Shell,
    WebView,
    Window,
    WindowOpenRequest,
    WindowOptions
};
use MyPHP\Plugins\Chromium\PrivateProfile;
use MyPHP\UI\Image;
use Throwable;
use WeakReference;

final class BrowserState
{
    use BrowserStatePageEvents;
    use BrowserStateChromium;
    use BrowserStateWindowing;
    use BrowserStateEcosystem;
    use BrowserStateTools;
    use BrowserStateOnboardingHistory;
    use BrowserStateThemeSwipe;
    use BrowserStateWebKit;
    use BrowserStateWebKitSleep;
    use BrowserStateTabOverview;
    use BrowserStatePadWindows;
    use BrowserStateAddressMatches;
    use BrowserStateDragDrop;
    use BrowserStateProfilesPrivacy;
    use BrowserStateLibraryMotion;
    use BrowserStatePasswords;

    public readonly BrowserTabs $tabs;
    public readonly FindState $find;
    /** Nook's per-window CommandPalette; the sidebar's address editor is separate, `addressFocused`. */
    public readonly CommandPaletteState $commandPalette;
    /** Nook's DialogManager: the dialog over this window, as the Quit dialog. */
    public readonly DialogState $dialog;
    public readonly DownloadStore $downloads;
    public readonly BrowserProfiles $profiles;
    public readonly BrowserSpaces $spaces;
    public readonly BrowserSavedItems $saved;
    public readonly BrowserSessionTabs $sessionTabs;
    public BrowserHistory $history;
    public readonly BrowserNotes $notes;
    public bool
        $historyVisible = false,
        $libraryVisible = false,
        $historySearchFocused = false,
        $historySidebarHovered = false
    ;
    public string
        $historyQuery = '',
        $historySection = 'history',
        $historyHover = '',
        $historyNavHover = '',
        $libraryTab = 'history',
        $libraryQuery = '',
        $searchEngine = 'google',
        $updateVersion = '',
        $appIcon = BrowserAppIcons::DEFAULT
    ;
    public int $historyShown = 100;
    public string $historyReturnTabId = '';
    /** @var list<string> selected history entry IDs in the History page */
    public array $historySelectedIds = [];
    public bool $restoreSession = true, $warnBeforeQuitting = true, $zoomBubbleVisible = false;
    /** Settings › On Startup, Nook's StartupLoadMode (STARTUP_LOAD_MODES). */
    public string $startupLoadMode = 'favoritesAndSpace';
    /** The language chosen in Settings, a key of BrowserPreferences::languages(); '' follows the system's. */
    public string $language = '';
    private int $zoomBubbleGen = 0;
    public string $hoverStatusUrl = '';
    public int $idleUnloadMinutes = 30, $autoArchiveHours = 12;
    private ?\Closure $unsubscribeUpdater = null;
    /** @var array<string,float> monotonic seconds when each tab was last active */
    private array $tabLastActive = [];
    /** @var array<int,true> session download IDs already persisted to downloadHistory */
    private array $recordedDownloads = [];
    /** @var list<array{spaceId:?string,url:string,title:string,profileId:?string,key:string}> newest last, capped at 50 */
    private array $closedTabs = [];
    /** @var array<string,Image> decoded saved destination icons */
    private array $savedImages = [];
    private readonly FaviconCache $favicons;
    /** @var array<string,int> latest icon decode per live tab */
    private array $iconRequests = [];
    /** @var array<string, WebView> */
    private array $views = [];
    /** @var array<string, string> by tab id, its back list and page as the session keeps it (BrowserSessionRecord::$history) */
    private array $tabHistory = [];
    /** @var array<string, array{entries: list<array{url: string, title: string}>, index: int}> restored tabs' back lists, put back as they first load */
    private array $pendingHistory = [];
    /** @var list<string> the tabs left to warm at startup, one after another (Nook's BrowserManager.applyStartupLoadMode) */
    private array $backgroundLoads = [];
    /** The tab warming now, and the warming's generation (its timeout's). */
    private ?string $backgroundLoading = null;
    private int $backgroundGeneration = 0;
    private bool $backgroundStarted = false;
    private ?\Closure $stopMemoryWatch = null;
    /** When the system last told of memory pressure (Nook's TabCompositorView.lastMemoryPressureTime), seconds. */
    private ?float $lastMemoryPressure = null;

    /** Nook's warming: 0.35 s between tabs; a page that takes 10 s stops it; none within 60 s of memory pressure. */
    private const WARM_GAP = 0.35, WARM_TIMEOUT = 10.0, WARM_PRESSURE_COOLDOWN = 60.0;
    /** Nook's StartupLoadMode: what loads at startup besides the last tab, its label and its words in Settings. */
    public const STARTUP_LOAD_MODES = [
        'nothing' => ['Last Tab Only', 'Only your last open tab is loaded. Other tabs load when selected.'],
        'favorites' => [
            'Last Tab & Favorites',
            'Your last open tab and favorites are loaded on start. Space tabs load when selected.',
        ],
        'favoritesAndSpace' => [
            'Last Tab, Favorites & Space',
            'Your last open tab, favorites, and current space tabs are loaded on start.',
        ],
    ];
    /** The back entries a tab keeps across a restart, the oldest let go first. */
    private const HISTORY_KEPT = 30;

    public ?Window $window = null;
    public string $address = '', $error = '';
    public bool
        $showError = false,
        $addressFocused = false,
        $spaceHeaderHovered = false,
        $addressHovered = false,
        $newTabHovered = false,
        $copiedLinkBadge = false
    ;
    /** @var ?array{icon:string,text:string,subtitle:?string,tabId:?string} */
    public ?array $toast = null;
    private int $toastGen = 0;
    public bool $hoverSidebarVisible = false;

    /** Nook ZoomManager zoom ladder: 50%..200% with 90% as first step down from 100%. */
    public const ZOOM_PRESETS = [0.5, 0.67, 0.75, 0.8, 0.9, 1.0, 1.1, 1.25, 1.5, 1.75, 2.0];

    /** @var array<string, float> private-window-only host zoom levels (never written to disk) */
    private array $privateZoomLevels = [];
    public bool $siteSettingsVisible = false;
    /** The sidebar's create menu, Arc's popover above its + (BrowserCreateMenu). */
    public bool $createMenuVisible = false;
    public bool $moreMenuVisible = false;
    /** @var array<string, string> cached site permission states for Site Settings popover */
    public array $siteSettingsPermissions = [];
    // M3.7: Split View, Peek overlay, and External Mini Window mode.
    // Each change of a pane turns the reading of the top color (the pane toolbar's) on for the tabs in the split and off for the rest.
    public ?string $splitLeftId = null {
        set {
            $this->splitLeftId = $value;
            $this->syncTopColor();
        }
    }
    public ?string $splitRightId = null {
        set {
            $this->splitRightId = $value;
            $this->syncTopColor();
        }
    }
    /** @var array<string, \Closure> the tabs whose page tells its top color, and how to stop it: only the split's panes, whose toolbars take it */
    private array $topColorStops = [];
    /** The pane of the split last in use (Nook's activeSide): coming back to the pair from another tab, either half of its row brings it back. */
    public ?string $splitLastActive = null;
    /** The half of the sidebar's split row under the pointer, null for none; and whether the pointer is on the row. */
    public ?string $hoveredSplitHalf = null;
    public bool $hoveredSplitRow = false;
    public float $splitFraction = 0.5;
    public bool $splitDividerHovered = false;
    private ?float $splitDragStart = null;
    private string $handledSelection = '';
    /** @var ?array{url:string,title:string,view:?WebView,loading:bool,generation:int,opening:?int,origin:?Point,source:string,sourceView:?WeakReference,sourceUrl:string,space:string,profile:?string} */
    public ?array $peek = null;
    /** The same session as Peek, hidden while its source tab is not selected. One slot per window. */
    private ?array $parkedPeek = null;
    private bool $parkedPeekWasMuted = false;
    private ?\Closure $stopPeekMemoryWatch = null;
    private int $peekGeneration = 0;
    public bool $miniMode = false;
    public ?\Closure $onAdoptMini = null;
    // M3.9: Air Traffic Control, Site Search & Launcher preferences.
    public bool $allowLauncherUrls = false, $externalLinksInMiniWindow = false;
    public string
        $newRuleDomain = '',
        $newRuleSpaceId = '',
        $newSearchKeyword = '',
        $newSearchName = '',
        $newSearchTemplate = ''
    ;
    // M3.10: Built-in Ad & Tracker Blocker (ref: Nook NookBlocker).
    public readonly BrowserFilterLists $filterLists;
    public bool $stripTrackingParams = true;
    /** @var array<string,true> session-only hosts bypassed via "Continue anyway" on BlockedPageView */
    private array $sessionBlockedBypass = [];
    // M3.11: Boosts & Site Tweaks (ref: Nook BoostTweaks & BoostPanel).
    public bool $boostEditorVisible = false;
    public string
        $boostDraftId = '',
        $boostDraftHost = '',
        $boostDraftName = '',
        $boostDraftFont = '',
        $boostDraftCss = '',
        $boostDraftZapInput = ''
    ;
    /** @var list<string> */
    public array $boostDraftZaps = [];
    public int $boostDraftScale = 100;
    public bool $boostDraftEnabled = true;
    // M5.2 & M5.3: AI Sidebar Assistant & local DevMCPServer (both disabled by default, hidden in Private).
    public bool $aiAssistantEnabled = false, $aiSidebarVisible = false, $aiLoading = false, $devMcpEnabled = false;
    public string
        $aiProvider = 'openai',
        $aiEndpoint = 'https://api.openai.com/v1/chat/completions',
        $aiModel = 'gpt-4o-mini',
        $aiApiKey = '',
        $aiDraft = ''
    ;
    /** @var list<array{id:string,role:string,content:string}> */
    public array $aiMessages = [];
    public ?\Closure $onDevMcpToggle = null;
    // M5.1: Browser Extensions consent & management (ref: Nook ExtensionManager / ExtensionsSettingsView).
    /** @var array<string,list<array{id:string,name:string}>> Session-only, scoped to the destination profile. */
    public array $storeSuggestions = [];
    /** @var array<string,list<array{id:string,name:string,version:string,manifestVersion:int,enabled:bool}>> */
    public array $storeInventory = [];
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
    public string $easelTool = 'select';
    public int $easelColor = 0x2563eb;
    public float $easelStrokeWidth = 3.0;
    /** @var list<array{0:float,1:float}> */
    public array $easelLiveStroke = [];
    /** @var ?array{kind:string,color:int,x1:float,y1:float,x2:float,y2:float} */
    public ?array $easelLiveShape = null;
    /** @var array<string,Image> decoded Easel capture PNGs */
    private array $easelImages = [];
    // M6.4: Site-Aware Live Folders (GitHub Pull Requests).
    public string $liveGithubRepo = '', $liveGithubRepoDraft = '';
    /** @var list<array{number:int,title:string,url:string,author:string,draft:bool}> */
    public array $livePrs = [];
    public bool $livePrsLoading = false, $livePrsExpanded = true;
    // M3.13: Custom Keyboard Shortcuts, Floating/Docked PiP, Link Preview Card & Page Screenshot Capture.
    public ?\Closure $onShortcutsChanged = null;
    public string $shortcutEditId = '', $shortcutDraft = '', $shortcutError = '';
    /** @var array<string, true> tabs whose video the browser put in Chromium's picture in picture window on a tab switch, so coming back takes it back (Nook's PiPManager.automaticItems) */
    public array $automaticPiP = [];
    /** @var ?array{url:string,host:string,title:string,summary:string,loading:bool} */
    public ?array $linkPreview = null;

    // Fine-grained Privacy Cleanup sheet + Cookie Inspector + Organize Preview + Translate state.
    public const CLEANUP_RANGES = [
        '1h' => 'Last Hour',
        '24h' => 'Last 24 Hours',
        '7d' => 'Last 7 Days',
        'all' => 'All Time',
    ];

    public bool $privacyCleanupVisible = false, $cookieInspectorVisible = false;
    /** @var list<array{name:string,domain:string,path:string,secure:bool,httponly:bool}> */
    public array $inspectedCookies = [];
    public string $cleanupRange = 'all', $deleteCookieNameDraft = '';
    public bool
        $cleanupHistory = true,
        $cleanupArchive = true,
        $cleanupDownloads = true,
        $cleanupFavicons = true,
        $cleanupCookies = false
    ;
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
    public bool $draftNewTab = false, $paletteSearchFocused = false, $dialogFocused = false;
    private int $draftGeneration = 0;
    private string $addressPrefill = '';
    public ?string $addressChoice = null, $addressHoverChoice = null;
    private bool
        $clearingSiteData = false,
        $closed = false,
        $permissionPrompt = false,
        $authPrompt = false,
        $filePrompt = false
    ;
    /** @var array<string,int> a tab's site permission request waiting to be asked: the tab loading another document, or asking again, ends it */
    private array $permissionWaits = [];
    private int $permissionWaitCount = 0;
    /** @var array<string, array{url:string,code:int,count:int,token:int,reloading:bool}> a tab's error page that will load itself again, as Chrome's does */
    private array $autoReloads = [];
    private int $autoReloadToken = 0;
    /** @var array<string, array{count:int,at:float}> a tab's page processes that ended, in the last burst (Nook's webProcessCrashCount) */
    private array $rendererCrashes = [];
    /** When the system last woke: a crash before it belongs to an earlier burst (Nook's AppDelegate.handleSystemWake). */
    private static float $wokeAt = 0.0;
    private static bool $watchingWake = false;
    /** @var array<string,string> last selected live tab per space */
    private array $selectedBySpace = [];
    /** @var array<string,int> navigation generation while a named context initializes */
    private array $navigationRequests = [];
    public \NavigationSplitViewVisibility $visibility = \NavigationSplitViewVisibility::all;
    public float $sidebarWidth = 260.0;
    public bool $sidebarResizeHovered = false, $clearHovered = false, $separatorHovered = false;
    public ?string
        $hoveredFavorite = null,
        $hoveredTabAction = null,
        $hoveredFolderId = null,
        $draftFolderId = null,
        $draggingRowId = null,
        $dropTargetFolderId = null,
        $dropTargetSection = null,
        $dropIndicatorId = null
    ;
    public string $dropIndicatorSide = '', $dropPlacement = '', $dragCardTitle = '', $dragCardSymbol = 'globe';
    public ?Image $dragCardIcon = null;
    public ?float $dropLineY = null;
    public ?int $dropIndex = null;
    public int $dropDepth = 0;
    public float $dragX = 0.0, $dragY = 0.0, $dragGrabX = 36.0, $dragGrabY = 18.0;
    /** A tab dragged over the page (Nook's SplitViewManager preview): the cards shown, the side under the pointer, the side a drop there takes, and each card's pull toward the pointer. */
    public bool $splitPreview = false;
    public ?string $splitPreviewSide = null, $splitDropSide = null;
    /** @var array{left: array{0: float, 1: float}, right: array{0: float, 1: float}} */
    public array $splitMagnet = ['left' => [0.0, 0.0], 'right' => [0.0, 0.0]];
    private string $lastHapticKey = '';
    /** @var array<string, array{0: float, 1: float, 2: float, 3: float}> */
    private array $dropRects = [];

    public function spaceTitleTop(): float
    {
        return $this->dropRects['space-title'][1] ?? 180.0;
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    public function recordDropRect(string $key, array $rect): void
    {
        $this->dropRects[$key] = $rect;
        if (
            ($a = $this->dropRects['address-bar'] ?? null) !== null
            && ($s = $this->dropRects['space-title'] ?? null) !== null
        ) {
            $top = $a[1] + $a[3] + 8.0;
            $h = max(0.0, $s[1] - 8.0 - $top);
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

    /** What the regular windows share, as Nook's windows share TabsController: the tabs' pages and what is kept of each tab. A window
     * opened beside another binds these to the other's; the selection, the space shown, the split and the palette stay its own. */
    private const SHARED = [
        'views',
        'tabHistory',
        'pendingHistory',
        'tabLastActive',
        'recordedDownloads',
        'closedTabs',
        'savedImages',
        'webKitIcons',
        'iconRequests',
        'navigationRequests',
        'autoReloads',
        'autoReloadToken',
        'rendererCrashes',
        'translatedOriginals',
        'sessionBlockedBypass',
        'downloadIcons',
        'pdfOpening',
        'siblings',
        'pageOwners',
    ];

    /** @var list<WeakReference<self>> the windows sharing these tabs, this one among them */
    private array $siblings = [];
    /** Whether it opened beside another window, sharing its tabs (File › New Window, a saved window restored). */
    private bool $openedBeside = false;
    /** Its saved record's key (BrowserWindowRecord), '' for a window with none: a private or Mini one. */
    public string $windowKey = '';
    /** The frame its record had, for the window to take as it opens; null for none. */
    public ?\MyPHP\Rectangle $restoredFrame = null;
    /** @var array<string,int> by tab, the window that last chose its page (spl_object_id), Nook's TabsController.pageOwners */
    private array $pageOwners = [];

    /** $sibling: a regular window this one opens beside (File › New Window), whose tabs it shares. */
    public function __construct(
        BrowserProfiles $profiles,
        private readonly ?PrivateProfile $private = null,
        bool $skipOnboarding = true,
        ?self $sibling = null,
        ?BrowserFilterLists $filterLists = null,
        private readonly ?BrowserBundledBlocker $bundledBlocker = null,
        private readonly ?WebKitPreview $preview = null,
        ?self $privateOwner = null,
    ) {
        if ($privateOwner !== null) {
            if (
                $preview === null
                || $privateOwner->preview !== $preview
                || !$privateOwner->canStartPrivateBrowsing()
                || $privateOwner->profiles === $profiles
            ) {
                throw new \LogicException('Private browsing requires a separate temporary WebKit workspace');
            }
            $this->privateOwner = WeakReference::create($privateOwner);
        }
        if (
            $preview !== null
            && (
                !$profiles->inMemory()
                && (!$profiles->webKitWorkspace || $privateOwner !== null)
                || $private !== null
                || $sibling !== null
                || $bundledBlocker !== null
                || $filterLists !== null
            )
            || $profiles->webKitWorkspace && $preview === null
            || $sibling?->preview !== null
        ) {
            throw new \LogicException(
                'WebKit requires a separate workspace; private browsing requires memory-only storage',
            );
        }
        if ($sibling !== null && ($private !== null || $sibling->isPrivate() || $sibling->profiles !== $profiles)) {
            throw new \LogicException('Only regular windows of one store share their tabs');
        }
        // Scene-local counters alone collide when a live page crosses into a populated window.
        $this->tabs = new BrowserTabs(
            $sibling?->tabs,
            $preview && App::isIOS() ? 'tab-' . BrowserId::make() . '-' : 'tab-',
        );
        $this->find = new FindState();
        $this->commandPalette = new CommandPaletteState();
        $this->dialog = new DialogState();
        $this->downloads = $sibling?->downloads ?? new DownloadStore();
        $this->favicons = $sibling?->favicons ?? new FaviconCache();
        $this->filterLists = $filterLists ?? $sibling?->filterLists ?? new BrowserFilterLists();
        if ($sibling !== null) {
            foreach (self::SHARED as $name) {
                $this->$name = &$sibling->$name;
            }
        }
        $this->siblings[] = WeakReference::create($this);
        $this->openedBeside = $sibling !== null;
        $this->profiles = $profiles;
        $this->spaces = $sibling?->spaces->forWindow() ?? $profiles->spaces();
        $this->saved = $profiles->savedItems();
        $this->sessionTabs = $profiles->sessionTabs();
        $this->history = $profiles->history();
        $this->notes = $profiles->notes();
        $this->sidebarWidth = $profiles->sidebarWidth();
        $this->searchEngine = $profiles->searchEngine();
        $this->restoreSession = $profiles->restoreSession();
        $this->websiteStorage = $profiles->websiteStorage();
        $this->webKitContentModes = $profiles->siteDisplayChoices();
        $this->websiteData = new BrowserWebsiteData();
        $this->startupLoadMode = isset(self::STARTUP_LOAD_MODES[$m = $profiles->startupLoadMode()])
            ? $m
            : 'favoritesAndSpace';
        $this->idleUnloadMinutes = $profiles->idleUnloadMinutes();
        $this->autoArchiveHours = $profiles->autoArchiveHours();
        $this->allowLauncherUrls = $profiles->allowLauncherUrls();
        $this->externalLinksInMiniWindow = $profiles->externalLinksInMiniWindow();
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
        $this->appIcon = $profiles->appIcon();
        $this->warnBeforeQuitting = $profiles->warnBeforeQuitting();
        $this->language = $profiles->language();
        $envKey = $preview === null ? getenv('AGC_AI_API_KEY') : false;
        if (is_string($envKey) && trim($envKey) !== '') {
            $this->aiApiKey = trim($envKey);
        }
        $this->newRuleSpaceId = $this->spaces->selection;
        $this->syncNativeContentBlocker();
        if (!$this->isPrivate() && !$skipOnboarding && !$profiles->onboardingCompleted()) {
            $this->onboardingVisible = true;
            $this->onboardingStage = 0;
        }
        if ($preview === null && !$this->isPrivate() && \MyPHP\Plugins\Updater\Updater::isActive()) {
            $this->updateVersion = \MyPHP\Plugins\Updater\Updater::availableVersion();
            $weak = WeakReference::create($this);
            $this->unsubscribeUpdater = \MyPHP\Plugins\Updater\Updater::onChange(static function () use ($weak): void {
                $s = $weak->get();
                if ($s !== null && !$s->closed) {
                    $s->updateVersion = \MyPHP\Plugins\Updater\Updater::availableVersion();
                }
            });
        }
        if ($sibling === null && !$this->isPrivate() && $this->restoreSession) { // a window beside another finds the tabs restored
            $recent = [];
            foreach ($this->sessionTabs->ordered() as $row) {
                if (!isset($this->spaces->items[$row->spaceId])) {
                    continue;
                }
                $saved = $row->savedId === '' ? null : $this->saved->items[$row->savedId] ?? null;
                if ($row->savedId !== '' && ($saved === null || BrowserSavedItems::isFolder($saved->kind))) {
                    continue;
                } // a Favorite since removed
                if ($preview !== null) {
                    if (!$this->canOpenTab()) {
                        break;
                    }
                    if ($saved !== null || !self::restorableWebKitURL($row->url)) {
                        continue;
                    }
                }
                $profileId = $this->spaces->items[$row->spaceId]->profileId;
                $id = $this->tabs->add(
                    $row->url,
                    false,
                    $profileId,
                    $row->spaceId,
                    $saved?->savedId,
                    $row->tabKey,
                    true,
                    $row->title,
                    $saved === null ? $row->position : null,
                );
                if ($saved !== null && ($seed = $this->savedIcon($saved->savedId)) !== null) {
                    $this->tabs->update($id, ['favicon' => $seed, 'faviconPng' => $saved->favicon?->bytes]);
                }
                if ($row->selected) {
                    $this->selectedBySpace[$row->spaceId] = $id;
                }
                $history = $saved?->history ?? $row->history;
                if ($preview === null && ($h = self::sessionHistory($history)) !== null) {
                    $this->pendingHistory[$id] = $h;
                    $this->tabHistory[$id] = $history;
                }
                if ($row->recent >= 0) {
                    $recent[$row->recent] = $id;
                }
            }
            ksort($recent);
            $this->recentTabIds = array_values($recent);
            $active = $this->selectedBySpace[$this->spaces->selection] ?? '';
            if (($this->tabs->items[$active]['spaceId'] ?? null) === $this->spaces->selection) {
                $this->tabs->selection = $active;
                $this->address = $this->tabs->displayAddress();
            }
        }
    }

    /** Nook's TabsController.displayOrder(in:): the Favorites, then the Space's pinned and regular rows, folders left out.
     * @return list<string> keys, 'saved:<id>' for a Favorite or pinned page and 'tab:<id>' for a regular one */
    public function displayOrder(): array
    {
        $out = [];
        foreach ($this->profileFavorites() as $f) {
            $out[] = 'saved:' . $f->savedId;
        }
        if (!$this->isPrivate()) {
            $walk = function (?string $parent) use (&$walk, &$out): void {
                foreach ($this->saved->children($this->spaces->selection, $parent) as $row) {
                    BrowserSavedItems::isFolder($row->kind)
                        ? $walk($row->savedId)
                        : ($out[] = 'saved:' . $row->savedId);
                }
            };
            $walk(null);
            $walk = null; // it holds itself by reference
        }
        foreach ($this->ordinaryOutline() as $row) {
            if ($row['type'] === 'tab') {
                $out[] = $row['key'];
            } elseif (!BrowserSavedItems::isFolder($row['entry']['row']->kind)) {
                $out[] = $row['key'];
            }
        }
        return array_values(array_unique($out));
    }

    /** Nook's TabsController.attach(window:): a window opens on the page it last had in its Space, else the first page
     * of displayOrder(); it never opens the Command Palette by itself. A private window opens empty. */
    public function selectFirstIfNone(): void
    {
        if ($this->isPrivate() || $this->closed || $this->tabs->selection !== '') {
            return;
        }
        $first = $this->displayOrder()[0] ?? null;
        if ($first === null) {
            return;
        }
        if (str_starts_with($first, 'saved:')) {
            $saved = substr($first, 6);
            $live = $this->savedTab($saved);
            $live !== null ? $this->select($live) : $this->openSaved($saved);
            return;
        }
        $this->select(substr($first, 4));
    }

    private function select(string $id): void
    {
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }

    public function persistSession(): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->sessionTabs->sync(
                $this->tabs->items,
                $this->selectedBySpace,
                $this->spaces->selection,
                $this->tabs->selection,
                $this->tabHistory,
                $this->recentTabIds,
            );
        } catch (Throwable) {
            Logger::warn('Browser could not persist session tabs', 'browser');
        }
        foreach ($this->otherWindows() as $s) {
            $s->siblingTabsChanged();
        } // the tabs are theirs too
        $this->mirrorWindow();
    }

    /** Nook's TabsController.attach(window:): a regular window opening takes its saved record, the first no open window has,
     * else a new one; with session restore on, it shows the space, the tabs and the split the record had, and its frame is the
     * record's. Returns whether it had a record. */
    public function claimWindowRecord(): bool
    {
        if (
            $this->preview !== null && !$this->profiles->webKitWorkspace
            || $this->isPrivate()
            || $this->miniMode
            || $this->windowKey !== ''
        ) {
            return false;
        }
        $windows = $this->profiles->sessionWindows();
        $row = $windows->claim(array_map(static fn(self $s) => $s->windowKey, $this->otherWindows()));
        $this->windowKey = $row?->windowKey ?? BrowserId::make();
        if ($row === null) {
            return false;
        }
        $parts = array_map('intval', explode(',', $row->frame));
        if (count($parts) === 4 && $parts[2] > 0 && $parts[3] > 0) {
            $this->restoredFrame = new \MyPHP\Rectangle(...$parts);
        }
        if (!$this->restoreSession) {
            return true;
        }
        $byKey = array_column($this->tabs->items, 'id', 'sessionKey');
        $chosen = [];
        foreach ((array) json_decode($row->selections, true) as $space => $key) {
            $id = $byKey[$key] ?? null;
            if (
                $id !== null
                && isset($this->spaces->items[$space])
                && ($this->tabs->items[$id]['spaceId'] ?? null) === $space
            ) {
                $chosen[(string) $space] = $id;
            }
        }
        $this->selectedBySpace = $chosen;
        if (isset($this->spaces->items[$row->spaceId])) {
            $this->spaces->selection = $row->spaceId;
        } // this window's space; the one saved as active stays
        $this->tabs->selection = $chosen[$this->spaces->selection] ?? '';
        $left = $byKey[$row->splitLeft] ?? null;
        $right = $byKey[$row->splitRight] ?? null;
        if ($left !== null && $right !== null && $left !== $right) { // Nook's DeviceState: a split stays while both its tabs do, chosen or not (Arc's launch chooses nothing)
            [$this->splitLeftId, $this->splitRightId, $this->splitFraction] = [
                $left,
                $right,
                max(0.2, min(0.8, $row->splitFraction)),
            ];
        }
        $this->address = $this->tabs->displayAddress();
        return true;
    }

    private int $frameToken = 0;

    /** The window moved or was resized: its record takes the frame half a second after the last change. */
    public function frameChanged(): void
    {
        $token = ++$this->frameToken;
        App::after(0.5, function () use ($token): void {
            if ($token === $this->frameToken) {
                $this->mirrorWindow();
            }
        });
    }

    /** Nook's TabsController.mirror: the window's record as it is now, its frame unless in full screen (that keeps the last). */
    public function mirrorWindow(): void
    {
        if ($this->windowKey === '' || $this->closed || $this->preview !== null && !$this->restoreSession) {
            return;
        }
        $keyOf = fn(?string $id): string => $id === null ? '' : (string) ($this->tabs->items[$id]['sessionKey'] ?? '');
        $selections = [];
        foreach ([...$this->selectedBySpace, $this->spaces->selection => $this->tabs->selection] as $space => $id) {
            if (($key = $keyOf($id)) !== '') {
                $selections[(string) $space] = $key;
            }
        }
        $frame = '';
        if (
            $this->preview === null
            && $this->window !== null
            && !$this->window->isDestroyed()
            && !$this->window->isFullScreen()
        ) {
            $b = $this->window->bounds();
            $frame = "{$b->x},{$b->y},{$b->width},{$b->height}";
        }
        $split = $this->splitLeftId !== null && $this->splitRightId !== null;
        try {
            $this->profiles->sessionWindows()->mirror(
                $this->windowKey,
                $this->spaces->selection,
                $selections,
                $split ? $keyOf($this->splitLeftId) : '',
                $split ? $keyOf($this->splitRightId) : '',
                $this->splitFraction,
                $frame,
            );
        } catch (Throwable) {
            Logger::warn('Browser could not save the window', 'browser');
        }
    }

    /** @internal another window changed the tabs or the spaces they share: what this window chose of them and is gone goes,
     * as Nook's DeviceState.prune does a window's selection; the window draws again. */
    public function siblingTabsChanged(): void
    {
        if ($this->closed) {
            return;
        }
        $items = $this->tabs->items;
        if (!isset($this->spaces->items[$this->spaces->selection])) {
            $this->spaces->selection = (string) array_key_first($this->spaces->items);
        }
        $this->selectedBySpace = array_filter(
            $this->selectedBySpace,
            fn(string $id, string $space) => isset($items[$id], $this->spaces->items[$space]),
            ARRAY_FILTER_USE_BOTH,
        );
        $this->recentTabIds = array_values(array_filter(
            $this->recentTabIds,
            static fn(string $id) => isset($items[$id]),
        ));
        $this->selectedTabIds = array_values(array_filter(
            $this->selectedTabIds,
            static fn(string $id) => isset($items[$id]),
        ));
        if (
            $this->splitLeftId !== null && !isset($items[$this->splitLeftId])
            || $this->splitRightId !== null && !isset($items[$this->splitRightId])
        ) {
            $this->clearSplit();
        }
        $sel = $this->tabs->selection;
        if (
            $sel !== ''
            && !str_contains($sel, ':')
            && (!isset($items[$sel]) || !$this->tabVisibleInSpace($items[$sel], $this->spaces->selection))
        ) {
            $this->tabs->selection = ''; // the space shows empty, as Nook's after its last tab closed (emptiedSpaces)
            if (!$this->addressFocused && !$this->commandPalette->isVisible) {
                $this->address = '';
            }
        }
        $this->prunePeekSource();
        $this->window?->invalidate();
    }

    /**
     * Nook's BrowserManager.applyStartupLoadMode (rev ccee7362): the last tab, and with "Last Tab, Favorites & Space"
     * the current Space's ordinary tabs, warmed one after another in the background, 0.35 s apart, each once the one
     * before loaded; pinned tabs and favorites load when selected. A page that takes 10 s stops it, and so does memory
     * pressure in the last minute: the tabs left load as they are chosen. Arc's launch selects no page, so the last tab
     * warms first.
     */
    public function startBackgroundLoads(): void
    {
        if ($this->openedBeside) {
            return;
        } // the first window warms the restored tabs; a window beside it finds them
        if ($this->isPrivate() || $this->closed || $this->backgroundStarted) {
            return;
        }
        $this->backgroundStarted = true;
        $queue = [];
        if (($last = $this->recentTabIds[0] ?? null) !== null) {
            $queue[] = $last;
        }
        if ($this->startupLoadMode === 'favoritesAndSpace') {
            array_push($queue, ...array_column($this->visibleTabs(), 'id'));
        }
        $this->backgroundLoads = array_values(array_unique($queue));
        if ($this->backgroundLoads === []) {
            return;
        }
        $this->stopMemoryWatch = App::onMemoryPressure(function (\MyPHP\MemoryPressure $level): void {
            if ($level !== \MyPHP\MemoryPressure::Normal) {
                $this->lastMemoryPressure = hrtime(true) / 1e9;
            }
        });
        // Nook waits for the page the window shows before competing with it for the network.
        $shown = $this->tabs->selection;
        if ($shown !== '' && ($this->tabs->items[$shown]['loading'] ?? false)) {
            $this->warm($shown, false);
            return;
        }
        $this->scheduleNextWarm();
    }

    private function scheduleNextWarm(): void
    {
        $generation = ++$this->backgroundGeneration;
        App::after(self::WARM_GAP, function () use ($generation): void {
            if ($this->backgroundGeneration === $generation) {
                $this->loadNextInBackground();
            }
        });
    }

    /** The next tab to warm, none once they all are, the window closed or the system short of memory. */
    public function loadNextInBackground(): void
    {
        $this->backgroundLoading = null;
        if ($this->closed || $this->window === null || $this->window->isDestroyed()) {
            $this->stopBackgroundLoads('the window closed');
            return;
        }
        $now = hrtime(true) / 1e9;
        if ($this->lastMemoryPressure !== null && ($now - $this->lastMemoryPressure) < self::WARM_PRESSURE_COOLDOWN) {
            $this->stopBackgroundLoads('memory pressure');
            return;
        }
        while (($id = array_shift($this->backgroundLoads)) !== null) {
            $tab = $this->tabs->items[$id] ?? null;
            if (
                $tab === null
                || isset($this->views[$id])
                || $tab['loading']
                || $tab['url'] === 'about:blank'
                || $id === $this->tabs->selection
            ) {
                continue;
            } // gone, or loaded as it was chosen
            $this->warm($id, true);
            return;
        }
        $this->stopBackgroundLoads(null);
    }

    /** Waits for $id to load, loading it first when $load: the next warms once it did, and a page that takes too long stops the warming. */
    private function warm(string $id, bool $load): void
    {
        $this->backgroundLoading = $id;
        $generation = ++$this->backgroundGeneration;
        if ($load) {
            $url = $this->tabs->items[$id]['url'];
            Logger::debug("Browser $id loads in the background", 'browser');
            App::go(function () use ($id, $url): void {
                try {
                    $this->navigateTab($id, $url);
                } catch (Throwable $e) {
                    Logger::warn("Browser $id could not load in the background", 'browser');
                    App::later(fn() => $this->backgroundLoadEnded($id));
                }
            });
        }
        App::after(self::WARM_TIMEOUT, function () use ($id, $generation): void {
            if ($this->backgroundGeneration === $generation && $this->backgroundLoading === $id) {
                $this->stopBackgroundLoads("$id took too long");
            }
        });
    }

    /** $id finished or failed loading: the next warms after the gap. */
    private function backgroundLoadEnded(string $id): void
    {
        if ($this->backgroundLoading !== $id) {
            return;
        }
        $this->backgroundLoading = null;
        $this->scheduleNextWarm();
    }

    private function stopBackgroundLoads(?string $why): void
    {
        if ($why !== null && $this->backgroundLoads !== []) {
            Logger::debug(
                'Browser background loading stopped: '
                . $why
                . ', '
                . count($this->backgroundLoads)
                . ' tabs left to load as chosen',
                'browser',
            );
        }
        $this->backgroundLoads = [];
        $this->backgroundLoading = null;
        ++$this->backgroundGeneration;
        if ($this->stopMemoryWatch !== null) {
            ($this->stopMemoryWatch)();
            $this->stopMemoryWatch = null;
        }
    }

    /** Arc's launch: no page selected, the sidebar on New Tab, and the Command Palette open on the open tabs, the last used first. */
    public function startLikeArc(): void
    {
        if ($this->isPrivate() || $this->closed || $this->onboardingVisible) {
            return;
        }
        // As Arc's: every Space's folders start collapsed.
        try {
            foreach (array_keys($this->spaces->items) as $space) {
                $this->saved->setAllFoldersOpen((string) $space, false);
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
        $this->startNewWindow();
    }

    /** A window opening as Arc's: no page chosen, the Command Palette open on the open tabs (launch, Dock reopen, File › New Window). */
    public function startNewWindow(): void
    {
        if ($this->isPrivate() || $this->closed || $this->onboardingVisible) {
            return;
        }
        if ($this->tabs->selection !== '') {
            $this->tabs->selection = '';
            $this->selectionChanged();
        }
        $this->address = '';
        App::later(function (): void {
            if (!$this->closed && !($this->window?->isDestroyed() ?? false) && !$this->onboardingVisible) {
                if (
                    $this->preview
                    && ($this->tabs->selection !== '' || $this->addressPanelVisible() || $this->commandPalette->opening)
                ) {
                    return;
                }
                $this->requestNewTab();
            }
        });
    }

    /**
     * After a run that did not quit (BrowserCrashGuard): the restored tabs are not loaded, neither the one shown nor those
     * warmed in the background, and a notice says which sites the last run opened last, so a page that crashes the
     * browser does not crash it again at each launch. A tab loads as it is chosen. True when it was so.
     */
    public function restoreAfterCrash(): bool
    {
        $hosts = BrowserCrashGuard::takeUncleanExit();
        if ($hosts === null) {
            return false;
        }
        if ($this->tabs->selection !== '') {
            $this->tabs->selection = '';
            $this->selectionChanged();
        }
        $title = String(localized: 'AGC Browser quit unexpectedly');
        $what = $hosts === []
            ? String(localized: 'Restored tabs load when you choose them.')
            : String(localized: 'Restored tabs load when you choose them. Last sites opened: {sites}', sites: implode(', ', array_slice(
                $hosts,
                0,
                3,
            )));
        // With a report of the crash on this Mac the notice asks to share it, through the same consent as Help › Share Crash Report…
        CrashReporter::canShare()
            ? $this->confirmCrashShare(
                $title,
                $what . "\n\n" . String(localized: 'Upload one sanitized crash report to the developer server?'),
            )
            : $this->showToast('exclamationmark.triangle', $title, $what, 12.0);
        return true;
    }

    /** Lazily loads the currently selected restored ordinary tab once the window is ready. */
    public function ensureActiveLoaded(): void
    {
        if ($this->tabs->selection !== '') {
            $this->ensureTabLoaded($this->tabs->selection);
        }
        if ($this->isInSplit($this->tabs->selection)) { // the pair loads only when it is on screen: after Arc's launch (nothing chosen) it waits for a click, as its other tabs do
            if ($this->splitLeftId !== null) {
                $this->ensureTabLoaded($this->splitLeftId);
            }
            if ($this->splitRightId !== null) {
                $this->ensureTabLoaded($this->splitRightId);
            }
        }
    }

    public function ensureTabLoaded(string $id): void
    {
        if ($this->closed || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $tab = $this->tabs->items[$id] ?? null;
        if (
            $tab
            && $tab['url'] === 'about:blank'
            && $this->profiles->webKitWorkspace
            && $this->shows($id)
            && !isset($this->views[$id])
            && $this->tabVisibleInSpace($tab, $this->spaces->selection)
        ) {
            try {
                if ($this->mountRestoredWebKitPage($id) !== null) {
                    $this->tabs->update($id, ['showWeb' => true]);
                }
            } catch (Throwable $error) {
                $this->report($error->getMessage());
            }
            return;
        }
        if (
            $tab === null
            || !$this->tabVisibleInSpace($tab, $this->spaces->selection)
            || $tab['url'] === 'about:blank'
        ) {
            return;
        }
        $this->takeControl($id); // the latest window to choose a page holds it, loaded or about to be (Nook's TabsController.select)
        if (isset($this->views[$id]) || $tab['loading']) {
            return;
        }
        $url = $tab['url'];
        App::go(function () use ($id, $url): void {
            try {
                $this->navigateTab($id, $url);
            } catch (Throwable $e) {
                if ($this->tabs->selection === $id) {
                    $this->report($e->getMessage());
                }
            }
        });
    }

    public function canReopenClosedTab(): bool
    {
        return $this->preview === null ? $this->closedTabs !== [] : $this->recentWebKitTabs() !== [];
    }

    public function updateClosedMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== null && Window::focused() !== $this->window) {
            return;
        }
        $item = App::menu()?->itemById('browser-reopen-tab');
        if ($item !== null && $item->isEnabled() !== ($this->closedTabs !== [])) {
            $item->setEnabled($this->closedTabs !== []);
        }
    }

    public function reopenClosedTab(): void
    {
        if ($this->closed || $this->window?->isDestroyed() || $this->closedTabs === []) {
            return;
        }
        if ($this->preview !== null) {
            $key = $this->recentWebKitTabs()[0]['key'] ?? null;
            if ($key !== null) {
                $this->reopenWebKitTab($key);
            }
            return;
        }
        $entry = array_pop($this->closedTabs);
        $this->updateClosedMenu();
        if (
            !$this->isPrivate()
            && $entry['spaceId'] !== null
            && isset($this->spaces->items[$entry['spaceId']])
            && $entry['spaceId'] !== $this->spaces->selection
        ) {
            $this->switchSpace($entry['spaceId']);
        }
        $this->openTab($entry['url']);
    }

    public function switchAdjacentSpace(int $delta): void
    {
        if ($this->isPrivate() || $this->closed || count($this->spaces->items) <= 1) {
            return;
        }
        $keys = array_keys($this->spaces->items);
        $idx = array_search($this->spaces->selection, $keys, true);
        if ($idx === false) {
            return;
        }
        $next = ($idx + $delta + count($keys)) % count($keys);
        $this->switchSpace($keys[$next]);
    }

    public function setAppIcon(string $id): void
    {
        if (!BrowserAppIcons::valid($id) || $this->isPrivate() || $this->closed) {
            return;
        }
        $this->appIcon = $id;
        try {
            $this->profiles->setAppIcon($id);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return;
        }
        if ($this->window !== null) {
            BrowserAppIcons::apply($id);
        }
        $this->showToast('app.badge', String(
            localized: 'App icon changed to {name}',
            name: BrowserAppIcons::CATALOG[$id],
        ));
    }

    /** Shows the browser in the language of $tag, a key of BrowserPreferences::languages(), or in the system's for '': every window and the menu bar at once, and at the next start. */
    public function setLanguage(string $tag): void
    {
        if ($tag !== '' && !isset(BrowserPreferences::languages()[$tag])) {
            throw new \InvalidArgumentException("The browser is not written in $tag.");
        }
        $this->language = $tag;
        App::setLocale($tag); // the application builds its menu bar again (App::onLocaleChanged)
        $this->downloadOpenTitles = []; // "Open in Preview" was said in the language before
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setLanguage($tag);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
        $this->window?->invalidate();
    }

    public function setWarnBeforeQuitting(bool $on): void
    {
        $this->warnBeforeQuitting = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setWarnBeforeQuitting($on);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function toggleSidebar(): void
    {
        $this->visibility = $this->visibility === \NavigationSplitViewVisibility::detailOnly
            ? \NavigationSplitViewVisibility::all
            : \NavigationSplitViewVisibility::detailOnly;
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

    public function showToast(
        string $icon,
        string $text,
        ?string $subtitle = null,
        float $duration = 2.2,
        ?string $tabId = null,
    ): void {
        if ($this->closed) {
            return;
        }
        $this->toast = ['icon' => $icon, 'text' => $text, 'subtitle' => $subtitle, 'tabId' => $tabId];
        $gen = ++$this->toastGen;
        if ($this->window === null || $duration <= 0.0) {
            return;
        }
        $weak = WeakReference::create($this);
        App::after($duration, static function () use ($weak, $gen): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->toastGen === $gen) {
                $s->toast = null;
            }
        });
    }

    public function dismissToast(): void
    {
        ++$this->toastGen;
        $this->toast = null;
    }

    /** @return list<string> MRU tab IDs in this window (max $limit). */
    public function recentTabs(int $limit = 8): array
    {
        $out = [];
        $active = $this->tabs->selection;
        if ($active !== '' && isset($this->tabs->items[$active])) {
            $out[] = $active;
        }
        foreach ($this->recentTabIds as $id) {
            if (isset($this->tabs->items[$id]) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
            if (count($out) >= $limit) {
                return $out;
            }
        }
        foreach ($this->visibleTabs() as $row) {
            if (!in_array($row['id'], $out, true)) {
                $out[] = $row['id'];
            }
            if (count($out) >= $limit) {
                return $out;
            }
        }
        return $out;
    }

    public function stepTabSwitcher(int $delta = 1): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->tabSwitcher !== null) {
            $items = array_values(array_filter(
                $this->tabSwitcher['items'],
                fn(string $id) => isset($this->tabs->items[$id]),
            ));
            if (count($items) < 2) {
                $this->tabSwitcher = null;
                return;
            }
            $count = count($items);
            $idx = ($this->tabSwitcher['index'] + $delta + $count) % $count;
            $this->tabSwitcher = ['items' => $items, 'index' => $idx];
            return;
        }
        $items = $this->recentTabs(8);
        if (count($items) < 2) {
            return;
        }
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $count = count($items);
        $idx = ($delta + $count) % $count;
        $this->tabSwitcher = ['items' => $items, 'index' => $idx];
    }

    public function commitTabSwitcher(?string $tabId = null): void
    {
        if ($this->tabSwitcher === null) {
            return;
        }
        $items = $this->tabSwitcher['items'];
        $target = $tabId ?? $items[$this->tabSwitcher['index']] ?? null;
        $this->tabSwitcher = null;
        if ($target === null || !isset($this->tabs->items[$target])) {
            return;
        }
        $row = $this->tabs->items[$target];
        if (
            !$this->isPrivate()
            && $row['spaceId'] !== null
            && $row['spaceId'] !== $this->spaces->selection
            && isset($this->spaces->items[$row['spaceId']])
        ) {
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
        if (count($this->recentTabIds) > 32) {
            $this->recentTabIds = array_slice($this->recentTabIds, 0, 32);
        }
    }

    public function retryFailedLoad(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        $err = $tab['loadError'] ?? null;
        if ($tab === null || $err === null) {
            return;
        }
        if ($this->preview !== null) {
            $this->reload($id);
            return;
        }
        $url = $err['url'] !== '' ? $err['url'] : $tab['url'];
        $this->tabs->update($id, ['loadError' => null]);
        if ($url !== '' && $url !== 'about:blank') {
            try {
                $this->navigateTab($id, $url);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function currentHost(): string
    {
        $url = $this->tabs->displayAddress();
        if ($url === '') {
            return '';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    public function savedZoomForHost(string $host): float
    {
        $key = strtolower(trim($host));
        if ($key === '') {
            return 1.0;
        }
        return $this->isPrivate() ? $this->privateZoomLevels[$key] ?? 1.0 : $this->profiles->siteZoom($key);
    }

    public static function nextZoomPreset(float $current, int $direction): float
    {
        if ($direction === 0) {
            return 1.0;
        }
        if ($direction > 0) {
            foreach (self::ZOOM_PRESETS as $p) {
                if ($p > ($current + 0.01)) {
                    return $p;
                }
            }
            return 2.0;
        }
        foreach (array_reverse(self::ZOOM_PRESETS) as $p) {
            if ($p < ($current - 0.01)) {
                return $p;
            }
        }
        return 0.5;
    }

    public function setSiteZoomFactor(float $factor): void
    {
        if ($this->closed || ($tab = $this->tabs->active()) === null) {
            return;
        }
        $clamped = max(0.5, min(2.0, round($factor, 2)));
        $view = $this->activeView();
        if ($view !== null && !$view->isDestroyed()) {
            try {
                $view->page()->setZoomFactor($clamped);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
                return;
            }
        }
        $this->tabs->update($tab['id'], ['zoom' => $clamped]);
        $host = $this->currentHost();
        if ($host !== '') {
            if ($this->isPrivate()) {
                if (abs($clamped - 1.0) < 0.005) {
                    unset($this->privateZoomLevels[$host]);
                } else {
                    $this->privateZoomLevels[$host] = $clamped;
                }
            } else {
                $this->profiles->setSiteZoom($host, $clamped);
            }
        }
        $this->showZoomBubble();
    }

    public function showZoomBubble(float $duration = 2.5): void
    {
        if ($this->closed) {
            return;
        }
        $this->zoomBubbleVisible = true;
        $gen = ++$this->zoomBubbleGen;
        if ($this->window === null || $duration <= 0.0) {
            return;
        }
        $weak = WeakReference::create($this);
        App::after($duration, static function () use ($weak, $gen): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->zoomBubbleGen === $gen) {
                $s->zoomBubbleVisible = false;
            }
        });
    }

    private function applySavedZoom(string $id, string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return;
        }
        $saved = $this->savedZoomForHost($host);
        $view = $this->views[$id] ?? null;
        if ($view !== null && !$view->isDestroyed()) {
            try {
                if (abs($view->page()->zoomFactor() - $saved) >= 0.01) {
                    $view->page()->setZoomFactor($saved);
                }
            } catch (Throwable) {
            }
        }
        $this->tabs->update($id, ['zoom' => $saved]);
    }

    public function openSiteSettings(): void
    {
        if ($this->closed || $this->currentHost() === '') {
            return;
        }
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->siteSettingsPermissions = [];
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($view !== null && !$view->isDestroyed() && $origin !== null) {
            try {
                $this->siteSettingsPermissions = $view->page()->sitePermissions($origin);
            } catch (Throwable) {
            }
        }
        $this->siteSettingsVisible = true;
    }

    public function closeSiteSettings(): void
    {
        $this->siteSettingsVisible = false;
    }

    public function toggleSiteSettings(): void
    {
        if ($this->siteSettingsVisible) {
            $this->closeSiteSettings();
        } else {
            $this->openSiteSettings();
        }
    }

    public function resetSiteSettingsPermissions(): void
    {
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($view === null || $view->isDestroyed() || $origin === null) {
            return;
        }
        try {
            $view->page()->resetSitePermissions($origin);
            $this->siteSettingsPermissions = $view->page()->sitePermissions($origin);
            $this->showToast('checkmark.shield', String(localized: 'Site permissions reset'));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function isDevToolsOpened(): bool
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) {
            return false;
        }
        try {
            return $view->page()->isDevToolsOpened();
        } catch (Throwable) {
            return false;
        }
    }

    public function toggleDevTools(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        try {
            $page = $view->page();
            if ($page->isDevToolsOpened()) {
                $page->closeDevTools();
            } else {
                $page->openDevTools();
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function leaveFailedLoad(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || ($tab['loadError'] ?? null) === null) {
            return;
        }
        $this->tabs->update($id, ['loadError' => null]);
        if ($tab['url'] === 'about:blank') {
            $this->tabs->update($id, ['showWeb' => false]);
        }
        $this->syncAddress($id);
    }

    public function isPinnedCollapsed(?string $spaceId = null): bool
    {
        return $this->collapsedPinnedBySpace[$spaceId ?? $this->spaces->selection] ?? false;
    }

    /**
     * Unified Nook-style ordinary section outline below "+ New Tab":
     * mixes TAB_FOLDERs (and their open nested subtrees) with loose ordinary tabs in exact shared order.
     * $space defaults to the selected Space; the Library's Spaces page asks for each Space in turn.
     * @return list<array{key:string,type:string,depth:int,entry?:array{row:BrowserSavedRecord,depth:int,open:bool,count:int},tab?:array<string,mixed>}>
     */
    public function ordinaryOutline(?string $space = null): array
    {
        $space ??= $this->spaces->selection;
        $roots = [];
        if (!$this->isPrivate()) {
            foreach ($this->saved->children($space, null, [BrowserSavedItems::TAB_FOLDER]) as $f) {
                $roots[] = [
                    'kind' => 'saved',
                    'id' => $f->savedId,
                    'pos' => $f->position,
                    'tie' => '0:' . $f->savedId,
                    'row' => $f,
                ];
            }
        }
        $seq = 0;
        foreach ($this->tabs->items as $tab) {
            if ($tab['spaceId'] !== $space || $tab['savedId'] !== null) {
                continue;
            }
            $pos = is_int($tab['ordPos'] ?? null) ? $tab['ordPos'] : 1_000_000 + $seq;
            $roots[] = [
                'kind' => 'tab',
                'id' => $tab['id'],
                'pos' => $pos,
                'tie' => sprintf('1:%06d', $seq),
                'tab' => $tab,
            ];
            ++$seq;
        }
        usort($roots, static fn(array $a, array $b) => $a['pos'] <=> $b['pos'] ?: $a['tie'] <=> $b['tie']);
        $out = [];
        $walkSaved = function (BrowserSavedRecord $row, int $depth) use (&$walkSaved, &$out, $space): void {
            if (BrowserSavedItems::isFolder($row->kind)) {
                $kids = $this->saved->children($space, $row->savedId);
                $out[] = [
                    'key' => 'saved:' . $row->savedId,
                    'type' => 'saved',
                    'depth' => $depth,
                    'entry' => ['row' => $row, 'depth' => $depth, 'open' => $row->open, 'count' => count($kids)],
                ];
                if ($row->open) {
                    foreach ($kids as $k) {
                        $walkSaved($k, $depth + 1);
                    }
                }
            } else {
                $out[] = [
                    'key' => 'saved:' . $row->savedId,
                    'type' => 'saved',
                    'depth' => $depth,
                    'entry' => ['row' => $row, 'depth' => $depth, 'open' => false, 'count' => 0],
                ];
            }
        };
        foreach ($roots as $r) {
            if ($r['kind'] === 'saved') {
                $walkSaved($r['row'], 0);
            } else {
                $out[] = ['key' => 'tab:' . $r['id'], 'type' => 'tab', 'depth' => 0, 'tab' => $r['tab']];
            }
        }
        $walkSaved = null; // it holds itself by reference: let go, or every call leaves a cycle
        return $out;
    }

    /**
     * The pinned section's rows as the sidebar draws them: a folded section shows its selected tab alone (Nook/Arc), and the
     * split pair's other half has no row of its own. @return list<array{row:BrowserSavedRecord,depth:int,open:bool,count:int}>
     */
    public function shownPinnedOutline(bool $withHalves = false): array
    {
        $space = $this->spaces->selection;
        $outline = $this->isPrivate() ? [] : $this->saved->pinnedOutline($space);
        if ($this->isPinnedCollapsed($space)) {
            $active = $this->tabs->active()['savedId'] ?? null;
            $outline = array_values(array_filter($outline, static fn(array $e) => $e['row']->savedId === $active));
        }
        $hidden = $withHalves ? null : $this->splitHiddenHalf();
        return $hidden === null
            ? $outline
            : array_values(array_filter($outline, fn(array $e) => $this->savedTab($e['row']->savedId) !== $hidden));
    }

    /**
     * Nook's SpaceView.splitPair: the tab whose row draws the window's split pair, of all the rows the sidebar draws (pinned,
     * in folders, or open tabs), the left tab's, or the right's when the left has none (a Favorite, or in a closed folder); null
     * when there is no pair here.
     */
    public function splitAnchorId(): ?string
    {
        if (!$this->isSplit()) {
            return null;
        }
        $rows = [];
        foreach ($this->shownPinnedOutline(true) as $e) {
            if (($t = $this->savedTab($e['row']->savedId)) !== null) {
                $rows[$t] = true;
            }
        }
        foreach ($this->ordinaryOutline() as $i) {
            $t = $i['type'] === 'tab' ? $i['tab']['id'] : $this->savedTab($i['entry']['row']->savedId);
            if ($t !== null) {
                $rows[$t] = true;
            }
        }
        foreach ([(string) $this->splitLeftId, (string) $this->splitRightId] as $pairId) {
            if (isset($rows[$pairId])) {
                return $pairId;
            }
        }
        return null;
    }

    /** The split pair's half drawn in its anchor's row, which has none of its own; null with no pair drawn. */
    public function splitHiddenHalf(): ?string
    {
        $anchor = $this->splitAnchorId();
        if ($anchor === null) {
            return null;
        }
        return $anchor === $this->splitLeftId ? $this->splitRightId : $this->splitLeftId;
    }

    /** The ordinary outline as the sidebar draws it: the split pair's other half has no row of its own. @return list<array<string,mixed>> */
    public function shownOrdinaryOutline(): array
    {
        $outline = $this->ordinaryOutline();
        $hidden = $this->splitHiddenHalf();
        if ($hidden === null) {
            return $outline;
        }
        return array_values(array_filter(
            $outline,
            fn(array $i) => (
                ($i['type'] === 'tab' ? $i['tab']['id'] : $this->savedTab($i['entry']['row']->savedId)) !== $hidden
            ),
        ));
    }

    /** @param list<array{kind:string,id:string}> $orderedRoots Persists shared 0..N order across TAB_FOLDERs and ordinary tabs. */
    private function resequenceOrdinaryRoots(array $orderedRoots): void
    {
        $savedPos = [];
        $tabOrder = [];
        foreach ($orderedRoots as $pos => $r) {
            if ($r['kind'] === 'saved') {
                $savedPos[$r['id']] = $pos;
            } else {
                $this->tabs->update($r['id'], ['ordPos' => $pos]);
                $tabOrder[] = $r['id'];
            }
        }
        $prev = null;
        foreach ($tabOrder as $tid) {
            $this->tabs->reorder($tid, $prev);
            $prev = $tid;
        }
        if (!$this->isPrivate() && $savedPos !== []) {
            $this->saved->setPositions($savedPos);
        }
        $this->persistSession();
    }

    /** @return list<string> Ordinary tabs in the current space other than the active tab (Nook SpaceSeparator Clear). */
    public function clearableOrdinaryTabs(): array
    {
        $active = $this->tabs->selection;
        $out = [];
        foreach ($this->visibleTabs() as $row) {
            if ($row['id'] !== $active) {
                $out[] = $row['id'];
            }
        }
        return $out;
    }

    public function clearInactiveOrdinaryTabs(): void
    {
        if ($this->closed) {
            return;
        }
        $ids = $this->clearableOrdinaryTabs();
        foreach ($ids as $id) {
            $this->closeTab($id);
        }
        if ($ids !== []) {
            $n = count($ids);
            $this->showToast('arrow.down.circle', String(
                localized: 'Cleared {n, plural, one {# tab} other {# tabs}}',
                n: $n,
            ));
        }
    }

    /** @return list<string> Ordinary tab IDs positioned above $tabId in the current space. */
    public function tabsAbove(string $tabId): array
    {
        $above = [];
        foreach ($this->ordinaryOutline() as $item) {
            if ($item['type'] !== 'tab') {
                continue;
            }
            $id = $item['tab']['id'];
            if ($id === $tabId) {
                return $above;
            }
            $above[] = $id;
        }
        return [];
    }

    public function closeTabsAbove(string $tabId): int
    {
        if ($this->closed) {
            return 0;
        }
        $ids = $this->tabsAbove($tabId);
        foreach ($ids as $id) {
            $this->closeTab($id);
        }
        $n = count($ids);
        if ($n > 0) {
            $this->showToast('xmark.circle', String(
                localized: 'Closed {n, plural, one {# tab} other {# tabs}}',
                n: $n,
            ));
        }
        return $n;
    }

    public function toggleTabSelection(string $id): void
    {
        if (!isset($this->tabs->items[$id]) || $this->tabs->items[$id]['savedId'] !== null) {
            return;
        }
        if (isset($this->selectedTabIds[$id])) {
            unset($this->selectedTabIds[$id]);
        } else {
            $this->selectedTabIds[$id] = true;
        }
    }

    public function selectTabRange(string $fromId, string $toId): void
    {
        $ordered = [];
        foreach ($this->ordinaryOutline() as $item) {
            if ($item['type'] === 'tab') {
                $ordered[] = $item['tab']['id'];
            }
        }
        $a = array_search($fromId, $ordered, true);
        $b = array_search($toId, $ordered, true);
        if ($a === false || $b === false) {
            return;
        }
        $lo = min($a, $b);
        $hi = max($a, $b);
        for ($i = $lo; $i <= $hi; ++$i) {
            $this->selectedTabIds[$ordered[$i]] = true;
        }
    }

    public function clearTabSelection(): void
    {
        $this->selectedTabIds = [];
    }

    public function selectedTabsCount(): int
    {
        $n = 0;
        foreach (array_keys($this->selectedTabIds) as $id) {
            if (isset($this->tabs->items[$id])) {
                ++$n;
            }
        }
        return $n;
    }

    public function closeSelectedTabs(): int
    {
        if ($this->closed) {
            return 0;
        }
        $ids = array_values(array_filter(
            array_keys($this->selectedTabIds),
            fn(string $id) => isset($this->tabs->items[$id]),
        ));
        $this->selectedTabIds = [];
        foreach ($ids as $id) {
            $this->closeTab($id);
        }
        $n = count($ids);
        if ($n > 0) {
            $this->showToast('xmark.circle', String(
                localized: 'Closed {n, plural, one {# tab} other {# tabs}}',
                n: $n,
            ));
        }
        return $n;
    }

    public function unloadSelectedTabs(): int
    {
        if ($this->closed) {
            return 0;
        }
        $ids = array_values(array_filter(
            array_keys($this->selectedTabIds),
            fn(string $id) => isset($this->tabs->items[$id]),
        ));
        $this->selectedTabIds = [];
        $n = 0;
        foreach ($ids as $id) {
            if ($this->unloadTab($id)) {
                ++$n;
            }
        }
        if ($n > 0) {
            $this->showToast('moon.zzz', String(localized: 'Unloaded {n, plural, one {# tab} other {# tabs}}', n: $n));
        }
        return $n;
    }

    public function pinSelectedTabs(string $kind = BrowserSavedItems::PINNED): int
    {
        if ($this->isPrivate() || $this->closed) {
            return 0;
        }
        $ids = array_values(array_filter(
            array_keys($this->selectedTabIds),
            fn(string $id) => isset($this->tabs->items[$id]) && $this->tabs->items[$id]['url'] !== 'about:blank',
        ));
        $this->selectedTabIds = [];
        $n = 0;
        foreach ($ids as $id) {
            $this->pinTab($id, $kind);
            if (($this->tabs->items[$id]['savedId'] ?? null) !== null) {
                ++$n;
            }
        }
        if ($n > 0) {
            $this->showToast('pin', String(localized: 'Pinned {n, plural, one {# tab} other {# tabs}}', n: $n));
        }
        return $n;
    }

    /** @param list<BrowserSavedRecord> $favorites @return list<array{id:string,row:?BrowserSavedRecord}> */
    public function favoriteGridItems(array $favorites): array
    {
        $previewing =
            $this->dropTargetSection === 'favorite' && $this->draggingRowId !== null && $this->dropIndex !== null;
        if (!$previewing) {
            return array_map(static fn(BrowserSavedRecord $r) => ['id' => $r->savedId, 'row' => $r], $favorites);
        }
        $dragged = null;
        $others = [];
        foreach ($favorites as $r) {
            if ($r->savedId === $this->draggingRowId) {
                $dragged = $r;
            } else {
                $others[] = $r;
            }
        }
        $pos = max(0, min(count($others), (int) $this->dropIndex));
        $insert = $dragged !== null
            ? ['id' => $dragged->savedId, 'row' => $dragged]
            : ['id' => '__fav_placeholder__', 'row' => null];
        $out = [];
        foreach ($others as $i => $r) {
            if ($i === $pos) {
                $out[] = $insert;
            }
            $out[] = ['id' => $r->savedId, 'row' => $r];
        }
        if ($pos >= count($others)) {
            $out[] = $insert;
        }
        return $out;
    }

    public function togglePinnedCollapsed(): void
    {
        $spaceId = $this->spaces->selection;
        if ($this->isPrivate() || $this->saved->pinnedOutline($spaceId) === []) {
            return;
        }
        $this->collapsedPinnedBySpace[$spaceId] = !$this->isPinnedCollapsed($spaceId);
    }

    /** Copies the selected tab's address, or tab $id's (the link in a split pane's toolbar). */
    public function copyCurrentURL(?string $id = null): void
    {
        $tab = $id === null ? $this->tabs->active() : $this->tabs->items[$id] ?? null;
        $url = $tab === null ? '' : (string) ($tab['pendingUrl'] ?? $tab['url']);
        if ($url === 'about:blank') {
            $url = '';
        }
        if ($url === '') {
            return;
        }
        $this->copiedURL($url);
    }

    private function copiedURL(string $url): void
    {
        Clipboard::writeText($url);
        $this->copiedLinkBadge = true;
        $this->showToast('link', String(localized: 'Copied URL'));
        $weak = WeakReference::create($this);
        App::after(1.5, static function () use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->copiedLinkBadge = false;
            }
        });
    }

    public function activeView(): ?WebView
    {
        $tab = $this->tabs->active();
        return $tab !== null && $this->tabVisibleInSpace($tab, $this->spaces->selection)
            ? $this->views[$tab['id']] ?? null
            : null;
    }

    public function isPrivate(): bool
    {
        return $this->private !== null || $this->privateOwner !== null;
    }

    public function activeProfile(): ?string
    {
        return $this->spaces->active()->profileId;
    }

    public function spaceName(): string
    {
        return $this->isPrivate() ? 'Private' : $this->spaces->active()->name;
    }

    public function spaceIcon(): string
    {
        return $this->isPrivate() ? 'eye.slash' : $this->spaces->active()->displayIcon();
    }

    public function setSpaceIcon(string $id, string $symbol): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->spaces->setIcon($id, $symbol);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** @param ?array{entries: list<array{url: string, title: string}>, index: int} $history a back list to put back as it loads */
    /** Opens a tab at $url, its back list given ($history) or none; its id, null when none opened (an error reported). */
    private function addTab(
        string $url,
        bool $background,
        string $spaceId,
        ?string $savedId = null,
        ?array $history = null,
    ): ?string {
        if ($this->closed || $this->window?->isDestroyed()) {
            return null;
        }
        if ($this->preview !== null) {
            $this->rejectPreviewNavigation();
            return null;
        }
        try {
            $url = NavigationInput::url($url);
            if ($url !== 'about:blank' && $this->window === null) {
                throw new \LogicException('Browser window is not ready');
            }
            $profileId = $this->spaces->get($spaceId)->profileId;
            if ($this->isPrivate() && $profileId !== null) {
                throw new \LogicException('Private tabs cannot use a persistent profile');
            }
            $this->profiles->name($profileId); // unknown named identities never fall back to Default
            $id = $this->tabs->add('about:blank', !$background, $profileId, $spaceId, $savedId);
            if ($history !== null) {
                $this->pendingHistory[$id] = $history;
            }
            if ($savedId !== null && ($seed = $this->savedIcon($savedId)) !== null) {
                $this->tabs->update($id, [
                    'favicon' => $seed,
                    'faviconPng' => $this->saved->items[$savedId]->favicon?->bytes,
                ]);
            }
            if ($this->tabs->selection === $id) {
                $this->selectionChanged();
            }
            if ($url === 'about:blank') {
                return $id;
            }
            if ($savedId === null) {
                $this->tabs->update($id, ['pendingUrl' => $url]);
            }
            $this->persistSession();
            App::go(function () use ($id, $url): void {
                try {
                    $view = $this->navigateTab($id, $url);
                    if ($view !== null && $this->tabs->selection === $id && !$this->commandPalette->isVisible) {
                        $this->addressFocused = false;
                        $this->selectionChanged();
                    }
                } catch (Throwable $e) {
                    if ($this->tabs->selection === $id) {
                        $this->report($e->getMessage());
                    }
                }
            });
            return $id;
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return null;
        }
    }

    /** @return list<self> the other open windows sharing this one's tabs */
    public function otherWindows(): array
    {
        $out = [];
        foreach ($this->siblings as $ref) {
            $s = $ref->get();
            if ($s !== null && $s !== $this && !$s->closed) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /** @internal the window whose page $id is in, among those sharing the tabs (BrowserPageOwner) */
    public function holdsPage(string $id): bool
    {
        $view = $this->views[$id] ?? null;
        return !$this->closed && $view !== null && $this->window !== null && $view->window() === $this->window;
    }

    /**
     * A mouse press or touch beginning in tab $id's page (MyPHP's Page 'mouseDown'): in a split pane's page it makes that pane the one in
     * use, as Nook's web view's mouseDown does. Not the page's focus: that also moves by itself, as the pair shows again.
     */
    public function pageMouseDown(string $id): void
    {
        unset($this->sleepableVisits[$id], $this->tabPreviews[$id]);
        if (
            $this->closed
            || $this->tabs->selection === $id
            || !in_array($id, [$this->splitLeftId, $this->splitRightId], true)
            || $this->preview !== null && !($this->tabs->items[$id]['showWeb'] ?? false)
        ) {
            return;
        }
        if (!$this->isInSplit($this->tabs->selection)) {
            return;
        } // only between the panes on screen: a page loading in the background (or one left over) chooses nothing
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }

    /** Whether this window shows tab $id: selected, or a pane of its split (Nook's TabsController.shows). */
    public function shows(string $id): bool
    {
        return (
            !$this->closed
            && ($this->tabs->selection === $id || $this->splitLeftId === $id || $this->splitRightId === $id)
        );
    }

    /** Whether another window shows tab $id. */
    public function shownElsewhere(string $id): bool
    {
        return array_any($this->otherWindows(), static fn(self $s) => $s->shows($id));
    }

    /** Nook's TabsController.pageOwnerWindow: the window showing tab $id that holds its live page, the last to choose it while it
     * still shows it, else the key window if it shows it, else any window showing it; null when none shows it. */
    public function pageOwnerWindow(string $id): ?self
    {
        $showing = array_values(array_filter([$this, ...$this->otherWindows()], static fn(self $s) => $s->shows($id)));
        $owner = $this->pageOwners[$id] ?? null;
        foreach ($showing as $s) {
            if (spl_object_id($s) === $owner) {
                return $s;
            }
        }
        foreach ($showing as $s) {
            if ($s->window?->isFocused() ?? false) {
                return $s;
            }
        }
        return $showing[0] ?? null;
    }

    /** True when this window shows tab $id but another holds its page: this one shows the placeholder (Nook's PageElsewhereView). */
    public function isPageShownElsewhere(string $id): bool
    {
        if (!$this->shows($id)) {
            return false;
        }
        $owner = $this->pageOwnerWindow($id);
        return $owner !== null && $owner !== $this;
    }

    /** Nook's TabsController.takeControl: tab $id's page moves into this window as it is (WebView::moveTo, Nook's
     * WebViewCoordinator moving the same view), the latest window to choose it holding it; the others show the placeholder. */
    public function takeControl(string $id): void
    {
        if ($this->closed || !isset($this->tabs->items[$id])) {
            return;
        }
        $this->pageOwners[$id] = spl_object_id($this);
        $view = $this->views[$id] ?? null;
        if ($view !== null && $this->window !== null && !$view->isDestroyed() && $view->window() !== $this->window) {
            try {
                $view->moveTo($this->window);
                Logger::debug("Browser $id page moved to another window", 'browser');
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
        foreach ($this->otherWindows() as $s) {
            $s->discardPeekFrom($id);
            if ($s->shows($id)) {
                $s->window?->invalidate();
            }
        } // they show the placeholder now
    }

    /** Nook's TabsController.showOwnerWindow: brings forward the window holding tab $id's page (the placeholder's Go to Window). */
    public function goToPageWindow(string $id): void
    {
        $this->pageOwnerWindow($id)?->window?->focus();
    }

    /** The window is about to close (its 'close' listener): a page it holds that another window shows moves there, as Nook's
     * WebViewCoordinator.cleanupWindow, before the window destroys its pages. Quitting, every window closes: none moves. */
    public function windowClosing(): void
    {
        $this->mirrorWindow(); // as it closes: the frame it had, which the last window reopens with
        if (App::quitting() || $this->window === null) {
            return;
        }
        foreach ($this->views as $id => $view) {
            if ($view->isDestroyed() || $view->window() !== $this->window) {
                continue;
            }
            $to =
                array_values(array_filter(
                    $this->otherWindows(),
                    static fn(self $s) => $s->shows($id) && $s->window !== null,
                ))[0] ?? null;
            if ($to === null) {
                continue;
            }
            $to->takeControl($id);
        }
    }

    private function navigateTab(string $id, string $url): ?WebView
    {
        if ($this->preview !== null) {
            if (!$this->preview->browsing()) {
                $this->rejectPreviewNavigation();
                return null;
            }
            if ($this->closed || !isset($this->tabs->items[$id]) || $url === 'about:blank') {
                return null;
            }
            $url = WebKitPreview::destination($url);
            $existing = $this->views[$id] ?? null;
            $view = $existing ?? $this->mountRestoredWebKitPage($id);
            if ($view === null || $view->isDestroyed()) {
                return null;
            }
            $view->page()->loadURL($url);
            if (
                $this->profiles->webKitWorkspace
                && !$this->isPrivate()
                && ($existing === null || $this->tabs->items[$id]['url'] === 'about:blank')
            ) {
                // WebKit adds the root slash for a bare host. Do not relax path or redirect identity.
                $this->sleepableVisits[$id] = preg_match('~^https://[^/?#]+$~D', $url) ? $url . '/' : $url;
                $this->touchTab($id);
            } else {
                unset($this->sleepableVisits[$id]);
            }
            $this->tabs->beginNavigation($id, $url);
            return $view;
        }
        return $this->navigateChromiumTab($id, $url);
    }

    private function rejectPreviewNavigation(): void
    {
        $this->dismissAddress();
        $this->error = WebKitPreview::LOCAL_ONLY;
        $this->showError = true;
    }

    public function allowsWebNavigation(): bool
    {
        return $this->preview === null || $this->preview->browsing();
    }

    public function canOpenTab(): bool
    {
        return (
            !$this->closed
            && !$this->changingStorage
            && !$this->websiteStorage?->clearing
            && (
                $this->preview === null
                || count($this->tabs->items)
                < (
                    $this->profiles->webKitWorkspace
                        ? WebKitPreview::WORKSPACE_LIMIT
                        : WebKitPreview::TAB_LIMIT
                )
            )
        );
    }

    /** @var array<string,\MyPHP\Session> Session::detach drops the store with the last view. */
    private array $webKitSessions = [];

    private function openPreviewTab(bool $background, ?string $savedId = null, bool $initial = true): ?string
    {
        if ($this->preview === null || !$this->canOpenTab() || $this->window?->isDestroyed()) {
            return null;
        }
        try {
            $profile = $this->activeProfile();
            [$title, $view] = $this->preview->create(
                $this->window,
                $this->webKitSession($profile),
                // A bundled navigation immediately followed by HTTPS can clear the first-visit marker.
                initial: $initial,
                uploads: !$this->isPrivate(),
                historyHosts: !$this->isPrivate(),
            );
        } catch (Throwable $error) {
            $this->report($error->getMessage());
            return null;
        }
        $id = $this->tabs->add(
            'about:blank',
            !$background,
            $profile,
            spaceId: $this->spaces->selection,
            savedId: $savedId,
            title: $title,
        );
        if ($view !== null) {
            $this->views[$id] = $view;
            $this->observePage($view, $id);
        }
        $this->tabs->update($id, ['showWeb' => true]);
        if ($this->tabs->selection === $id) {
            $this->selectionChanged();
        }
        $this->trimWebKitViews($id);
        return $id;
    }

    private function syncFavicon(string $id): void
    {
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null) {
            return;
        }
        $origin = FaviconCache::origin($tab['pendingUrl'] ?? $tab['url']);
        if ($origin === $tab['faviconOrigin']) {
            return;
        }
        $this->iconRequests[$id] = ($this->iconRequests[$id] ?? 0) + 1;
        $key = FaviconCache::scoped($tab['profileId'], $origin);
        $cached = $this->favicons->get($key);
        $png = $this->favicons->png($key);
        if (
            $cached === null
            && $tab['savedId'] !== null
            && ($saved = $this->saved->items[$tab['savedId']] ?? null) !== null
            && FaviconCache::origin($saved->url) === $origin
        ) {
            $cached = $this->savedIcon($tab['savedId']);
            $png = $saved->favicon?->bytes;
        }
        $this->tabs->update($id, ['faviconOrigin' => $origin, 'favicon' => $cached, 'faviconPng' => $png]);
    }

    private function faviconChanged(string $id, string $url, string $png): void
    {
        $origin = FaviconCache::origin($url);
        if ($origin === null || ($this->tabs->items[$id]['faviconOrigin'] ?? null) !== $origin) {
            return;
        }
        $token = $this->iconRequests[$id] = ($this->iconRequests[$id] ?? 0) + 1;
        $digest = hash('xxh64', $png);
        $key = FaviconCache::scoped($this->tabs->items[$id]['profileId'], $origin);
        $cached = $this->preview === null ? $this->favicons->matching($key, $digest) : null;
        if ($cached !== null) {
            $this->tabs->update($id, ['favicon' => $cached, 'faviconPng' => $png]);
            $this->updateSavedIcon($id, $url, $png, $cached);
            Logger::debug("Browser $id favicon reused", 'browser');
            return;
        }
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $id, $origin, $url, $key, $token, $png, $digest): void {
            try {
                $image = Image::fromBytes($png, 128);
            } catch (Throwable $e) {
                Logger::debug('Browser favicon decode failed', 'browser');
                return;
            }
            $state = $weak->get();
            if (
                $state === null
                || ($state->iconRequests[$id] ?? null) !== $token
                || ($state->tabs->items[$id]['faviconOrigin'] ?? null) !== $origin
            ) {
                return;
            }
            if ($state->preview !== null) {
                $state->acceptWebKitIcon($id, $url, $png, $image);
                return;
            }
            $state->favicons->put($key, $image, $digest, $png);
            $state->tabs->update($id, ['favicon' => $image, 'faviconPng' => $png]);
            $state->updateSavedIcon($id, $url, $png, $image);
            Logger::debug("Browser $id favicon decoded", 'browser');
        });
    }

    /** Nook ignores query/fragment and trailing slash for a saved destination's home page; scheme/host/port stay strict. */
    private static function isSavedHome(string $savedUrl, string $url): bool
    {
        $origin = FaviconCache::origin($savedUrl);
        if ($origin === null || $origin !== FaviconCache::origin($url)) {
            return false;
        }
        $path = static fn(string $u) => rtrim((string) parse_url($u, PHP_URL_PATH), '/');
        return $path($url) === $path($savedUrl);
    }

    private function updateSavedIcon(string $tab, string $url, string $png, Image $image): void
    {
        $id = $this->tabs->items[$tab]['savedId'] ?? null;
        $row = $id === null ? null : $this->saved->items[$id] ?? null;
        if ($row === null) {
            return;
        }
        $origin = FaviconCache::origin($row->url);
        if ($origin === null || $origin !== FaviconCache::origin($url)) {
            return;
        }
        $hasIcon = $row->favicon !== null;
        // Once cached, navigating to another path on the same origin keeps the pinned page's original icon;
        // when missing, any page on the saved origin (e.g. Gmail #inbox/<thread> or X /home) seeds it.
        if ($hasIcon && !self::isSavedHome($row->url, $url)) {
            return;
        }
        // A site's icon with its unread mark (X's red dot) is the page's state, not the favorite's icon:
        // keep an already-cached icon clean, but still seed when none is saved yet (e.g. Gmail with unread mail).
        if ($hasIcon && BrowserTidy::unreadBadge($url, $this->tabs->items[$tab]['title']) !== null) {
            return;
        }
        $this->savedImages[$id] = $image;
        try {
            $this->saved->setFavicon($id, $png);
        } catch (Throwable) {
            Logger::warn('Could not save destination icon', 'browser');
        }
    }

    public function prepareSavedIcons(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        foreach ($this->saved->items as $id => $row) {
            $bytes = $row->favicon?->bytes;
            if ($bytes === null) {
                continue;
            }
            if (!isset($this->savedImages[$id])) {
                try {
                    if (strlen($bytes) > 131072 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
                        throw new \RuntimeException('Invalid icon');
                    }
                    $this->savedImages[$id] = Image::fromBytes($bytes, 128);
                } catch (Throwable) {
                    Logger::warn('Could not decode saved destination icon', 'browser');
                    continue;
                }
            }
            if (
                ($live = $this->savedTab($id)) !== null
                && ($this->tabs->items[$live]['favicon'] ?? null) === null
                && FaviconCache::origin($this->tabs->items[$live]['url']) === FaviconCache::origin($row->url)
            ) {
                $this->tabs->update($live, ['favicon' => $this->savedImages[$id], 'faviconPng' => $bytes]);
            }
        }
        $this->window?->invalidate();
    }

    /**
     * Nook's createWebViewWith: a sign-in popup (isLikelyOAuthOrExternalWindow: a sign-in address, or a popup of another site
     * with a size) shows in its own window as a real popup, so window.opener carries the result back to the page (X's
     * "Continue with Google"); another popup opens as a tab, as a link does.
     */
    public function windowOpenRequested(string $source, WindowOpenRequest $r): ?WindowOptions
    {
        $tab = $this->tabs->items[$source] ?? null;
        if ($this->closed || $tab === null) {
            return null;
        }
        $from = strtolower((string) parse_url((string) ($tab['url'] ?? ''), PHP_URL_HOST));
        $to = strtolower((string) parse_url($r->url, PHP_URL_HOST));
        if (!BrowserRouting::isLikelyOAuthPopup($r->url) && !($r->width > 0 && $r->height > 0 && $from !== $to)) {
            App::later(fn() => $this->newTabRequested($source, $r->url, false));
            return null;
        }
        Logger::debug("Browser $source sign-in popup opened in its own window", 'browser');
        return new WindowOptions(
            title: $to,
            width: $r->width > 0 ? $r->width : 500,
            height: $r->height > 0 ? $r->height : 600,
        );
    }

    /**
     * Arc's "Back to tab": a video leaving picture in picture still playing was brought back by its window's button, so its
     * tab shows, in its Space, the window in front; the video plays on in it. The window's close pauses the video (Chromium),
     * and leaves the tab where it is.
     */
    private function pictureInPictureChanged(string $id, bool $active, bool $playing): void
    {
        if ($active) {
            return;
        }
        unset($this->automaticPiP[$id]);
        $tab = $this->tabs->items[$id] ?? null;
        if (!$playing || $this->closed || $tab === null || $this->tabs->selection === $id) {
            return;
        }
        if (!$this->tabVisibleInSpace($tab, $this->spaces->selection)) {
            $this->switchSpace($tab['spaceId']);
        }
        $this->tabs->selection = $id;
        $this->selectionChanged();
        $this->window?->focus();
        Logger::debug("Browser $id back from picture in picture", 'browser');
    }

    private function newTabRequested(
        string $source,
        string $url,
        bool $background,
        bool $plainClick = false,
        ?Point $origin = null,
    ): void {
        // Renderer requests from a tab closed or hidden in the meantime are
        // not allowed to steal selection or create unexpected tabs.
        if ($source !== $this->tabs->selection || !isset($this->views[$source])) {
            return;
        }
        $savedId = $this->tabs->items[$source]['savedId'] ?? null;
        $kind = $savedId !== null ? $this->saved->items[$savedId]->kind ?? null : null;
        if (
            $plainClick
            && !$background
            && ($kind === BrowserSavedItems::FAVORITE || $kind === BrowserSavedItems::PINNED)
            && !BrowserRouting::isLikelyOAuthPopup($url)
        ) {
            $this->openPeek($url, origin: $origin);
            return;
        }
        Logger::debug(
            'Browser user tab request accepted (' . ($background ? 'background' : 'foreground') . ')',
            'browser',
        );
        // A shared Favorite can be displayed outside its owning Space.
        // Its link opens in the Space showing it, not the Favorite's home.
        $this->addTab($url, $background, $this->spaces->selection);
    }

    /** Native Profiles menu: selection never changes an existing tab's context. */
    public function selectionChanged(bool $fromBinding = false): void
    {
        if ($fromBinding && $this->tabs->selection === $this->handledSelection) {
            return;
        }
        if ($this->preview !== null && $this->handledSelection !== $this->tabs->selection) {
            $this->closeReader();
            $this->touchTab($this->handledSelection);
            if (
                isset($this->webKitCapture[$this->handledSelection])
                || ($this->webKitMedia['tab'] ?? '') === $this->handledSelection
            ) {
                $this->stopWebKitCapture($this->handledSelection);
            }
            $this->webKitMediaVisible = false;
            $this->webKitMedia = [];
            $this->webKitDisplayVisible = false;
            $this->webKitDisplaySite = null;
        }
        if (isset($this->linkOffer['tab']) && $this->linkOffer['tab'] !== $this->tabs->selection) {
            $this->linkOffer = null;
        }
        if (isset($this->toast['tabId']) && $this->toast['tabId'] !== $this->tabs->selection) {
            $this->dismissToast();
        }
        if ($this->isInSplit($this->tabs->selection)) {
            $this->splitLastActive = $this->tabs->selection;
        }
        if ($this->passwordPrompt !== null && $this->passwordPrompt['tabId'] !== $this->tabs->selection) {
            $this->dismissPasswordPrompt();
        }
        // The sidebar is left out of the palette's dismiss layer so its rows take the click (AGC-76): picking a page there is a click outside the palette.
        if ($this->commandPalette->isVisible) {
            $this->dismissAddress();
        }
        if (str_starts_with($this->tabs->selection, 'folder:')) {
            $id = substr($this->tabs->selection, 7);
            $this->tabs->selection = $this->selectedBySpace[$this->spaces->selection] ?? '';
            $this->toggleFolder($id);
            return;
        }
        if (str_starts_with($this->tabs->selection, 'saved:')) {
            $id = substr($this->tabs->selection, 6);
            // A saved tag is a request, not a tab. Retain the live page
            // when policy or capacity prevents opening the destination.
            $this->tabs->selection = $this->preview !== null && isset($this->tabs->items[$this->handledSelection])
                ? $this->handledSelection
                : '';
            $this->openSaved($id);
            return;
        }
        $tab = $this->tabs->active();
        if ($tab !== null) {
            if ($this->tabVisibleInSpace($tab, $this->spaces->selection)) {
                $prevActive = $this->recentTabIds[0] ?? null;
                // Coming back to a tab brings its video home from the system window the browser put it in (Nook's leaveAutomatic).
                if (isset($this->automaticPiP[$tab['id']])) {
                    unset($this->automaticPiP[$tab['id']]);
                    $back = $this->views[$tab['id']] ?? null;
                    if ($back !== null && !$back->isDestroyed()) {
                        $back->page()->togglePictureInPicture(false);
                    }
                }
                // The profile's setting, which the Settings window changes for every window, not this window's copy of it.
                $autoPiP = !$this->isPrivate() && $this->profiles->autoPiP();
                if ($autoPiP && $prevActive !== null && $prevActive !== $tab['id']) {
                    $prevRow = $this->tabs->items[$prevActive] ?? null;
                    // Chromium's picture in picture window, at the screen's corner over every app: the developer chose it over Nook's
                    // docking in the sidebar.
                    if (
                        $prevRow !== null
                        && ($prevRow['audible'] ?? false)
                        && BrowserTidy::allowsAutoPiP((string) ($prevRow['pendingUrl'] ?? $prevRow['url']))
                        && ($prevView = $this->views[$prevActive] ?? null) !== null
                        && !$prevView->isDestroyed()
                    ) {
                        $this->automaticPiP[$prevActive] = true;
                        $prevView->page()->togglePictureInPicture(true, automatic: true);
                    }
                }
                $this->selectedBySpace[$this->spaces->selection] = $tab['id'];
                $this->touchTab($tab['id']);
                $this->recordRecentTab($tab['id']);
            } else {
                $this->tabs->selection = '';
            } // never show a tab from another space
        }
        if ($this->handledSelection !== $this->tabs->selection) {
            $this->peekSelectionChanged();
        }
        $this->handledSelection = $this->tabs->selection;
        $this->draftNewTab = false;
        $this->activeNoteId = null;
        $this->historyVisible = false;
        $this->historyReturnTabId = '';
        $this->historySelectedIds = [];
        $this->historySearchFocused = false;
        $this->hoverStatusUrl = '';
        $this->address = $this->tabs->displayAddress();
        $this->updateFindMenu();
        $this->updateSavedMenu();
        $this->updateClosedMenu();
        $this->ensureActiveLoaded();
        $this->persistSession();
        if ($this->find->visible && $this->find->tab !== $this->tabs->selection) {
            // On iPad the outgoing pane may still be visible and delivering
            // results. Retire its native search before returning to WebKit.
            if ($this->preview !== null) {
                $this->findTabChanged();
            } else {
                App::later($this->findTabChanged(...));
            }
        }
    }

    public function showFind(): void
    {
        if ($this->activeView() === null || !($this->tabs->active()['showWeb'] ?? false)) {
            return;
        }
        if (!$this->find->visible) {
            $this->find->visible = true;
            $this->find->tab = $this->tabs->selection;
        }
        $this->addressFocused = false;
        $this->find->focused = true;
        $this->updateFindMenu();
    }

    public function closeFind(bool $returnFocus = true): void
    {
        if (!$this->find->visible) {
            return;
        }
        $this->stopFindPage($this->find->tab);
        $this->find->close();
        $this->updateFindMenu();
        if ($returnFocus) {
            $this->activeView()?->focus();
        }
    }

    private function stopFindPage(string $id): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        try {
            $view->page()->stopFindInPage();
        } catch (Throwable $e) {
            Logger::warn('Browser could not clear page find', 'browser');
        }
    }

    private function findTabChanged(): void
    {
        if (!$this->find->visible || $this->find->tab === $this->tabs->selection) {
            return;
        }
        $this->stopFindPage($this->find->tab);
        $this->find->invalidate();
        $this->find->tab = $this->tabs->selection;
        if ($this->activeView() === null || !($this->tabs->active()['showWeb'] ?? false)) {
            $this->closeFind(false);
            return;
        }
        $this->searchFind();
    }

    public function searchFind(bool $next = false, bool $backward = false): void
    {
        if (!$this->find->visible) {
            return;
        }
        if ($this->find->tab !== $this->tabs->selection) {
            $this->findTabChanged();
            return;
        }
        $view = $this->activeView();
        if ($view === null) {
            $this->closeFind(false);
            return;
        }
        if ($this->find->query === '') {
            $this->stopFindPage($this->find->tab);
            $this->find->invalidate();
            $this->updateFindMenu();
            return;
        }
        // A just-selected tab may not have committed its first document.
        // finished() will run the current query once that document exists.
        if ($view->page()->url() === '' || $next && !$this->find->canAdvance()) {
            return;
        }
        $id = $this->find->tab;
        $token = $this->find->begin($id, $next);
        $this->updateFindMenu();
        $weak = WeakReference::create($this);
        try {
            $view->page()->findInPageAsync(
                $this->find->query,
                static function (FindResult $result) use ($weak, $id, $token): void {
                    $state = $weak->get();
                    if (
                        $state !== null
                        && $state->tabs->selection === $id
                        && $state->find->accept($id, $token, $result)
                    ) {
                        $state->updateFindMenu();
                    }
                },
                new FindOptions(matchCase: $this->find->matchCase, backward: $backward, findNext: $next),
            );
        } catch (Throwable $e) {
            $this->find->invalidate();
            $this->updateFindMenu();
            Logger::warn('Browser page find failed', 'browser');
        }
    }

    public function updateFindMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== $this->window) {
            return;
        }
        $menu = App::menu();
        if ($menu === null) {
            return;
        }
        $canAdvance = $this->find->tab === $this->tabs->selection && $this->find->canAdvance();
        foreach ([
            'find-open' => $this->activeView() !== null && ($this->tabs->active()['showWeb'] ?? false),
            'find-close' => $this->find->visible,
            'find-next' => $canAdvance,
            'find-previous' => $canAdvance,
        ] as $id => $enabled) {
            $item = $menu->itemById($id);
            if ($item !== null && $item->isEnabled() !== $enabled) {
                $item->setEnabled($enabled);
            }
        }
    }

    /** Native events must not replace text the user is editing, in the sidebar or in the Command Palette
     * (a page finishing its load after ⌘T opened the palette again closed it). */
    private function syncAddress(string $id): void
    {
        if ($this->tabs->selection === $id && !$this->addressFocused && !$this->commandPalette->isVisible) {
            $this->selectionChanged();
        }
    }

    /** Compact browser chrome shows the authority and path separately;
     * full URL remains the editing value. Non-default ports are identity. */
    public function addressDisplay(): array
    {
        if ($this->historyVisible) {
            return ['host' => 'agc://history', 'path' => '', 'insecure' => false];
        }
        $url = $this->tabs->displayAddress();
        $parts = parse_url($url);
        if ($url === '' || !is_array($parts) || ($parts['host'] ?? '') === '') {
            return ['host' => $url, 'path' => '', 'insecure' => false];
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'];
        $port = $parts['port'] ?? null;
        if ($port !== null && !($scheme === 'https' && $port === 443 || $scheme === 'http' && $port === 80)) {
            $host .= ':' . $port;
        }
        $path = $parts['path'] ?? '';
        return ['host' => $host, 'path' => $path === '/' ? '' : $path, 'insecure' => $scheme === 'http'];
    }

    public function focusAddress(): void
    {
        if (!$this->addressFocused) {
            $this->beginAddress(false, false);
        }
    }

    /** Nook's Open Command Bar (Cmd+L): the palette with the current page's URL, separate from the clicked URL bar. */
    public function openCommandBar(): void
    {
        $this->beginAddress($this->tabs->selection === '', true);
    }

    /** The sidebar's address editor or the command palette is up: the overlays under them stay away. */
    public function addressPanelVisible(): bool
    {
        return $this->addressFocused || $this->commandPalette->isVisible;
    }

    private function beginAddress(bool $new, bool $palette, ?string $folderId = null, ?string $link = null): void
    {
        $this->linkOffer = null;
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->draftNewTab = $new;
        $this->draftFolderId = $new ? $folderId : null;
        ++$this->draftGeneration;
        $this->addressChoice = $this->addressHoverChoice = null;
        $this->find->focused = false;
        if ($palette) {
            // Nook's URLBarView cancels its editing when the palette opens; the palette shows on the next turn.
            $this->addressFocused = false;
            $this->commandPalette->open($link ?? ($new ? '' : $this->tabs->displayAddress()), !$new);
            // Suggestions can be requested before the next frame (e.g. Cmd+L then Cmd+T).
            // The draft belongs to this action, not to the view's visibility callback.
            $this->address = $this->addressPrefill = $this->commandPalette->prefilledText;
            return;
        }
        $this->commandPalette->close();
        $this->commandPaletteVisibilityChanged();
        $this->address = $this->addressPrefill = $new ? '' : $this->tabs->displayAddress();
        $this->addressFocused = true;
    }

    /** Nook's DialogView onChange(of: isVisible): shown, the keyboard leaves the page and the fields for the dialog
     * (makeFirstResponder(nil)), so its Escape and Return reach it. */
    public function dialogVisibilityChanged(): void
    {
        if (!$this->dialog->isVisible) {
            $this->dialogFocused = false;
            return;
        }
        $this->paletteSearchFocused = false;
        $this->find->focused = false;
        if ($this->addressFocused) {
            $this->dismissAddress();
        }
        $this->dialogFocused = true;
    }

    /** Nook's onChange(of: commandPalette.isVisible): shown, the field takes the prefill and the focus; hidden, the draft goes. */
    public function commandPaletteVisibilityChanged(): void
    {
        // The generation can change a frame before the deferred open.
        if (!$this->commandPalette->isVisible && $this->commandPalette->opening) {
            return;
        }
        if ($this->commandPalette->isVisible) {
            $this->paletteSearchFocused = true;
            return;
        }
        $this->paletteSearchFocused = false;
        if ($this->addressFocused) {
            return;
        }
        $this->draftNewTab = false;
        $this->draftFolderId = null;
        $this->addressChoice = $this->addressHoverChoice = null;
        $this->address = $this->tabs->displayAddress();
    }

    public function addressFieldId(): string
    {
        return 'address-' . $this->draftGeneration;
    }

    public function addressFocusChanged(): void
    {
        if (!$this->addressFocused) {
            // Nook's URLBarView cancels its editing when the field loses the focus; the palette is not closed by it.
            if ($this->commandPalette->isVisible) {
                return;
            }
            $this->dismissAddress();
        }
    }

    /** Ends the sidebar's address editing and closes the command palette: Escape, a click outside, or a choice. */
    public function dismissAddress(): void
    {
        $this->addressFocused = false;
        $this->commandPalette->close();
        $this->commandPaletteVisibilityChanged();
    }

    /** Local suggestions only: this window's live tabs in the active Profile.
     * A draft is never sent to a suggestion service or another profile. */
    public function addressSuggestions(): array
    {
        $typed = trim($this->address);
        $palette = $this->commandPalette->isVisible;
        $initial = $typed === '' || !$palette && $this->address === $this->addressPrefill;
        $rows = [];
        $lead = null;
        if (!$initial) {
            $rows[] = [
                'id' => 'typed',
                'title' => $typed,
                'detail' => String(localized: 'Open or Search'),
                'host' => '',
                'symbol' => NavigationInput::isAddress($typed) ? 'link' : 'magnifyingglass',
                'favicon' => null,
            ];
        }
        $seenUrls = [];
        $order = array_reverse(array_keys($this->tabs->items));
        if ($initial) {
            $order = array_values(array_unique([
                ...array_filter($this->recentTabIds, fn(string $x) => isset($this->tabs->items[$x])),
                ...$order,
            ]));
        } // as Arc's: the last used first
        foreach ($order as $id) {
            $tab = $this->tabs->items[$id];
            if (
                $tab['profileId'] !== $this->activeProfile()
                || !$this->draftNewTab && $id === $this->tabs->selection
                || !$palette && $tab['spaceId'] !== $this->spaces->selection
            ) {
                continue;
            }
            $url = $tab['pendingUrl'] ?? $tab['url'];
            if (
                $url === 'about:blank' && $this->preview === null
                || !$initial && mb_stripos($tab['title'] . ' ' . $url, $typed) === false
            ) {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $seenUrls[$url] = true;
            $row = [
                'id' => $id,
                'title' => $tab['title'],
                'detail' => $tab['spaceId'] === $this->spaces->selection
                    ? String(localized: 'Switch to Tab')
                    : $this->spaces->get($tab['spaceId'])->name,
                'host' => $host,
                'symbol' => 'globe',
                'favicon' => $tab['favicon'],
            ];
            // For a new tab the command bar prioritizes an existing prefix
            // match. Editing an existing URL must instead prioritize typed input.
            if (
                $lead === null
                && $palette
                && $this->draftNewTab
                && !$initial
                && (mb_stripos($tab['title'], $typed) === 0 || mb_stripos($host, $typed) === 0)
            ) {
                $lead = $row;
            } elseif (count($rows) < ($palette ? 5 : 6)) {
                $rows[] = $row;
            }
        }
        $limit = $palette ? 5 : 6;
        if (!$initial && !$this->isPrivate() && count($rows) < $limit && $this->profiles->webKitWorkspace) {
            foreach ($this->webKitAddressMatches($typed) as $url => [$key, $title, $symbol]) {
                if (isset($seenUrls[$url])) {
                    continue;
                }
                $host = (string) parse_url($url, PHP_URL_HOST);
                $rows[] = [
                    'id' => $key,
                    'title' => $title,
                    'detail' => $host,
                    'host' => $title === $host ? '' : $host,
                    'symbol' => $symbol,
                    'favicon' => null,
                ];
                if (count($rows) >= $limit) {
                    break;
                }
            }
        } elseif (!$initial && !$this->isPrivate() && count($rows) < $limit) {
            foreach ($this->history->search($this->activeProfile(), $typed, $limit) as $entry) {
                if (isset($seenUrls[$entry->url])) {
                    continue;
                }
                $host = parse_url($entry->url, PHP_URL_HOST) ?: '';
                $rows[] = [
                    'id' => 'history:' . $entry->entryId,
                    'title' => $entry->title,
                    'detail' => $host !== '' ? $host : $entry->url,
                    'host' => $host,
                    'symbol' => 'clock',
                    'favicon' => null,
                ];
                if (count($rows) >= $limit) {
                    break;
                }
            }
        }
        if ($lead !== null) {
            array_unshift($rows, $lead);
        }
        return array_slice($rows, 0, $limit);
    }

    public function selectedAddressSuggestion(array $rows): ?string
    {
        $ids = array_column($rows, 'id');
        if (in_array($this->addressChoice, $ids, true)) {
            return $this->addressChoice;
        }
        return $this->commandPalette->isVisible
        || $this->address !== $this->addressPrefill && trim($this->address) !== ''
            ? $ids[0] ?? null
            : null;
    }

    public function moveAddressSuggestion(int $direction): void
    {
        $rows = $this->addressSuggestions();
        if ($rows === []) {
            return;
        }
        $index = array_search($this->selectedAddressSuggestion($rows), array_column($rows, 'id'), true);
        $this->addressChoice = $rows[max(0, min(
            count($rows) - 1,
            ($index === false ? -1 : $index) + $direction,
        ))]['id'];
    }

    public function chooseAddressSuggestion(?string $id = null): void
    {
        if (!$this->addressPanelVisible()) {
            return;
        }
        $id ??= $this->selectedAddressSuggestion($this->addressSuggestions());
        if ($id === null || $id === 'typed') {
            $this->navigate();
            return;
        }
        if ($this->profiles->webKitWorkspace && (str_starts_with($id, 'saved:') || str_starts_with($id, 'host:'))) {
            $this->chooseWebKitMatch($id);
            return;
        }
        if (str_starts_with($id, 'history:')) {
            $entry = $this->history->items[substr($id, 8)] ?? null;
            if ($entry === null || $this->isPrivate() || $entry->profileId !== $this->activeProfile()) {
                return;
            }
            $this->address = $entry->url;
            $this->navigate();
            return;
        }
        $tab = $this->tabs->items[$id] ?? null;
        if (
            $tab === null
            || $tab['profileId'] !== $this->activeProfile()
            || !$this->commandPalette->isVisible && $tab['spaceId'] !== $this->spaces->selection
        ) {
            return;
        }
        $this->dismissAddress();
        if ($tab['spaceId'] !== $this->spaces->selection) {
            $this->switchSpace($tab['spaceId']);
        }
        if ($tab['spaceId'] !== $this->spaces->selection) {
            return;
        }
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }

    public function navigate(): void
    {
        if (!$this->allowsWebNavigation()) {
            $this->rejectPreviewNavigation();
            return;
        }
        $draft = $this->address;
        $id = $this->tabs->selection;
        $new = $this->draftNewTab || $id === '';
        App::go(function () use ($draft, $id, $new): void {
            try {
                $url = $this->preview?->resolve(
                    $draft,
                    $this->searchEngine,
                    $this->siteSearches(),
                ) ?? NavigationInput::resolve($draft, $this->searchEngine, $this->siteSearches());
                if ($new) {
                    if ($url !== 'about:blank') {
                        $this->openTab($url);
                    }
                    return;
                }
                $view = $this->navigateTab($id, $url);
                if ($view !== null && $this->tabs->selection === $id) {
                    $this->addressFocused = false;
                    $this->commandPalette->close();
                    $this->commandPaletteVisibilityChanged();
                    $this->syncAddress($id);
                    $view->focus();
                }
            } catch (Throwable $e) {
                if ($this->tabs->selection === $id) {
                    $this->report($e->getMessage());
                }
            }
        });
    }

    /** Nook's Extensions > Chrome Web Store: loads $url in the window's selected page. Nook always has one; a window
     * here can have none (a launch with no page selected), and then $url opens in a new page instead of nothing happening. */
    public function loadInSelectedTab(string $url): void
    {
        $id = $this->tabs->selection;
        if ($id === '' || !isset($this->tabs->items[$id])) {
            $this->openTab($url);
            return;
        }
        App::go(function () use ($id, $url): void {
            try {
                if (
                    $this->navigateTab($id, $url) !== null
                    && $this->tabs->selection === $id
                    && !$this->addressFocused
                ) {
                    $this->syncAddress($id);
                }
            } catch (Throwable $e) {
                if ($this->tabs->selection === $id) {
                    $this->report($e->getMessage());
                }
            }
        });
    }

    /** Back and forward in the selected tab, or in tab $id (a split pane's own toolbar). */
    public function back(?string $id = null): void
    {
        $this->navigateHistory('back', $id);
    }

    public function forward(?string $id = null): void
    {
        $this->navigateHistory('forward', $id);
    }

    public function reload(?string $id = null): void
    {
        $target = $id ?? $this->tabs->selection;
        if (
            $target !== ''
            && !isset($this->views[$target])
            && ($this->tabs->items[$target]['url'] ?? 'about:blank') !== 'about:blank'
        ) {
            $this->ensureActiveLoaded();
            return;
        }
        $this->navigateHistory('reload', $id);
    }

    public function reloadIgnoringCache(): void
    {
        $this->navigateHistory('forceReload');
    }

    public function stop(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        unset($this->autoReloads[$id]);
        $view = $this->views[$id] ?? null;
        if ($view === null) {
            if ($this->tabs->items[$id]['loading'] ?? false) {
                $this->navigationRequests[$id] = ($this->navigationRequests[$id] ?? 0) + 1;
                $this->tabs->cancelNavigation($id);
                $this->syncFavicon($id);
                $this->syncAddress($id);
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
            Logger::debug(
                'Browser stop: was loading '
                . ($wasLoading ? 'yes' : 'no')
                . ', committed URL unchanged '
                . ($before === $page->url() ? 'yes' : 'no'),
                'browser',
            );
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function zoom(int $direction): void
    {
        $tab = $this->tabs->active();
        if ($tab === null) {
            return;
        }
        $view = $this->activeView();
        $current = $tab['zoom'] ?? 1.0;
        if ($view !== null && !$view->isDestroyed()) {
            try {
                $current = $view->page()->zoomFactor();
            } catch (Throwable) {
            }
        }
        $next = self::nextZoomPreset($current, $direction);
        $this->setSiteZoomFactor($next);
        Logger::debug(
            sprintf('Browser zoom command %d: %.1f%% -> %.1f%%', $direction, $current * 100, $next * 100),
            'browser',
        );
    }

    private function navigateHistory(string $action, ?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        if ($view === null) {
            return;
        }
        try {
            $page = $view->page();
            $retry = $this->preview !== null && ($this->tabs->items[$id]['loadError'] ?? null) !== null;
            if ($retry && $this->tabs->items[$id]['loading']) {
                return;
            }
            if ($action === 'back') {
                if (!$page->canGoBack()) {
                    return;
                }
                $page->goBack();
            } elseif ($action === 'forward') {
                if (!$page->canGoForward()) {
                    return;
                }
                $page->goForward();
            } elseif (
                $retry
                && $this->preview->browsing()
                && ($this->tabs->items[$id]['loadError']['kind'] ?? null) === 'terminated'
                && str_starts_with($this->tabs->items[$id]['url'], 'https://')
            ) {
                // Explicit recovery only. Never use the failed or pending destination.
                $page->loadURL(WebKitPreview::destination($this->tabs->items[$id]['url']));
            } elseif ($retry && $page->url() === '') {
                $this->preview->loadInitial($view);
            } elseif ($action === 'forceReload') {
                $page->reloadIgnoringCache();
            } else {
                $page->reload();
            }
            $this->tabs->update($id, ['loading' => $retry || $page->url() !== 'about:blank', 'loadCommitted' => false]);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Close Tab targets the surface that owned the command, not whatever the next turn selects. */
    public function requestCloseTab(): void
    {
        $id = $this->tabs->selection;
        $generation = $this->commandPalette->generation;
        $draft = $this->draftNewTab;
        App::later(function () use ($id, $generation, $draft): void {
            if (
                $this->closed
                || $this->window?->isDestroyed()
                || $this->tabs->selection !== $id
                || $this->commandPalette->generation !== $generation
                || $this->draftNewTab !== $draft
                || $this->preview !== null && !$this->canUseWorkspaceCommands()
            ) {
                return;
            }
            if ($draft) {
                $this->dismissAddress();
            } elseif ($id !== '') {
                $this->closeTab($id);
            }
        });
    }

    public function closeTab(string $id): void
    {
        $this->removeTab($id, false);
    }

    private function removeTab(string $id, bool $moved): void
    {
        if (!isset($this->tabs->items[$id]) || !$moved && !$this->mayCloseDownloads($id)) {
            return;
        }
        try {
            $closing = $this->tabs->items[$id];
            $wasSelected = $this->tabs->selection === $id;
            $this->retirePeekFromTab($id);
            if ($this->passwordPrompt !== null && $this->passwordPrompt['tabId'] === $id) {
                $this->dismissPasswordPrompt();
            }
            ($this->views[$id] ?? null)?->destroy();
            unset(
                $this->views[$id],
                $this->pendingExports[$id],
                $this->webKitTransfers[$id],
                $this->webKitCapture[$id],
                $this->topColorStops[$id],
                $this->iconRequests[$id],
                $this->navigationRequests[$id],
                $this->tabLastActive[$id],
                $this->sleepableVisits[$id],
                $this->tabPreviews[$id],
                $this->selectedTabIds[$id],
                $this->autoReloads[$id],
                $this->rendererCrashes[$id],
                $this->tabHistory[$id],
                $this->pendingHistory[$id],
            );
            $this->recentTabIds = array_values(array_filter($this->recentTabIds, static fn(string $x) => $x !== $id));
            if ($this->splitLeftId === $id || $this->splitRightId === $id) {
                $survivor = $this->splitLeftId === $id ? $this->splitRightId : $this->splitLeftId;
                $this->clearSplit();
                if ($wasSelected && $survivor !== null && isset($this->tabs->items[$survivor])) {
                    $this->tabs->selection = $survivor;
                }
            }
            unset($this->automaticPiP[$id], $this->translatedOriginals[$id]);
            $this->tabs->remove($id);
            if ($this->privateOwner !== null && $this->tabs->items === []) {
                $this->endPrivateBrowsing();
                return;
            }
            $closedUrl = $closing['pendingUrl'] ?? $closing['url'];
            if (
                !$moved
                && $this->privateOwner === null
                && $closing['savedId'] === null
                && $closedUrl !== 'about:blank'
                && ($this->preview === null || $this->canRememberWebKitTab($closing))
            ) {
                $this->closedTabs[] = [
                    'key' => $id,
                    'profileId' => $closing['profileId'],
                    'spaceId' => $closing['spaceId'],
                    'url' => $closedUrl,
                    'title' => $closing['title'],
                ];
                if (count($this->closedTabs) > 50) {
                    array_shift($this->closedTabs);
                }
                $this->updateClosedMenu();
                if ($this->preview === null && !$this->isPrivate()) {
                    try {
                        $this->profiles->archive()->record(
                            $closing['profileId'],
                            $closing['spaceId'],
                            $closedUrl,
                            $closing['title'],
                        );
                    } catch (Throwable) {
                    }
                }
            }
            if ($wasSelected) {
                $this->selectionChanged();
            } else {
                $this->persistSession();
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    private function titled(string $id, string $title): void
    {
        if ($this->preview !== null) {
            if ($this->preview->browsing()) {
                $title = trim(
                    preg_replace('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', ' ', mb_substr($title, 0, 512)) ?? '',
                );
            }
            $this->tabs->titleChanged($id, $title);
            $tab = $this->tabs->items[$id] ?? null;
            if (
                $this->profiles->webKitWorkspace
                && !$this->isPrivate()
                && $tab !== null
                && $tab['loadCommitted']
                && $tab['pendingUrl'] === null
                && self::restorableWebKitURL($tab['url'])
            ) {
                $this->history->updateTitle($tab['profileId'], $tab['url'], $title);
            }
            return;
        }
        $this->tabs->titleChanged($id, $title);
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab !== null && !$this->isPrivate() && $tab['url'] !== 'about:blank') {
            $this->history->updateTitle($tab['profileId'], $tab['url'], $title);
        }
        $this->persistSession(); // a Favorite or pinned page's tab too: open at quit, it is open again
    }

    private function navigated(string $id, string $url): void
    {
        $this->retirePeekFromTab($id);
        unset($this->tabPreviews[$id]);
        if ($this->preview !== null && $this->tabs->selection === $id) {
            $this->closeReader();
        }
        if ($this->find->visible && $this->find->tab === $id) {
            $this->find->invalidate();
            $this->updateFindMenu();
        }
        if ($this->preview !== null) {
            if (($this->toast['tabId'] ?? null) === $id) {
                $this->dismissToast();
            }
            if ($this->preview->browsing() && $url !== 'about:blank') {
                $this->iconRequests[$id] = ($this->iconRequests[$id] ?? 0) + 1;
                $this->tabs->update($id, [
                    'secureContent' => null,
                    'titleIsFallback' => true,
                    'favicon' => null,
                    'faviconOrigin' => FaviconCache::origin($url),
                ]);
                $this->tabs->commit($id, $url);
                if (
                    $this->profiles->webKitWorkspace
                    && !$this->isPrivate()
                    && isset($this->tabs->items[$id])
                    && self::restorableWebKitURL($url)
                ) {
                    $this->history->recordVisit($this->tabs->items[$id]['profileId'], $url);
                }
                $this->syncAddress($id);
                return;
            }
            // The fixture is the document, not CEF's transient initial blank.
            $this->tabs->update($id, ['loadCommitted' => true, 'showWeb' => true, 'loadError' => null]);
            return;
        }
        $url = BrowserTabs::withoutPdfToolbarParameter($url);
        if (!$this->isPrivate()) {
            BrowserCrashGuard::committed($url);
        }
        unset($this->permissionWaits[$id], $this->autoReloads[$id]); // the engine withdrew what the old document asked; a page that loaded is no error page
        $this->tabs->commit($id, $url);
        $this->recordTabHistory($id);
        if (
            ($saved = $this->tabs->items[$id]['savedId'] ?? null) !== null
            && isset($this->tabHistory[$id])
            && isset($this->saved->items[$saved])
        ) {
            try {
                $this->saved->setHistory($saved, $this->tabHistory[$id]);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
        $this->syncFavicon($id);
        if ($url !== 'about:blank') {
            $this->applySavedZoom($id, $url);
        }
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab !== null && !$this->isPrivate() && $url !== 'about:blank') {
            $this->history->recordVisit($tab['profileId'], $url, $tab['titleIsFallback'] ? '' : $tab['title']);
        }
        $this->persistSession(); // a Favorite or pinned page's tab too: open at quit, it is open again
        if ($id === $this->tabs->selection && $this->isCurrentPagePdf()) {
            $this->revealPdfControls();
        } // PageSession.pdfLoadStateChanged: a PDF loaded shows its controls
        Logger::debug("Browser $id document committed (" . ($url === 'about:blank' ? 'blank' : 'web') . ')', 'browser');
        $this->syncAddress($id);
    }

    /**
     * The color along the page's top edge as drawn, which a split pane's toolbar takes, as Arc's, read for the tabs in the split
     * alone: reading it keeps Chromium drawing the page (its screencast), which cost a page 42% of a core idle when every tab did.
     */
    private function syncTopColor(): void
    {
        if ($this->preview !== null) {
            return;
        }
        $want = [];
        foreach ([$this->splitLeftId, $this->splitRightId] as $id) {
            if ($id !== null && isset($this->views[$id])) {
                $want[$id] = true;
            }
        }
        foreach ($this->topColorStops as $id => $stop) {
            if (isset($want[$id])) {
                continue;
            }
            if (isset($this->views[$id]) && !$this->views[$id]->isDestroyed()) {
                $stop();
            }
            unset($this->topColorStops[$id]);
        }
        foreach (array_keys($want) as $id) {
            if (isset($this->topColorStops[$id])) {
                continue;
            }
            $weak = new BrowserPageOwner($this->siblings, $id);
            $this->topColorStops[$id] = $this->views[$id]->page()->on('topColorChanged', static function (
                int $color,
            ) use ($weak, $id): void {
                $weak->get()?->topColorChanged($id, $color);
            });
        }
    }

    private function topColorChanged(string $id, int $color): void
    {
        $this->tabs->update($id, ['topColor' => $color]);
        Logger::debug(sprintf("Browser $id top color #%06x", $color), 'browser');
    }

    /** The tab's back list and page as the session keeps them, read from Chromium as a page commits. */
    private function recordTabHistory(string $id): void
    {
        $view = $this->views[$id] ?? null;
        if (
            $this->isPrivate()
            || $view === null
            || $view->isDestroyed()
            || $view->engine() !== \MyPHP\WebEngine::Chromium
        ) {
            return;
        } // only Chromium tells its history
        $h = $view->page()->navigationHistory();
        Logger::debug("Browser $id back list read: " . count($h['entries']) . " entries, at {$h['index']}", 'browser');
        if ($h['index'] < 0) {
            return;
        }
        $from = max(0, $h['index'] - self::HISTORY_KEPT);
        $entries = array_map(
            static fn(array $e): array => ['url' => $e['url'], 'title' => mb_substr($e['title'], 0, 512)],
            array_slice($h['entries'], $from, $h['index'] - $from + 1),
        );
        $this->tabHistory[$id] = json_encode(
            ['entries' => $entries, 'index' => count($entries) - 1],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /** A session record's back list and page, null for none or one not of that shape. @return ?array{entries: list<array{url: string, title: string}>, index: int} */
    public static function sessionHistory(string $json): ?array
    {
        if ($json === '') {
            return null;
        }
        $h = json_decode($json, true);
        if (
            !is_array($h)
            || !is_int($h['index'] ?? null)
            || !is_array($h['entries'] ?? null)
            || !array_is_list($h['entries'])
        ) {
            return null;
        }
        foreach ($h['entries'] as $e) {
            if (!is_string($e['url'] ?? null) || !is_string($e['title'] ?? null)) {
                return null;
            }
        }
        return (
            $h['index'] >= 0 && $h['index'] < count($h['entries'])
                ? ['entries' => $h['entries'], 'index' => $h['index']]
                : null
        );
    }

    private function addressChanged(string $id, string $url): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        $page = $view->page();
        if ($this->preview !== null) {
            // KVO reports the current history item, not a second document.
            // Do not let a queued address overwrite a pending host command.
            if (
                !$this->preview->browsing()
                || !str_starts_with($url, 'https://')
                || $page->url() !== $url
                || isset($this->tabs->items[$id]['pendingUrl'])
            ) {
                return;
            }
            if (($this->linkOffer['tab'] ?? null) === $id) {
                $this->linkOffer = null;
            }
            $this->tabs->addressChanged($id, $url);
        } else {
            $this->tabs->addressChanged($id, BrowserTabs::withoutPdfToolbarParameter($url));
            $this->syncFavicon($id);
        }
        $this->tabs->update($id, ['back' => $page->canGoBack(), 'forward' => $page->canGoForward()]);
        $this->syncAddress($id);
        Logger::debug("Browser $id main-frame address changed", 'browser');
    }

    private function loading(string $id, bool $loading, bool $back, bool $forward): void
    {
        if ($loading && ($this->webKitMedia['tab'] ?? null) === $id) {
            $this->webKitMediaVisible = false;
            $this->webKitMedia = [];
        }
        if ($loading && $this->padDrag?->id === $id) {
            $this->padDrag = null;
        }
        if ($loading && ($this->padTransfer[2] ?? null) === $id) {
            $this->padTransfer = null;
        }
        if ($loading && ($this->linkOffer['tab'] ?? null) === $id) {
            $this->linkOffer = null;
        }
        $changes = ['loading' => $loading, 'back' => $back, 'forward' => $forward];
        if ($loading && !($this->tabs->items[$id]['loading'] ?? true)) {
            $changes['loadCommitted'] = false;
            unset($this->sleepableVisits[$id]);
        } // a load the page started itself
        $this->tabs->update($id, $changes);
        Logger::debug("Browser $id loading " . ($loading ? 'started' : 'ended'), 'browser');
    }

    private function finished(string $id): void
    {
        $view = $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        $page = $view->page();
        // Only a commit changes the document used by the view. In particular,
        // a canceled load may still deliver a finish callback.
        $this->tabs->update($id, [
            'loading' => $page->isLoading(),
            'back' => $page->canGoBack(),
            'forward' => $page->canGoForward(),
            'zoom' => $page->zoomFactor(),
        ]);
        Logger::debug("Browser $id main frame finished", 'browser');
        if ($this->profiles->webKitWorkspace && count($this->views) > WebKitPreview::LIVE_TARGET) {
            App::later(fn() => $this->trimWebKitViews());
        }
        if ($this->backgroundLoading === $id && !$page->isLoading()) {
            App::later(fn() => $this->backgroundLoadEnded($id));
        }
        $this->syncAddress($id);
        if ($this->preview === null) {
            $this->applyBoostsToTab($id);
            $this->applyCosmeticBlockerToTab($id);
        }
        if (
            $this->find->visible
            && $this->find->tab === $id
            && $this->tabs->selection === $id
            && $this->find->query !== ''
        ) {
            $this->searchFind();
        }
    }

    private function failed(string $id, LoadError $e): void
    {
        if ($this->preview !== null) {
            $this->previewLoadFailed($id, $e);
            return;
        }
        if ($this->backgroundLoading === $id) {
            App::later(fn() => $this->backgroundLoadEnded($id));
        }
        $page = ($this->views[$id] ?? null)?->page();
        $loading = $page?->isLoading() ?? false;
        // An older aborted request can arrive while its replacement is loading.
        if (!$loading || $e->getCode() !== -3 || ($this->tabs->items[$id]['pendingUrl'] ?? null) === $e->url) {
            $this->tabs->cancelNavigation($id);
            $this->syncFavicon($id);
        }
        $this->tabs->update($id, ['loading' => $loading]);
        $this->syncAddress($id);
        if ($e->getCode() === -3) {
            return;
        } // canceled navigation: retain the committed page
        $failedUrl = $e->url !== ''
            ? $e->url
            : $this->tabs->items[$id]['pendingUrl'] ?? $this->tabs->items[$id]['url'] ?? '';
        $classified = BrowserTabs::classifyLoadError($e->getCode(), $failedUrl, $e->description);
        $this->tabs->update($id, ['loadError' => $classified]);
        Logger::warn("Browser $id page load failed: {$classified['name']} ({$e->getCode()})", 'browser'); // the error, not the address
        $this->scheduleAutoReload($id, $e->getCode(), $failedUrl);
    }

    /**
     * An error page loads itself again, as Chrome's does (NetErrorAutoReloader): after AUTO_RELOAD_DELAYS, the count kept while its
     * reloads end in the same error, and begun again for any other. A load, a stop or a closed tab ends it.
     */
    private function scheduleAutoReload(string $id, int $code, string $url): void
    {
        $was = $this->autoReloads[$id] ?? null;
        unset($this->autoReloads[$id]);
        if (!BrowserTabs::autoReloads($code, $url)) {
            return;
        }
        $count =
            $was !== null && $was['reloading'] && $was['url'] === $url && $was['code'] === $code ? $was['count'] : 0;
        $this->armAutoReload($id, [
            'url' => $url,
            'code' => $code,
            'count' => $count,
            'token' => ++$this->autoReloadToken,
            'reloading' => false,
        ]);
    }

    /** @param array{url:string,code:int,count:int,token:int,reloading:bool} $entry */
    private function armAutoReload(string $id, array $entry): void
    {
        $this->autoReloads[$id] = $entry;
        $weak = WeakReference::create($this);
        $token = $entry['token'];
        App::after(BrowserTabs::autoReloadDelay($entry['count']), static function () use ($weak, $id, $token): void {
            $weak->get()?->autoReload($id, $token);
        });
    }

    private function autoReload(string $id, int $token): void
    {
        $entry = $this->autoReloads[$id] ?? null;
        if ($this->closed || $entry === null || $entry['token'] !== $token) {
            return;
        }
        $error = $this->tabs->items[$id]['loadError'] ?? null;
        if ($error === null) {
            unset($this->autoReloads[$id]);
            return;
        }
        // Chrome's timer waits while the page is hidden: this one looks again after the same delay.
        if ($this->tabs->selection !== $id || $this->window === null || !$this->window->isVisible()) {
            $this->armAutoReload($id, $entry);
            return;
        }
        Logger::debug(
            "Browser $id error page loads again (#" . ($entry['count'] + 1) . ", {$entry['code']})",
            'browser',
        );
        try {
            $this->navigateTab($id, $entry['url']);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return;
        }
        // The error stays on screen until the reload commits a page, as Chrome keeps its error page.
        $this->tabs->update($id, ['loadError' => $error]);
        $this->autoReloads[$id] = ['count' => $entry['count'] + 1, 'reloading' => true] + $entry;
    }

    /**
     * A tab's page process ended (Nook's PageSession.webViewWebContentProcessDidTerminate): a tab no window shows is unloaded, to
     * load again when chosen, instead of starting a process in the background, often the system taking memory back; a shown one
     * loads again after 2, 4, 6, then 8 seconds, as an immediate reload starts the new process into the state that ended the last
     * one; after 4 in 30 seconds it is left so, Reload trying again. Crashes 30 seconds apart, or with the system's wake between
     * them, begin a new burst.
     */
    private function rendererGone(string $id, string $reason): void
    {
        unset($this->pendingExports[$id], $this->webKitTransfers[$id], $this->webKitCapture[$id]);
        if (($this->linkOffer['tab'] ?? null) === $id) {
            $this->linkOffer = null;
        }
        $view = $this->views[$id] ?? null;
        if ($this->closed || $view === null || !isset($this->tabs->items[$id])) {
            return;
        }
        $now = hrtime(true) / 1e9;
        if ($this->find->visible && $this->find->tab === $id) {
            $this->closeFind(false);
        }
        if ($this->preview !== null) {
            if (($this->toast['tabId'] ?? null) === $id) {
                $this->dismissToast();
            }
            $this->tabs->cancelNavigation($id);
            // A background tab must not interrupt the foreground window.
            // Keep the view and its store, but only remount it on a new commit.
            $this->tabs->update($id, [
                'loading' => false,
                'loadCommitted' => false,
                'showWeb' => false,
                'loadError' => WebKitPreview::PROCESS_ERROR,
            ]);
            return;
        }
        $last = $this->rendererCrashes[$id] ?? null;
        $count = BrowserTabs::crashCount($last['at'] ?? null, $last['count'] ?? 0, $now, self::$wokeAt);
        $this->rendererCrashes[$id] = ['count' => $count, 'at' => $now];
        Logger::error("Browser $id page process ended ($reason), crash #$count in its burst", 'browser');
        $this->tabs->update($id, ['loading' => false]);
        if (!$this->shows($id) && !$this->shownElsewhere($id) && $this->unloadTab($id)) {
            return;
        }
        if ($count > BrowserTabs::CRASH_RELOADS) {
            Logger::error("Browser $id: giving up after $count crashes", 'browser');
            return;
        }
        $weak = WeakReference::create($this);
        App::after(BrowserTabs::crashReloadDelay($count), static function () use ($weak, $id, $view): void {
            $weak->get()?->reloadGone($id, $view);
        });
    }

    /** Loads a page whose process ended again, unless its view went meanwhile (closed, unloaded). */
    private function reloadGone(string $id, WebView $view): void
    {
        if ($this->closed || ($this->views[$id] ?? null) !== $view || $view->isDestroyed()) {
            return;
        }
        $url = $view->page()->url();
        // Reload does nothing when the process ended before any page committed.
        if ($url === '' || $url === 'about:blank') {
            $this->navigateTab($id, (string) ($this->tabs->items[$id]['url'] ?? 'about:blank'));
            return;
        }
        $view->page()->reload();
    }

    /** Native Window::closed follows CEF page acknowledgements. Discard
     * private state regardless of any callbacks still holding this object. */
    public function windowClosed(): void
    {
        if ($this->idleTimer !== null) {
            App::cancelTimer($this->idleTimer);
            $this->idleTimer = null;
        }
        $this->websiteData->dismiss();
        $this->privateWorkspace?->endPrivateBrowsing();
        $this->saveWebKitWorkspace();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->finishSidebarResize();
        $others = $this->otherWindows();
        if ($others !== []) {
            // The tabs stay, the other windows' (Nook's WebViewCoordinator.cleanupWindow): the pages this window held went with it,
            // and their tabs load again where they are chosen, their back lists kept. This window lets go of what it shared.
            foreach (array_keys($this->views) as $id) {
                $view = $this->views[$id];
                if ($view->isDestroyed() || $view->window() === $this->window) {
                    unset($this->views[$id], $this->topColorStops[$id], $this->navigationRequests[$id]);
                    if (($h = self::sessionHistory($this->tabHistory[$id] ?? '')) !== null) {
                        $this->pendingHistory[$id] = $h;
                    }
                    if (isset($this->tabs->items[$id])) {
                        $this->tabs->update($id, [
                            'showWeb' => false,
                            'loading' => false,
                            'back' => false,
                            'forward' => false,
                        ]);
                    }
                }
            }
            if (!App::quitting() && $this->windowKey !== '') { // a window closed while others stay is gone; quitting, every window opens again
                try {
                    $this->profiles->sessionWindows()->remove($this->windowKey);
                } catch (Throwable) {
                    Logger::warn('Browser could not forget the window', 'browser');
                }
            }
            $this->siblings = array_values(array_filter(
                $this->siblings,
                fn(WeakReference $r) => ($s = $r->get()) !== null && $s !== $this,
            ));
            foreach (self::SHARED as $name) {
                $value = $this->$name;
                unset($this->$name);
                $this->$name = $value;
            }
            $this->tabs->detach();
            $this->closed = true;
            $this->window = null; // the others see it gone before they look again
            foreach ($others as $s) {
                $s->siblingTabsChanged();
            }
        } else {
            $this->persistSession();
        }
        $this->stopBackgroundLoads(null);
        $this->closed = true;
        $this->window = null;
        $this->views = [];
        $this->iconRequests = [];
        $this->navigationRequests = [];
        $this->selectedBySpace = [];
        $this->closedTabs = [];
        $this->tabLastActive = [];
        $this->sleepableVisits = [];
        $this->clearTabPreviews();
        $this->addressMatches = [];
        $this->recentTabIds = [];
        $this->selectedTabIds = [];
        $this->tabSwitcher = null;
        $this->toast = null;
        ++$this->toastGen;
        $this->dialog->closeDialog();
        $this->zoomBubbleVisible = false;
        ++$this->zoomBubbleGen;
        $this->hoverStatusUrl = '';
        $this->hoverSidebarVisible = false;
        $this->siteSettingsVisible = false;
        $this->siteSettingsPermissions = [];
        $this->privateZoomLevels = [];
        $this->clearSplit();
        $this->dismissPeek();
        $this->sessionBlockedBypass = [];
        $this->boostEditorVisible = false;
        $this->aiSidebarVisible = false;
        $this->aiMessages = [];
        $this->aiApiKey = '';
        $this->pendingExtensionConsent = null;
        $this->closeExtensionPopup();
        $this->linkPreview = null;
        $this->lookupResult = null;
        $this->lookupLoading = false;
        $this->privacyCleanupVisible = false;
        $this->cookieInspectorVisible = false;
        $this->organizePreview = null;
        $this->lastOrganizeUndo = null;
        $this->activeNoteId = null;
        $this->easelLiveStroke = [];
        $this->easelLiveShape = null;
        $this->easelImages = [];
        $this->translatedOriginals = [];
        $this->tabs->items = [];
        $this->tabs->selection = '';
        if ($others === []) {
            $this->favicons->clear();
            $this->downloads->items = [];
        } // the other windows' still
        $this->savedImages = [];
        $this->downloadIcons = [];
        $this->previewingDownload = null;
        ++$this->downloadPreviewGen;
        $this->recordedDownloads = [];
        $this->historyVisible = false;
        $this->historyQuery = '';
        $this->historySection = 'history';
        $this->historyShown = 100;
        $this->historyReturnTabId = '';
        $this->historySelectedIds = [];
        $this->historySearchFocused = false;
        $this->historyHover = '';
        $this->historyNavHover = '';
        $this->historySidebarHovered = false;
        $this->libraryVisible = false;
        $this->libraryDrag = null;
        $this->libraryPageGone();
        $this->cancelRename();
        $this->clearDragIndicators();
        if ($this->unsubscribeUpdater !== null) {
            ($this->unsubscribeUpdater)();
            $this->unsubscribeUpdater = null;
        }
        $this->address = '';
        $this->error = '';
        $this->showError = false;
        $this->spaceHeaderHovered = false;
        $this->addressHovered = false;
        $this->newTabHovered = false;
        $this->draftNewTab = false;
        $this->commandPalette->close();
        $this->paletteSearchFocused = false;
        $this->find->query = '';
        $this->find->visible = false;
        $this->private?->close();
    }

    /**
     * Tells the user an action failed, in an alert titled $message: a message of the catalogs, said in the app's language. Any
     * other text, an error not written for the user (a period ends those that are), is logged and said as the system says an
     * error it has no words for.
     */
    private function report(string $message): void
    {
        if (in_array($message, \Locales::$catalog->keys(), true)) {
            Logger::warn('Browser action failed', 'browser'); // the message names no address and nothing typed
        } else {
            Logger::warn("Browser action failed: $message", 'browser');
            $message = 'The operation couldn’t be completed.';
        }
        $this->error = $message;
        $this->showError = true;
    }
}
