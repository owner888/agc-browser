<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\{App, CloseEvent, Dialog, Logger, Menu, MenuItem, MessageOptions, Window, WindowOptions};
use MyPHP\Plugins\Chromium\PrivateProfile;
use MyPHP\UI\Content;

/** Regular browser windows sharing one tree of tabs (Nook's TabsController), and independent ephemeral private windows.
 * Menu commands are bound to the window that owned the click, not a global tab. */
final class BrowserApplication
{
    /** @var array<int,BrowserState> */
    private array $windows = [];
    private ?BrowserState $regular = null;
    private ?int $lastActive = null;
    private bool $hibernationScheduled = false;
    private ?BrowserSettings $settings = null;
    private ?BrowserFilterLists $filterLists = null;

    public function __construct(
        private readonly BrowserProfiles $profiles,
        private readonly bool $fixture = false,
        private readonly ?BrowserBundledBlocker $bundledBlocker = null,
    ) {}

    private function filterLists(): BrowserFilterLists
    {
        if ($this->filterLists === null) {
            $this->filterLists = new BrowserFilterLists();
            $this->filterLists->loadFromCache(
                App::path(\MyPHP\PathName::UserData) . '/FilterLists',
                $this->profiles->enabledFilterLists(),
            );
        }
        return $this->filterLists;
    }

    public function active(?Window $window = null): ?BrowserState
    {
        if ($window !== null) {
            return $this->windows[spl_object_id($window)] ?? null;
        }
        $focused = Window::focused();
        if ($focused !== null && isset($this->windows[spl_object_id($focused)])) {
            return $this->windows[spl_object_id($focused)];
        }
        return $this->lastActive === null ? null : $this->windows[$this->lastActive] ?? null;
    }

    /** The regular window last used, brought forward; a new one when none is open. */
    public function openRegular(): BrowserState
    {
        if ($this->regular?->window !== null && !$this->regular->window->isDestroyed()) {
            $this->regular->window->focus();
            return $this->regular;
        }
        return $this->newWindow();
    }

    /** File › New Window: another regular window beside those open, sharing their tabs, as Nook's and Arc's. It opens on
     * the space of the window it comes from, no page chosen, the Command Palette open, as Arc's new window. */
    public function newWindow(bool $restoring = false): BrowserState
    {
        $beside = $this->regular?->window !== null && !$this->regular->window->isDestroyed() ? $this->regular : null;
        $state = new BrowserState(
            $this->profiles,
            skipOnboarding: $this->fixture || $beside !== null,
            sibling: $beside,
            filterLists: $this->filterLists(),
            bundledBlocker: $this->bundledBlocker,
        );
        $state->claimWindowRecord(); // a saved window's, opening again as it was (Nook's TabsController.attach)
        $this->attach($state);
        $this->regular = $state;
        if ($beside !== null && !$restoring) {
            $state->startNewWindow();
        }
        return $state;
    }

    /** Nook's BrowserManager.restoreSavedWindows: at launch, after the first window, a window for every saved one no open window
     * has, each as it was; with session restore off they are forgotten. Returns the windows opened. @return list<BrowserState> */
    public function restoreWindows(): array
    {
        $windows = $this->profiles->sessionWindows();
        $claimed = array_map(
            static fn(BrowserState $s) => $s->windowKey,
            array_filter($this->windows, static fn(BrowserState $s) => $s->windowKey !== ''),
        );
        $left = array_values(array_diff(array_keys($windows->items), $claimed));
        if ($this->regular === null || !$this->regular->restoreSession) {
            foreach ($left as $key) {
                $windows->remove($key);
            }
            return [];
        }
        $opened = [];
        foreach ($left as $_) {
            $opened[] = $this->newWindow(restoring: true);
        }
        return $opened;
    }

    /** Call in a Fiber because a new private CEF context initializes asynchronously. */
    public function openPrivate(): BrowserState
    {
        $context = PrivateProfile::create();
        try {
            $state = new BrowserState(BrowserProfiles::memory(), $context, filterLists: $this->filterLists());
            $this->attach($state);
            return $state;
        } catch (\Throwable $e) {
            $context->close();
            throw $e;
        }
    }

    public function openPrivateFromMenu(): void
    {
        try {
            $this->openPrivate();
        } catch (\Throwable $e) {
            Logger::warn('Browser private window creation failed', 'browser');
            Dialog::message(new MessageOptions(
                parent: $this->active()?->window,
                type: 'warning',
                title: String(localized: 'Private Window Unavailable'),
                message: String(localized: 'Could not create a separate private browsing context.'),
            ));
        }
    }

    /** Handles opt-in agc-browser:// launcher URLs (ref: Nook nook://). Disabled until enabled in Settings > Links. */
    public function handleLauncherUrl(string $raw, ?BrowserState $targetState = null): bool
    {
        if (!$this->profiles->allowLauncherUrls()) {
            return false;
        }
        $cmd = BrowserRouting::parseLauncherUrl($raw);
        if ($cmd === null) {
            return false;
        }
        $state = $targetState ?? $this->regular;
        if ($state === null || $state->window?->isDestroyed()) {
            $state = $targetState ?? $this->openRegular();
        }
        $explicitSpace = ($cmd['space'] ?? '') !== '' ? $state->findSpaceByNameOrId($cmd['space']) : null;
        if ($cmd['action'] === 'space') {
            if ($explicitSpace === null) {
                return false;
            }
            $state->switchSpace($explicitSpace);
            $state->window?->focus();
            return true;
        }
        if ($cmd['action'] === 'search') {
            if ($explicitSpace !== null) {
                $state->switchSpace($explicitSpace);
            }
            $url = NavigationInput::resolve($cmd['query'], $state->searchEngine, $state->siteSearches());
            $state->openTab($url, true);
            $state->window?->focus();
            return true;
        }
        // action === 'open'
        $url = $cmd['url'];
        if ($explicitSpace === null && $state->routeUrl($url, false)) {
            $state->window?->focus();
            return true;
        }
        if ($explicitSpace !== null) {
            $state->switchSpace($explicitSpace);
        }
        if ($cmd['reuse'] ?? false) {
            foreach ($state->tabs->items as $tid => $row) {
                if ($row['spaceId'] === $state->spaces->selection && ($row['pendingUrl'] ?? $row['url']) === $url) {
                    $state->tabs->selection = $tid;
                    $state->selectionChanged();
                    $state->window?->focus();
                    return true;
                }
            }
        }
        if ($explicitSpace === null && $this->profiles->externalLinksInMiniWindow() && $targetState === null) {
            return $this->openMiniWindow($url) !== null;
        }
        $state->openTab($url, true);
        $state->window?->focus();
        return true;
    }

    /** External Mini Window (ref: Nook ExternalMiniWindowManager): compact standalone window for an external URL with one-click adopt into Space. */
    public function openMiniWindow(string $url, ?string $targetSpaceId = null): ?BrowserState
    {
        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $state = new BrowserState(
            $this->profiles,
            filterLists: $this->filterLists(),
            bundledBlocker: $this->bundledBlocker,
        );
        $state->miniMode = true;
        $state->visibility = \NavigationSplitViewVisibility::detailOnly;
        $state->tabs->add($url, true, $state->activeProfile(), $state->spaces->selection);
        $state->onAdoptMini = function (string $adoptUrl, ?string $spaceId) use ($state, $targetSpaceId): void {
            $dest = $this->regular;
            if ($dest === null || $dest->window?->isDestroyed()) {
                $dest = $this->openRegular();
            }
            $sp = $spaceId ?? $targetSpaceId;
            if ($sp !== null && isset($dest->spaces->items[$sp])) {
                $dest->switchSpace($sp);
            }
            $dest->openTab($adoptUrl, true);
            $dest->window?->focus();
            $state->window?->close();
        };
        $this->attach($state);
        return $state;
    }

    /** M6.2: Broadcasts Space/Pinned/Note mutations to all other live regular windows immediately. */
    public function broadcastWorkspaceChange(?BrowserState $source = null): void
    {
        foreach ($this->windows as $state) {
            if ($state !== $source && !$state->isPrivate()) {
                $state->syncFromSiblingWindow();
            }
        }
    }

    private function attach(BrowserState $state): void
    {
        // Empty spaces are idle chrome; a URL submission makes the first tab.
        $state->selectionChanged();
        $title = $state->miniMode
            ? String(localized: 'AGC Browser — Mini')
            : (
                $state->isPrivate()
                    ? String(localized: 'AGC Browser — Private')
                    : ($this->fixture ? 'AGC Browser — Profile Fixture' : 'AGC Browser')
            );
        $state->onShortcutsChanged = fn() => App::setMenu($this->menu());
        $state->onWorkspaceMutated = fn(BrowserState $src) => $this->broadcastWorkspaceChange($src);
        $state->onOpenPasswords = fn(?string $host = null) => $this->openPasswordManager($host);
        // A saved window opens where it was when it closed. Made there, not moved after: moving it draws it at once (setFrame:display:),
        // and its first frame tells 'readyToShow' only once, before the listeners below would hear it.
        $f = $state->restoredFrame;
        $window =
            $state->window = new Window(new WindowOptions(
                title: $title,
                width: $f?->width ?? ($state->miniMode ? 680 : 1200),
                height: $f?->height ?? ($state->miniMode ? 560 : 720),
                x: $f?->x ?? 0,
                y: $f?->y ?? 0,
                minWidth: 470,
                minHeight: 382,
                content: Content::file(__DIR__ . '/../view.php', $state),
            ));
        $id = spl_object_id($window);
        $this->windows[$id] = $state;
        $this->lastActive = $id;
        $window->on('close', static function (CloseEvent $event) use ($state): void {
            if (!$state->mayCloseDownloads()) {
                $event->cancel();
                return;
            }
            $state->windowClosing(); // its pages other windows show move there before it destroys them
        });
        $window->on('focus', function () use ($id, $state): void {
            $this->lastActive = $id;
            $this->refreshMenus($state);
            if (!$state->isPrivate() && !$state->miniMode) {
                $this->regular = $state;
            } // the regular window last used: the Dock and links come back to it
            Logger::debug('Browser window became key', 'browser');
        });
        // Its record follows the frame, once the window settles (Nook's TabsController.mirror on the window's frame).
        $window->on('resize', static function () use ($state): void {
            $state->frameChanged();
        });
        $window->on('move', static function () use ($state): void {
            $state->frameChanged();
        });
        // Nook's LibrarySwipeSurfaceView stops tracking when its window resigns key. Without this a gesture that loses its end event would leave the Library half open until the idle timeout.
        $window->on('blur', static function () use ($state): void {
            $state->interruptLibrarySwipe();
        });
        $window->on('readyToShow', static function (Window $window) use ($state): void {
            Logger::debug(
                'Browser first frame ready; active='
                . (App::isActive() ? 'yes' : 'no')
                . ', key='
                . ($window->isFocused() ? 'yes' : 'no'),
                'browser',
            );
            // What PHP holds, at the first frame and a minute on (the tabs loaded): its heap, OPcache's compiled code and the JIT (M3.12's memory).
            Logger::debug(self::phpMemory(), 'browser');
            App::after(60.0, static function (): void {
                Logger::debug(self::phpMemory(), 'browser');
            });
            if (!$state->isPrivate()) {
                App::later(static fn() => App::go(function () use ($state): void {
                    $state->prepareSavedIcons();
                    if (!$state->restoreAfterCrash()) {
                        $state->ensureActiveLoaded();
                        $state->startBackgroundLoads();
                    }
                    $state->showProfileResetResult();
                }));
            }
        });
        $window->on('closed', function () use ($id, $state): void {
            unset($this->windows[$id]);
            if ($this->regular === $state) {
                $this->regular = $state->otherWindows()[0] ?? null;
            }
            if ($this->lastActive === $id) {
                $this->lastActive = array_key_last($this->windows);
            }
            try {
                $state->windowClosed();
            } catch (\Throwable $e) {
                Logger::error('Browser private context close could not be acknowledged', 'browser');
            }
            $this->refreshMenus($this->active());
        });
        $this->refreshMenus($state);
        $this->scheduleHibernation();
    }

    private function scheduleHibernation(): void
    {
        if ($this->hibernationScheduled) {
            return;
        }
        $this->hibernationScheduled = true;
        $tick = function () use (&$tick): void {
            if ($this->windows === []) {
                $this->hibernationScheduled = false;
                return;
            }
            foreach ($this->windows as $state) {
                $state->hibernateIdleTabs();
            }
            App::after(60.0, $tick);
        };
        App::after(60.0, $tick);
    }

    private function refreshMenus(?BrowserState $state): void
    {
        if ($state !== null) {
            $state->updateFindMenu(true);
            $state->updateSavedMenu(true);
            $state->updateClosedMenu(true);
        } else {
            App::menu()?->itemById('browser-pin-tab')?->setEnabled(false);
            App::menu()?->itemById('browser-reopen-tab')?->setEnabled(false);
            foreach (['find-open', 'find-close', 'find-next', 'find-previous'] as $id) {
                App::menu()?->itemById($id)?->setEnabled(false);
            }
        }
        App::menu()
            ?->itemById('profile-reset-all')
            ?->setEnabled($state !== null && !$state->isPrivate());
        App::menu()
            ?->itemById('clear-browsing-history')
            ?->setEnabled($state !== null && !$state->isPrivate());
        App::menu()
            ?->itemById('clear-site-data')
            ?->setEnabled($state !== null);
        App::menu()
            ?->itemById('site-permissions')
            ?->setEnabled($state !== null);
    }

    /** Native menu handler, captures the owner before deferring the action. */
    public function action(Closure $action, bool $fiber = false): Closure
    {
        return function (MenuItem $item, ?Window $window) use ($action, $fiber): void {
            $state = $this->active($window);
            if ($state === null) {
                return;
            }
            App::later(static function () use ($state, $action, $fiber): void {
                if ($state->window === null || $state->window->isDestroyed()) {
                    return;
                }
                if ($fiber) {
                    App::go(static fn() => $action($state));
                } else {
                    $action($state);
                }
            });
        };
    }

    /** Builds the menu bar again: its labels are said once, as it is built, so another language builds it anew. */
    public function rebuildMenu(): void
    {
        App::setMenu($this->menu());
        $this->refreshMenus($this->active());
    }

    /** Opens Settings directly on the Passwords tab, optionally pre-filtering by host. */
    public function openPasswordManager(?string $host = null): void
    {
        $settings = $this->settings();
        if ($host !== null) {
            $target = $settings->target();
            if ($target !== null) {
                $target->passwordsQuery = $host;
            }
        }
        $settings->show('passwords');
    }

    /** The Settings window (Nook's Settings scene), one for the app; its pages change the regular window last used. */
    public function settings(): BrowserSettings
    {
        return $this->settings ??= new BrowserSettings(
            fn(): ?BrowserState => (
                $this->regular
                ?? array_values(array_filter($this->windows, static fn(BrowserState $s) => !$s->isPrivate()))[0]
                ?? null
            ),
        );
    }

    /** The actual product menu, also exercised by the isolated lifecycle test. */
    public function menu(): Menu
    {
        $k = fn(string $id): string => $this->profiles->shortcutFor($id);
        $settings = new MenuItem(
            String(localized: 'Settings…'),
            fn() => App::later(function (): void {
                $settings = $this->settings();
                $target = $settings->target();
                if ($target === null) {
                    $settings->show(); // The app menu also exists with no browser window.
                    return;
                }
                $target->presentSettings($settings->show(...));
            }),
            BrowserShortcuts::FIXED['settings'],
            id: 'browser-settings',
        );
        // Apple HIG: Settings… sits in the app menu under About, as a SwiftUI Settings scene puts it; the app menu is macOS's alone, so elsewhere it stays in View.
        $mac = PHP_OS_FAMILY === 'Darwin';
        return new Menu([
            new MenuItem(
                role: 'appMenu',
                submenu: $mac
                    ? [
                        new MenuItem(role: 'about'),
                        MenuItem::separator(),
                        $settings,
                        MenuItem::separator(),
                        new MenuItem(role: 'services'),
                        MenuItem::separator(),
                        new MenuItem(role: 'hide'),
                        new MenuItem(role: 'hideOthers'),
                        new MenuItem(role: 'unhide'),
                        MenuItem::separator(),
                        // Nook replaces the app's Quit (CommandGroup(replacing: .appTermination)) to route ⌘Q through the Quit
                        // dialog: an item of its own, the role's words; AppKit's terminate: would skip it. The Dock's Quit does not come here.
                        new MenuItem(
                            \MyPHP\L10n::in(App::locale())->get('menuQuitApp', ['app' => App::name()]),
                            fn() => App::later(fn() => $this->showQuitDialog()),
                            'CmdOrCtrl+Q',
                            id: 'browser-quit',
                            repeats: false,
                        ), // held, it chooses once: the menu bar does not flash, as Chrome's
                    ] : [],
            ),
            new MenuItem(role: 'fileMenu', submenu: [
                new MenuItem(
                    String(localized: 'New Tab'),
                    function (MenuItem $item, ?Window $window = null): void {
                        App::later(function () use ($window): void {
                            if ($this->windows === []) {
                                $this->openRegular()->openTab();
                                return;
                            }
                            $this->active($window)?->openTab();
                        });
                    },
                    $k('new_tab'),
                    id: 'browser-new-tab',
                ),
                new MenuItem(
                    String(localized: 'New Note'),
                    $this->action(fn(BrowserState $s) => $s->createNote()),
                    'CmdOrCtrl+Alt+N',
                    id: 'browser-new-note',
                ),
                new MenuItem(
                    String(localized: 'New Easel'),
                    $this->action(fn(BrowserState $s) => $s->createEasel()),
                    $k('new_easel'),
                    id: 'browser-new-easel',
                ),
                new MenuItem(
                    String(localized: 'Reopen Closed Tab'),
                    $this->action(fn(BrowserState $s) => $s->reopenClosedTab()),
                    $k('reopen_tab'),
                    disabled: true,
                    id: 'browser-reopen-tab',
                ),
                new MenuItem(
                    String(localized: 'Pin Tab'),
                    $this->action(fn(BrowserState $s) => $s->togglePinCurrentTab()),
                    $k('pin_tab'),
                    disabled: true,
                    id: 'browser-pin-tab',
                ),
                new MenuItem(
                    String(localized: 'Copy Current URL'),
                    $this->action(fn(BrowserState $s) => $s->copyCurrentURL()),
                    $k('copy_url'),
                    id: 'browser-copy-url',
                ),
                new MenuItem(
                    String(localized: 'New Window'),
                    fn() => App::later($this->newWindow(...)),
                    BrowserShortcuts::FIXED['new_window'],
                    id: 'browser-new-window',
                ),
                new MenuItem(
                    String(localized: 'New Private Window'),
                    fn() => App::later(fn() => App::go($this->openPrivateFromMenu(...))),
                    BrowserShortcuts::FIXED['private_window'],
                    id: 'browser-new-private',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Import Browser Data…'),
                    $this->action(fn(BrowserState $s) => $s->openOnboarding(1)),
                    id: 'browser-import-data',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Print…'),
                    $this->action(fn(BrowserState $s) => $s->printCurrentPage()),
                    $k('print'),
                    id: 'browser-print',
                ),
                new MenuItem(
                    String(localized: 'Capture Page Screenshot…'),
                    $this->action(fn(BrowserState $s) => $s->captureCurrentPage(), true),
                    $k('capture_page'),
                    id: 'browser-capture-page',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Close Tab'),
                    fn(MenuItem $item, ?Window $window) => $this->active($window)?->requestCloseTab(),
                    $k('close_tab'),
                    id: 'browser-close-tab',
                ),
                new MenuItem(role: 'close', accelerator: 'CmdOrCtrl+Shift+W'),
            ]),
            new MenuItem(role: 'editMenu'),
            new MenuItem(role: 'viewMenu', submenu: [
                new MenuItem(
                    String(localized: 'Toggle Sidebar'),
                    $this->action(fn(BrowserState $s) => $s->toggleSidebar()),
                    $k('toggle_sidebar'),
                    id: 'browser-toggle-sidebar',
                ),
                new MenuItem(
                    String(localized: 'Collapse All Folders'),
                    $this->action(fn(BrowserState $s) => $s->setAllFoldersOpen(false)),
                    id: 'browser-collapse-folders',
                ),
                new MenuItem(
                    String(localized: 'Expand All Folders'),
                    $this->action(fn(BrowserState $s) => $s->setAllFoldersOpen(true)),
                    id: 'browser-expand-folders',
                ),
                new MenuItem(
                    String(localized: 'Organize Tabs…'),
                    $this->action(fn(BrowserState $s) => $s->previewOrganizeTabs()),
                    'CmdOrCtrl+Shift+Alt+O',
                    id: 'browser-organize-tabs',
                ),
                new MenuItem(
                    String(localized: 'Undo Last Organize'),
                    $this->action(fn(BrowserState $s) => $s->undoLastOrganize()),
                    id: 'browser-undo-organize',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Add Split View'),
                    $this->action(fn(BrowserState $s) => $s->openNewTabInSplit()),
                    $k('split_add'),
                    id: 'browser-split-add',
                ),
                new MenuItem(
                    String(localized: 'Swap Split Panes'),
                    $this->action(fn(BrowserState $s) => $s->swapSplitPanes()),
                    id: 'browser-split-swap',
                ),
                new MenuItem(
                    String(localized: 'Exit Split View'),
                    $this->action(fn(BrowserState $s) => $s->exitSplit()),
                    id: 'browser-split-exit',
                ),
                new MenuItem(
                    String(localized: 'Open Command Bar'),
                    $this->action(fn(BrowserState $s) => $s->openCommandBar()),
                    $k('command_bar'),
                    id: 'browser-address',
                ),
                new MenuItem(
                    String(localized: 'Back'),
                    $this->action(fn(BrowserState $s) => $s->back()),
                    BrowserShortcuts::FIXED['back'],
                ),
                new MenuItem(
                    String(localized: 'Forward'),
                    $this->action(fn(BrowserState $s) => $s->forward()),
                    BrowserShortcuts::FIXED['forward'],
                ),
                new MenuItem(
                    String(localized: 'Reload'),
                    $this->action(fn(BrowserState $s) => $s->reload()),
                    BrowserShortcuts::FIXED['reload'],
                ),
                new MenuItem(
                    String(localized: 'Reload Ignoring Cache'),
                    $this->action(fn(BrowserState $s) => $s->reloadIgnoringCache()),
                    'CmdOrCtrl+Shift+R',
                ),
                new MenuItem(
                    String(localized: 'Reload Without Ad Blocker'),
                    $this->action(fn(BrowserState $s) => $s->reloadWithoutAdBlocker()),
                    id: 'browser-reload-no-blocker',
                ),
                new MenuItem(
                    String(localized: 'Translate Page / Show Original'),
                    $this->action(fn(BrowserState $s) => $s->toggleTranslatePage()),
                    id: 'browser-translate-page',
                ),
                new MenuItem(
                    String(localized: 'Stop Loading'),
                    $this->action(fn(BrowserState $s) => $s->stop()),
                    'CmdOrCtrl+.',
                ),
                new MenuItem(
                    String(localized: 'Mute / Unmute Tab'),
                    $this->action(fn(BrowserState $s) => $s->toggleTabMute()),
                    $k('mute_tab'),
                    id: 'browser-mute-tab',
                ),
                new MenuItem(
                    String(localized: 'Picture-in-Picture'),
                    $this->action(fn(BrowserState $s) => $s->togglePiP()),
                    $k('toggle_pip'),
                    id: 'browser-pip',
                ),
                new MenuItem(
                    String(localized: 'Next Recent Tab'),
                    $this->action(fn(BrowserState $s) => $s->stepTabSwitcher(1)),
                    'Ctrl+Tab',
                    id: 'browser-next-recent-tab',
                ),
                new MenuItem(
                    String(localized: 'Previous Recent Tab'),
                    $this->action(fn(BrowserState $s) => $s->stepTabSwitcher(-1)),
                    'Ctrl+Shift+Tab',
                    id: 'browser-prev-recent-tab',
                ),
                new MenuItem(
                    String(localized: 'Unload Inactive Tabs'),
                    $this->action(fn(BrowserState $s) => $s->unloadInactiveTabs()),
                    id: 'browser-unload-inactive',
                ),
                new MenuItem(
                    String(localized: 'History…'),
                    $this->action(fn(BrowserState $s) => $s->showHistory()),
                    $k('history'),
                    id: 'browser-history',
                ),
                new MenuItem(
                    String(localized: 'Library…'),
                    $this->action(fn(BrowserState $s) => $s->toggleLibrary()),
                    $k('library'),
                    id: 'browser-library',
                ),
                new MenuItem(
                    String(localized: 'Downloads'),
                    $this->action(fn(BrowserState $s) => $s->showDownloads()),
                    $k('downloads'),
                ),
                ...($mac ? [] : [$settings]),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Find in Page…'),
                    $this->action(fn(BrowserState $s) => $s->showFind()),
                    BrowserShortcuts::FIXED['find'],
                    disabled: true,
                    id: 'find-open',
                ),
                new MenuItem(
                    String(localized: 'Find Next'),
                    $this->action(fn(BrowserState $s) => $s->searchFind(true)),
                    BrowserShortcuts::FIXED['next_match'],
                    disabled: true,
                    id: 'find-next',
                ),
                new MenuItem(
                    String(localized: 'Find Previous'),
                    $this->action(fn(BrowserState $s) => $s->searchFind(true, true)),
                    BrowserShortcuts::FIXED['previous_match'],
                    disabled: true,
                    id: 'find-previous',
                ),
                new MenuItem(
                    String(localized: 'Close Find Bar'),
                    $this->action(fn(BrowserState $s) => $s->closeFind()),
                    'Escape',
                    disabled: true,
                    id: 'find-close',
                ),
                MenuItem::separator(),
                new MenuItem(role: 'resetZoom', click: $this->action(fn(BrowserState $s) => $s->zoom(0))),
                new MenuItem(role: 'zoomIn', click: $this->action(fn(BrowserState $s) => $s->zoom(1))),
                new MenuItem(role: 'zoomOut', click: $this->action(fn(BrowserState $s) => $s->zoom(-1))),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Toggle Developer Tools'),
                    $this->action(fn(BrowserState $s) => $s->toggleDevTools()),
                    $k('devtools'),
                    id: 'browser-devtools',
                ),
                new MenuItem(
                    String(localized: 'Toggle AI Assistant'),
                    $this->action(fn(BrowserState $s) => $s->toggleAiSidebar()),
                    $k('ai_assistant'),
                    id: 'browser-ai-toggle',
                ),
                MenuItem::separator(),
                new MenuItem(role: 'togglefullscreen'),
            ]),
            new MenuItem(
                String(localized: 'Spaces'),
                submenu: $this->spaceMenu(),
                id: 'browser-spaces',
                onOpen: fn(MenuItem $item) => $item->setSubmenu($this->spaceMenu()),
            ),
            new MenuItem(
                String(localized: 'Profiles'),
                submenu: $this->profileMenu(),
                onOpen: fn(MenuItem $item) => $item->setSubmenu($this->profileMenu()),
            ),
            new MenuItem(String(localized: 'Privacy'), submenu: [
                new MenuItem(
                    String(localized: 'Manage Passwords…'),
                    fn() => App::later(fn() => $this->openPasswordManager()),
                    'CmdOrCtrl+Shift+K',
                    id: 'manage-passwords',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Site Permissions…'),
                    $this->action(fn(BrowserState $s) => $s->showSitePermissions(), true),
                    disabled: true,
                    id: 'site-permissions',
                ),
                new MenuItem(
                    String(localized: 'Clear Cookies'),
                    submenu: [
                        new MenuItem(
                            String(localized: 'Clear Cookies for Current Site'),
                            $this->action(fn(BrowserState $s) => $s->clearCookies(true)),
                            id: 'clear-site-cookies',
                        ),
                        new MenuItem(
                            String(localized: 'Clear All Cookies in Profile'),
                            $this->action(fn(BrowserState $s) => $s->clearCookies(false)),
                            id: 'clear-all-cookies',
                        ),
                    ],
                    id: 'clear-cookies-menu',
                ),
                new MenuItem(
                    String(localized: 'Clear Current Site Data…'),
                    $this->action(fn(BrowserState $s) => $s->clearCurrentSiteData(), true),
                    disabled: true,
                    id: 'clear-site-data',
                ),
                new MenuItem(
                    String(localized: 'Clear Browsing History…'),
                    $this->action(fn(BrowserState $s) => $s->confirmClearHistory(), true),
                    disabled: true,
                    id: 'clear-browsing-history',
                ),
                new MenuItem(
                    String(localized: 'Clear Tab Archive'),
                    $this->action(fn(BrowserState $s) => $s->clearArchive()),
                    id: 'clear-tab-archive',
                ),
                new MenuItem(
                    String(localized: 'Clear Download History'),
                    $this->action(fn(BrowserState $s) => $s->clearDownloadHistory()),
                    id: 'clear-download-history',
                ),
                new MenuItem(
                    String(localized: 'Clear Favicon Cache'),
                    $this->action(fn(BrowserState $s) => $s->clearFaviconCache()),
                    id: 'clear-favicon-cache',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Privacy Cleanup…'),
                    $this->action(fn(BrowserState $s) => $s->openPrivacyCleanup()),
                    id: 'privacy-cleanup',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Reset All Browser Profiles and Quit…'),
                    $this->action(fn(BrowserState $s) => $s->resetProfileAndQuit(), true),
                    disabled: true,
                    id: 'profile-reset-all',
                ),
                new MenuItem(
                    String(localized: 'Cancel Pending Profile Reset'),
                    $this->action(fn(BrowserState $s) => $s->cancelProfileReset()),
                    disabled: true,
                    id: 'profile-reset-cancel',
                ),
            ]),
            new MenuItem(
                String(localized: 'Extensions'),
                submenu: [
                    new MenuItem(
                        String(localized: 'Install Unpacked Extension…'),
                        $this->action(fn(BrowserState $s) => $s->pickUnpackedExtension(), true),
                        id: 'browser-ext-install',
                    ),
                    new MenuItem(
                        String(localized: 'Manage Extensions…'),
                        fn() => App::later(fn() => $this->settings()->show('extensions')),
                        'CmdOrCtrl+Shift+E',
                        id: 'browser-ext-manage',
                    ),
                    MenuItem::separator(),
                    new MenuItem(
                        String(localized: 'Chrome Web Store'),
                        $this->action(
                            fn(BrowserState $s) => $s->loadInSelectedTab('https://chromewebstore.google.com'),
                        ),
                        id: 'browser-ext-store',
                    ),
                    new MenuItem(
                        String(localized: 'Install Extension'),
                        $this->action(fn(BrowserState $s) => $s->installSelectedWebStoreExtension()),
                        disabled: true,
                        id: 'browser-ext-store-install',
                    ),
                ],
                id: 'browser-extensions',
                onOpen: function (MenuItem $item): void {
                    App::menu()
                        ?->itemById('browser-ext-store-install')
                        ?->setEnabled($this->active()?->canInstallWebStoreExtension() ?? false);
                },
            ),
            new MenuItem(
                String(localized: 'Appearance'),
                submenu: [
                    new MenuItem(
                        String(localized: 'Edit Space Theme…'),
                        $this->action(fn(BrowserState $s) => $s->openThemeEditor()),
                        id: 'browser-appearance-theme',
                    ),
                    new MenuItem(
                        String(localized: 'Boost This Site…'),
                        $this->action(fn(BrowserState $s) => $s->openBoostEditor()),
                        id: 'browser-appearance-boost',
                    ),
                ],
                id: 'browser-appearance',
            ),
            new MenuItem(role: 'windowMenu'),
            new MenuItem(role: 'helpMenu', submenu: [
                new MenuItem(
                    String(localized: 'Welcome to AGC Browser…'),
                    $this->action(fn(BrowserState $s) => $s->openOnboarding(0)),
                    id: 'browser-welcome',
                ),
                new MenuItem(
                    String(localized: 'Make AGC Browser Default Browser'),
                    $this->action(fn(BrowserState $s) => $s->makeDefaultBrowser()),
                    id: 'browser-default-browser',
                ),
                new MenuItem(
                    String(localized: 'Check for Updates…'),
                    $this->action(fn(BrowserState $s) => $s->checkForUpdates()),
                    id: 'browser-check-updates',
                ),
                MenuItem::separator(),
                new MenuItem(
                    String(localized: 'Share Crash Report…'),
                    $this->action(fn(BrowserState $s) => $s->shareCrashReport(), true),
                ),
            ]),
        ]);
    }

    /** @return list<BrowserState> live windows, not persisted. */
    public function windows(): array
    {
        return array_values($this->windows);
    }

    public function spaceMenu(): array
    {
        return $this->active()?->spaceMenu() ?? [new MenuItem(String(localized: 'No browser window'), disabled: true)];
    }

    public function profileMenu(): array
    {
        return $this->active()?->profileMenu() ?? [new MenuItem(
            String(localized: 'No browser window'),
            disabled: true,
        )];
    }

    public function mayQuit(): bool
    {
        foreach ($this->windows as $state) {
            if (!$state->mayCloseDownloads()) {
                $state->window?->focus();
                return false;
            }
        }
        return true;
    }

    /** The window showing the Quit dialog, while it shows. */
    private ?BrowserState $quitDialogIn = null;

    /** ⌘Q: with Warn before quitting on, Arc's Quit dialog in the active window (Nook's BrowserManager.showQuitDialog
     * shows it the same way); ⌘Q again while it shows, or ⌘Q held, quits, as Arc. "Quit, and don’t ask again" turns
     * the warning off and quits, Quit quits, Cancel or a click on the scrim closes it. Off, or with no window, it quits
     * at once. Every quit, this or the Dock's, still passes mayQuit(), Nook's applicationShouldTerminate. */
    public function showQuitDialog(?Closure $quit = null, ?Closure $keyHeld = null): void
    {
        $keyHeld ??= static fn(): bool => \MyPHP\Plugins\Chromium\Runtime::isQuitKeyHeld();
        // A held ⌘Q acts once: its repeats until it is let go do nothing.
        if ($this->quitLatch !== null) {
            return;
        }
        $quit = function () use ($quit, $keyHeld): void {
            $now = $quit ?? static fn() => App::quit();
            $downloading = array_any($this->windows, static fn(BrowserState $s): bool => $s->downloads->active() > 0);
            if (!$keyHeld() || $downloading) {
                $now();
                return;
            } // downloads: mayQuit() shows them in their window
            // As Chrome's: ⌘Q held, the windows go at once and the app quits when the key is let go, so the key's
            // repeats do not reach an app going away (they beeped, in Arc too).
            $this->quitLatch = [$keyHeld, $now];
            foreach ($this->windows as $s) {
                if ($s->window !== null && !$s->window->isDestroyed()) {
                    $s->window->hide();
                }
            }
            App::after(0.1, fn() => $this->quitKeyLetGo());
        };
        if ($this->quitDialogIn !== null && $this->quitDialogIn->dialog->isVisible) { // ⌘Q pressed again
            $this->quitDialogIn->dialog->closeDialog();
            $this->quitDialogIn = null;
            $quit();
            return;
        }
        $state = $this->active() ?? array_first($this->windows);
        if (!$this->profiles->warnBeforeQuitting() || $state === null || $state->window?->isDestroyed()) {
            $quit();
            return;
        }
        $state->window?->focus();
        $this->quitDialogIn = $state;
        $state->dialog->showDialog(BrowserDialogView::quitDialog(
            $state,
            onAlwaysQuit: function () use ($state, $quit): void {
                try {
                    $this->profiles->setWarnBeforeQuitting(false);
                } catch (\Throwable $e) {
                    Logger::warn('Browser could not save Warn before quitting', 'browser');
                }
                foreach ($this->windows as $w) {
                    $w->warnBeforeQuitting = false;
                }
                $state->dialog->closeDialog();
                $this->quitDialogIn = null;
                $quit();
            },
            onQuit: function () use ($state, $quit): void {
                $state->dialog->closeDialog();
                $this->quitDialogIn = null;
                $quit();
            },
        ));
        // ⌘Q held: still down after the time a key takes to repeat, it quits.
        $this->quitHold = [$state, $quit, $keyHeld];
        App::after(0.65, fn() => $this->quitIfKeyHeld());
    }

    /** @var array{0: Closure, 1: Closure}|null while the ⌘Q that quit is held: whether it is down, and how to quit */
    private ?array $quitLatch = null;

    /** Every 0.1s after a held ⌘Q quit, its windows gone: once it is let go, the app quits. */
    public function quitKeyLetGo(): void
    {
        if ($this->quitLatch === null) {
            return;
        }
        [$held, $quit] = $this->quitLatch;
        if ($held()) {
            App::after(0.1, fn() => $this->quitKeyLetGo());
            return;
        }
        $this->quitLatch = null;
        $quit();
    }

    /** @var array{0: BrowserState, 1: Closure, 2: Closure}|null the Quit dialog's window, how to quit, and whether ⌘Q is down */
    private ?array $quitHold = null;

    /** 0.65s after ⌘Q showed the Quit dialog: ⌘Q still down quits. */
    public function quitIfKeyHeld(): void
    {
        if ($this->quitHold === null) {
            return;
        }
        [$state, $quit, $keyHeld] = $this->quitHold;
        $this->quitHold = null;
        if ($this->quitDialogIn === $state && $state->dialog->isVisible && $keyHeld()) {
            $state->dialog->closeDialog();
            $this->quitDialogIn = null;
            $quit();
        }
    }

    /** One line of what PHP holds: its heap (in use, reserved, peak), and OPcache's and the JIT's state and use, or that they are off. */
    public static function phpMemory(): string
    {
        $mb = static fn(int|float $b): string => number_format($b / 1048576, 1, '.', '') . ' MB';
        $line =
            'PHP heap '
            . $mb(memory_get_usage())
            . ' in use, '
            . $mb(memory_get_usage(true))
            . ' reserved, peak '
            . $mb(memory_get_peak_usage(true));
        $st = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!is_array($st) || !($st['opcache_enabled'] ?? false)) {
            return $line . '; OPcache off (opcache.enable=' . ini_get('opcache.enable') . ')';
        }
        $m = $st['memory_usage'] ?? [];
        $line .=
            '; OPcache on: '
            . ($st['opcache_statistics']['num_cached_scripts'] ?? 0)
            . ' scripts, '
            . $mb($m['used_memory'] ?? 0)
            . ' used of '
            . $mb(($m['used_memory'] ?? 0) + ($m['free_memory'] ?? 0) + ($m['wasted_memory'] ?? 0));
        $jit = $st['jit'] ?? [];
        return (
            $line
            . (
                $jit['on'] ?? false
                    ? '; JIT on (opcache.jit='
                    . ini_get('opcache.jit')
                    . '): '
                    . $mb(($jit['buffer_size'] ?? 0) - ($jit['buffer_free'] ?? 0))
                    . ' used of '
                    . $mb($jit['buffer_size'] ?? 0)
                    : '; JIT off (opcache.jit='
                    . ini_get('opcache.jit')
                    . ', opcache.jit_buffer_size='
                    . ini_get('opcache.jit_buffer_size')
                    . ')'
            )
        );
    }
}
