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

/** Profiles, Spaces, Downloads, File Picker, Auth, Permissions, Site Data & Crash Reporter methods for BrowserState. */
trait BrowserStateProfilesPrivacy
{
    public function profileMenu(): array
    {
        if ($this->isPrivate()) {
            return [new MenuItem(String(localized: 'Private window — no persistent profiles'), disabled: true)];
        }
        $reset = $delete = [];
        $entries = [new MenuItem(
            String(localized: 'Default'),
            $this->profileAction(fn() => $this->switchProfile(null)),
            type: MenuItem::RADIO,
            checked: $this->activeProfile() === null,
        )];
        foreach ($this->profiles->items as $id => $row) {
            $entries[] = new MenuItem(
                $row->name,
                $this->profileAction(fn() => $this->switchProfile($id)),
                type: MenuItem::RADIO,
                checked: $this->activeProfile() === $id,
            );
            $reset[] = new MenuItem($row->name, $this->profileAction(
                fn() => $this->confirmNamedProfileAction($id, false),
            ));
            $delete[] = new MenuItem($row->name, $this->profileAction(
                fn() => $this->confirmNamedProfileAction($id, true),
            ));
        }
        $entries[] = MenuItem::separator();
        $entries[] = new MenuItem(String(localized: 'New Profile…'), $this->profileAction($this->createProfile(...)));
        $entries[] = new MenuItem(
            String(localized: 'Rename Current Profile…'),
            $this->profileAction($this->renameCurrentProfile(...)),
            disabled: $this->activeProfile() === null,
        );
        $entries[] = MenuItem::separator();
        $entries[] = new MenuItem(String(localized: 'Reset Profile Data…'), submenu: $reset, disabled: $reset === []);
        $entries[] = new MenuItem(String(localized: 'Delete Profile…'), submenu: $delete, disabled: $delete === []);
        return $entries;
    }

    /** Reject a stale regular Profiles submenu click from a private window. */
    private function profileAction(\Closure $action): \Closure
    {
        return function (MenuItem $item, ?Window $owner) use ($action): void {
            if (
                $this->window === null
                || $this->window->isDestroyed()
                || ($owner ?? Window::focused()) !== $this->window
            ) {
                return;
            }
            App::later(function () use ($action): void {
                if ($this->window !== null && !$this->window->isDestroyed()) {
                    App::go($action);
                }
            });
        };
    }

    public function switchProfile(?string $id): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->closed || $this->window?->isDestroyed()) {
            return;
        }
        try {
            $name = $this->profiles->name($id);
            if ($this->activeProfile() === $id) {
                $this->switchSpace($this->spaces->selection);
                return;
            }
            $space = $this->spaces->forProfile($id);
            if ($space !== null) {
                $this->switchSpace($space->spaceId);
                return;
            }
            if ($this->window !== null && Profile::resetPending()) {
                throw new \RuntimeException('Finish or cancel the pending profile reset first.');
            }
            // Selecting a previously unused profile creates its first space;
            // existing space/profile ownership is never changed implicitly.
            $this->switchSpace($this->spaces->create($this->spaces->availableName($name), $id));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    private function tabVisibleInSpace(array $tab, string $spaceId): bool
    {
        if ($tab['spaceId'] === $spaceId) {
            return true;
        }
        $savedId = $tab['savedId'] ?? null;
        if ($savedId === null) {
            return false;
        }
        $saved = $this->saved->items[$savedId] ?? null;
        if ($saved === null || $saved->kind !== BrowserSavedItems::FAVORITE) {
            return false;
        }
        $spProfile = $this->spaces->items[$spaceId]->profileId ?? null;
        $savedProfile = $this->spaces->items[$saved->spaceId]->profileId ?? null;
        return !$this->isPrivate() && $spProfile === $savedProfile;
    }

    public function switchSpace(string $id): void
    {
        if ($this->isPrivate() || $this->closed || $this->window?->isDestroyed()) {
            return;
        }
        try {
            $this->spaces->get($id);
            if ($this->themeEditorVisible) {
                $this->closeThemeEditor();
            }
            $old = $this->tabs->active();
            if ($old !== null && $this->tabVisibleInSpace($old, $this->spaces->selection)) {
                $this->selectedBySpace[$this->spaces->selection] = $old['id'];
                if ($id === $this->spaces->selection) {
                    return;
                }
            }
            $changed = $id !== $this->spaces->selection;
            $this->spaces->select($id);
            if ($changed && $this->profiles->webKitWorkspace) {
                $this->clearTabPreviews();
            }
            $next = $this->selectedBySpace[$id] ?? '';
            if (!isset($this->tabs->items[$next]) || !$this->tabVisibleInSpace($this->tabs->items[$next], $id)) {
                $live = array_values(array_filter(
                    $this->tabs->items,
                    static fn(array $row) => $row['spaceId'] === $id,
                ));
                $next = array_last($live)['id'] ?? '';
            }
            $this->tabs->selection = $next;
            // Nook's URLBarView cancels its editing on a Space change; the command palette stays and searches the new Space.
            $this->addressFocused = false;
            if (!$this->commandPalette->isVisible) {
                $this->draftNewTab = false;
            }
            $this->selectedTabIds = [];
            $this->tabSwitcher = null;
            $this->siteSettingsVisible = false;
            $this->closeHistory(restoreTab: false);
            $this->dismissPeek();
            if (!$this->isSplit()) {
                $this->clearSplit();
            }
            $this->selectionChanged();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Native menu complements the Arc-style sidebar space switcher. */
    public function spaceMenu(): array
    {
        if ($this->isPrivate()) {
            return [new MenuItem(String(localized: 'Private window — temporary space'), disabled: true)];
        }
        $items = [
            new MenuItem(
                String(localized: 'Next Space'),
                $this->profileAction(fn() => $this->switchAdjacentSpace(1)),
                'CmdOrCtrl+Alt+Right',
                disabled: count($this->spaces->items) <= 1,
            ),
            new MenuItem(
                String(localized: 'Previous Space'),
                $this->profileAction(fn() => $this->switchAdjacentSpace(-1)),
                'CmdOrCtrl+Alt+Left',
                disabled: count($this->spaces->items) <= 1,
            ),
            MenuItem::separator(),
        ];
        $idx = 0;
        foreach ($this->spaces->items as $id => $row) {
            ++$idx;
            $items[] = new MenuItem(
                $row->name,
                $this->profileAction(fn() => $this->switchSpace($id)),
                $idx <= 9 ? 'Ctrl+' . $idx : null,
                type: MenuItem::RADIO,
                checked: $this->spaces->selection === $id,
            );
        }
        $new = [new MenuItem(
            String(localized: 'Use Default Profile'),
            $this->profileAction(fn() => $this->createSpace(null)),
        )];
        foreach ($this->profiles->items as $id => $row) {
            $new[] = new MenuItem(
                String(localized: 'Use {name}', name: $row->name),
                $this->profileAction(fn() => $this->createSpace($id)),
            );
        }
        $items[] = MenuItem::separator();
        $items[] = new MenuItem(String(localized: 'New Space…'), submenu: $new);
        $items[] = new MenuItem(
            String(localized: 'Rename Current Space…'),
            $this->profileAction($this->renameCurrentSpace(...)),
        );
        $icons = [];
        $selected = $this->spaces->selection;
        foreach (BrowserSpaces::ICONS as $symbol => $name) {
            $icons[] = new MenuItem(
                String(localized: $name),
                $this->profileAction(fn() => $this->setSpaceIcon($selected, $symbol)),
                type: MenuItem::RADIO,
                checked: $this->spaceIcon() === $symbol,
            );
        }
        $items[] = new MenuItem(String(localized: 'Space Icon'), submenu: $icons);
        $items[] = new MenuItem(
            String(localized: 'Delete Current Space…'),
            $this->profileAction($this->deleteCurrentSpace(...)),
            disabled: count($this->spaces->items) <= 1,
        );
        return $items;
    }

    private function profileResetPending(): bool
    {
        return $this->preview === null && Profile::resetPending();
    }

    public function createSpace(?string $profileId): void
    {
        if (
            $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || $this->profileResetPending()
        ) {
            return;
        }
        $name = Dialog::prompt(
            $this->window,
            String(localized: 'New Space'),
            '',
            String(
                localized: 'Website sign-ins are shared with profile {name}.',
                name: $this->profiles->name($profileId),
            ),
        );
        if ($name === null || $this->window === null || $this->window->isDestroyed() || $this->profileResetPending()) {
            return;
        }
        try {
            $this->switchSpace($this->spaces->create($name, $profileId));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function moveCurrentSpace(string $id, string $target): void
    {
        if (
            $this->isPrivate()
            || $this->closed
            || $this->spaces->selection !== $id
            || !isset($this->spaces->items[$target])
        ) {
            return;
        }
        try {
            $this->spaces->move($id, $target);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function renameCurrentSpace(): void
    {
        if ($this->isPrivate() || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $id = $this->spaces->selection;
        $name = Dialog::prompt($this->window, String(localized: 'Rename Space'), $this->spaceName());
        if ($name === null || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        try {
            $this->spaces->rename($id, $name);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function deleteCurrentSpace(): void
    {
        if (
            $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || count($this->spaces->items) <= 1
        ) {
            return;
        }
        $id = $this->spaces->selection;
        $choice = Dialog::message(new MessageOptions(
            parent: $this->window,
            type: 'warning',
            title: String(localized: 'Delete Space?'),
            message: String(localized: 'Delete {name}?', name: $this->spaceName()),
            detail: String(
                localized: 'Its open tabs will close and its favorites and pinned items will be removed. The associated browser profile and website data are kept.',
            ),
            buttons: [String(localized: 'Delete Space'), String(localized: 'Cancel')],
            defaultButton: 1,
            cancelButton: 1,
            destructiveButtons: [0],
        ));
        if (
            $choice->button !== 0
            || $this->window === null
            || $this->window->isDestroyed()
            || $this->spaces->selection !== $id
        ) {
            return;
        }
        try {
            $this->removeConfirmedSpace($id);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Confirmed space removal never deletes its shared profile. */
    public function removeConfirmedSpace(string $id): void
    {
        if ($this->closed || $this->isPrivate() || count($this->spaces->items) <= 1) {
            throw new \RuntimeException('Keep at least one regular space.');
        }
        $this->spaces->get($id);
        $wasActive = $this->spaces->selection === $id;
        $ids = array_keys(array_filter($this->tabs->items, static fn(array $tab) => $tab['spaceId'] === $id));
        foreach ($ids as $tab) {
            if (!$this->mayCloseDownloads($tab)) {
                throw new \RuntimeException('Finish or cancel the space downloads first.');
            }
        }
        foreach ($ids as $tab) {
            $this->closeTab($tab);
        }
        if (array_any($this->tabs->items, static fn(array $tab) => $tab['spaceId'] === $id)) {
            throw new \RuntimeException('Space tabs have not closed');
        }
        foreach ($this->saved->items as $savedId => $saved) {
            if ($saved->spaceId === $id) {
                unset($this->savedImages[$savedId]);
            }
        }
        $this->spaces->remove($id);
        $this->saved->reload();
        unset($this->selectedBySpace[$id]);
        if ($wasActive) {
            $this->switchSpace($this->spaces->selection);
        }
    }

    public function createProfile(): void
    {
        if (
            $this->preview !== null
            || $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || Profile::resetPending()
        ) {
            return;
        }
        $name = Dialog::prompt(
            $this->window,
            String(localized: 'New Profile'),
            '',
            String(localized: 'Give this independent website login context a name.'),
        );
        if ($name === null || $this->window->isDestroyed()) {
            return;
        }
        try {
            $this->switchProfile($this->profiles->create($name));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function renameCurrentProfile(): void
    {
        $id = $this->activeProfile();
        if ($this->isPrivate() || $id === null || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $name = Dialog::prompt($this->window, String(localized: 'Rename Profile'), $this->profiles->name($id));
        if ($name === null || $this->window->isDestroyed()) {
            return;
        }
        try {
            $this->profiles->rename($id, $name);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    private function chooseDownload(string $tab, DownloadEvent $event): void
    {
        if ($this->window === null || $this->window->isDestroyed() || !isset($this->views[$tab])) {
            $event->preventDefault();
            return;
        }
        if (($opened = $this->pdfOpenDestination($tab, $event)) !== null) {
            $event->path = $opened;
            return;
        } // Open in Preview: no dialog
        $path = Dialog::save(new SaveDialogOptions(
            parent: $this->window,
            title: String(localized: 'Save Download'),
            defaultPath: rtrim(App::path(PathName::Downloads), '/') . '/'
                . $this->suggestedDownloadName($event->suggestedName, $tab),
        ));
        if ($path === '') {
            $event->preventDefault();
        } else {
            $event->path = $path;
        }
    }

    /**
     * Shows the downloads: the Library on its Downloads page, as Nook's showDownloads(). Called by the sidebar's
     * Downloads button, the Downloads menu item, and a close held back by a download that has not finished.
     */
    public function showDownloads(): void
    {
        $this->openLibrary('downloads');
    }

    /** Only paths returned by the actual system picker leave the app. */
    private function fileSelectionRequested(string $id, FileSelectionRequest $request): array
    {
        $view = $this->views[$id] ?? null;
        $origin = FaviconCache::origin($request->origin);
        if (
            $this->filePrompt
            || $this->authPrompt
            || $this->permissionPrompt
            || $this->window === null
            || $this->window->isDestroyed()
            || !$this->window->isVisible()
            || !$this->window->isFocused()
            || $this->tabs->selection !== $id
            || $view === null
            || $view->isDestroyed()
            || $origin === null
            || FaviconCache::origin($view->page()->url()) !== $origin
        ) {
            return [];
        }
        $this->filePrompt = true;
        try {
            $filters = $request->extensions === []
                ? []
                : [new FileFilter(String(localized: 'Website file types'), $request->extensions)];
            // The panel names no site: a frame of the page may be the one asking, and the engine tells only the page's origin.
            $paths = Dialog::open(new OpenDialogOptions(
                parent: $this->window,
                title: String(localized: 'Choose File'),
                buttonLabel: String(localized: 'Choose'),
                filters: $filters,
                multiple: $request->multiple,
                createDirectories: false,
            ));
            if (
                $this->window === null
                || $this->window->isDestroyed()
                || $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed()
                || FaviconCache::origin($view->page()->url()) !== $origin
            ) {
                return [];
            }
            return $paths;
        } finally {
            $this->filePrompt = false;
        }
    }

    private function authRequested(string $id, AuthRequest $request): AuthResponse
    {
        $view = $this->views[$id] ?? null;
        if (
            $this->authPrompt
            || $this->filePrompt
            || $this->permissionPrompt
            || $request->isProxy
            || !in_array($request->scheme, ['basic', 'digest'], true)
            || $request->origin === ''
            || $this->window === null
            || $this->window->isDestroyed()
            || !$this->window->isVisible()
            || !$this->window->isFocused()
            || $this->tabs->selection !== $id
            || $view === null
            || $view->isDestroyed()
        ) {
            return new AuthResponse();
        }
        $this->authPrompt = true;
        try {
            $detail = String(
                localized: 'Sign in to {origin} ({scheme}).',
                origin: $request->origin,
                scheme: ucfirst($request->scheme),
            );
            if ($request->realm !== '') {
                $detail .= "\n" . String(localized: 'Server realm: {realm}', realm: $request->realm);
            }
            $detail .=
                "\n"
                . String(localized: 'Only enter credentials for the site you expect. AGC Browser does not save them.');
            $answer = Dialog::login(
                $this->window,
                String(localized: 'Website Sign In'),
                $detail,
                String(localized: 'Username'),
                String(localized: 'Password'),
            );
            if (
                $answer === null
                || $this->window === null
                || $this->window->isDestroyed()
                || $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed()
            ) {
                return new AuthResponse();
            }
            return new AuthResponse($answer[0], $answer[1]);
        } finally {
            $this->authPrompt = false;
        }
    }

    public const PERMISSION_LABELS = [
        PermissionRequest::CAMERA => 'Camera',
        PermissionRequest::MICROPHONE => 'Microphone',
        PermissionRequest::GEOLOCATION => 'Location',
        PermissionRequest::NOTIFICATIONS => 'Notifications',
        PermissionRequest::LOCAL_NETWORK => 'Local Network',
        PermissionRequest::LOOPBACK_NETWORK => 'Apps on This Mac',
    ];
    /** What a site asks to connect to with Chromium's Local Network Access permissions, as the prompt words it. */
    private const PERMISSION_NETWORK_TARGETS = [
        PermissionRequest::LOCAL_NETWORK => 'devices on your local network',
        PermissionRequest::LOOPBACK_NETWORK => 'apps and services on this Mac',
    ];
    /** Seconds between looks at whether a waiting site permission request can be asked. */
    private const PERMISSION_WAIT_LOOK = 0.25;

    /** The prompt's sentence for the permissions a site asks for together, null when one of them is not known. @param list<string> $kinds */
    public static function permissionQuestion(string $origin, array $kinds): ?string
    {
        $uses = [];
        $targets = [];
        foreach ($kinds as $kind) {
            if (!isset(self::PERMISSION_LABELS[$kind])) {
                return null;
            }
            if (isset(self::PERMISSION_NETWORK_TARGETS[$kind])) {
                $targets[] = String(localized: self::PERMISSION_NETWORK_TARGETS[$kind]);
            } else {
                $uses[] = String(localized: self::PERMISSION_LABELS[$kind]);
            }
        }
        // The site is named as an address shows it: the scheme's own port is not written.
        $site = preg_replace('~^(https://.+):443$|^(http://.+):80$~', '$1$2', $origin);
        // A list is joined by the language's own word, a message of its own.
        $used = implode(String(localized: ' and '), $uses);
        $reached = implode(String(localized: ' and to '), $targets);
        return match (true) {
            $uses !== [] && $targets !== [] => String(
                localized: '{site} wants to use {uses} and to connect to {targets}.',
                site: $site,
                uses: $used,
                targets: $reached,
            ),
            $uses !== [] => String(localized: '{site} wants to use {uses}.', site: $site, uses: $used),
            $targets !== [] => String(
                localized: '{site} wants to connect to {targets}.',
                site: $site,
                targets: $reached,
            ),
            default => null,
        };
    }

    /** Whether the waiting request $wait of a tab is no longer the one the engine holds. */
    private function permissionWaitEnded(string $id, int $wait): bool
    {
        return ($this->permissionWaits[$id] ?? null) !== $wait;
    }

    private function permissionRequested(string $id, PermissionRequest $request): PermissionDecision
    {
        $origin = FaviconCache::origin($request->origin);
        $wait = $this->permissionWaits[$id] = ++$this->permissionWaitCount;
        $said = false;
        // A request that cannot be shown yet waits for its tab to be the one in front, as Chromium's own does for a hidden
        // tab: Chromium counts a dismissal as the user closing the prompt, and after three stops asking for the site for a
        // week. Only a request whose page is gone ends unasked; the log says which, since the site is told nothing.
        while (true) {
            $view = $this->views[$id] ?? null;
            $gone = match (true) {
                $this->closed || $this->window === null || $this->window->isDestroyed() => 'the window is closed',
                $this->permissionWaitEnded($id, $wait) => 'its page loaded another document, or asked again',
                $view === null || $view->isDestroyed() => 'its page is gone',
                $origin === null || FaviconCache::origin($view->page()->url()) !== $origin
                    => 'it is not from the page\'s own origin',
                default => null,
            };
            if ($gone !== null) {
                if (!$this->permissionWaitEnded($id, $wait)) {
                    unset($this->permissionWaits[$id]);
                }
                Logger::debug(
                    "Browser $id site permission request ("
                    . implode(', ', $request->permissions)
                    . ") dismissed without asking: $gone",
                    'browser',
                );
                return PermissionDecision::Dismiss;
            }
            $busy = match (true) {
                $this->permissionPrompt || $this->filePrompt || $this->authPrompt => 'another prompt is open',
                !$this->window->isVisible() => 'the window is not shown',
                !$this->window->isFocused() => 'the window does not have the focus',
                $this->tabs->selection !== $id => 'its tab is not the selected one',
                default => null,
            };
            if ($busy === null) {
                break;
            }
            if (!$said) {
                Logger::debug(
                    "Browser $id site permission request ("
                    . implode(', ', $request->permissions)
                    . ") waits to be asked: $busy",
                    'browser',
                );
                $said = true;
            }
            App::sleep(self::PERMISSION_WAIT_LOOK);
        }
        unset($this->permissionWaits[$id]);
        $question = self::permissionQuestion($origin, $request->permissions);
        if ($question === null) {
            Logger::debug(
                "Browser $id site permission request ("
                . implode(', ', $request->permissions)
                . ') denied without asking: a kind the browser has no words for',
                'browser',
            );
            return PermissionDecision::Deny;
        }
        Logger::debug(
            "Browser $id site permission request (" . implode(', ', $request->permissions) . ') asked of the user',
            'browser',
        );
        $this->permissionPrompt = true;
        try {
            $choice = Dialog::message(new MessageOptions(
                parent: $this->window,
                type: 'question',
                title: String(localized: 'Website Permission'),
                message: $question,
                detail: $this->isPrivate()
                    ? String(
                        localized: 'Only allow if you trust this site. Chromium may remember your choice until this private window closes. macOS may also require system authorization.',
                    )
                    : String(
                        localized: 'Only allow if you trust this site. Chromium may remember your choice in this browser profile. macOS may also require system authorization.',
                    ),
                buttons: [String(localized: 'Allow'), String(localized: 'Block'), String(localized: 'Cancel')],
                defaultButton: 2,
                cancelButton: 2,
            ));
            if (
                $this->window === null
                || $this->window->isDestroyed()
                || $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed()
                || FaviconCache::origin($view->page()->url()) !== $origin
            ) {
                return PermissionDecision::Dismiss;
            }
            return match ($choice->button) {
                0 => PermissionDecision::Allow,
                1 => PermissionDecision::Deny,
                default => PermissionDecision::Dismiss,
            };
        } finally {
            $this->permissionPrompt = false;
        }
    }

    public function showSitePermissions(): void
    {
        if ($this->window === null || $this->window->isDestroyed() || $this->permissionPrompt) {
            return;
        }
        $id = $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        $url = $view === null || $view->isDestroyed() ? '' : $view->page()->url();
        $origin = FaviconCache::origin($url);
        if ($origin === null || $view->page()->isLoading()) {
            $this->report('Open a loaded website to inspect its permissions.');
            return;
        }
        try {
            $lines = [];
            foreach ($view->page()->sitePermissions($url) as $kind => $state) {
                $lines[] =
                    String(localized: self::PERMISSION_LABELS[$kind])
                    . ': '
                    . String(localized: ucfirst($state->value));
            }
            $choice = Dialog::message(new MessageOptions(
                parent: $this->window,
                type: 'info',
                title: String(localized: 'Site Permissions'),
                message: $origin,
                detail: implode("\n", $lines) . "\n\n"
                    . String(
                        localized: 'These are Chromium site settings; macOS and embedding rules may still deny access. Reset removes remembered choices, not active captures. Close related tabs to stop existing access.',
                    ),
                buttons: [String(localized: 'Reset Permissions'), String(localized: 'Done')],
                defaultButton: 1,
                cancelButton: 1,
            ));
            if (
                $choice->button !== 0
                || $this->window === null
                || $this->window->isDestroyed()
                || $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed()
            ) {
                return;
            }
            $this->resetConfirmedSitePermissions($id, $url);
            Dialog::message(new MessageOptions(
                parent: $this->window,
                title: String(localized: 'Site Permissions Reset'),
                message: String(localized: 'Remembered site permissions were reset.'),
                detail: String(localized: 'Close related tabs to stop any already active capture.'),
            ));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** The confirmed current-tab boundary, also exercised by the packaged
     * permission fixture; native code checks the exact origin again. */
    public function resetConfirmedSitePermissions(string $id, string $url): void
    {
        $view = $this->views[$id] ?? null;
        if (
            $this->window === null
            || $this->window->isDestroyed()
            || $this->tabs->selection !== $id
            || $view === null
            || $view->isDestroyed()
            || $view->page()->isLoading()
        ) {
            throw new \RuntimeException('The selected site changed; confirm again.');
        }
        $view->page()->resetSitePermissions($url);
        Logger::info('Browser site permissions reset acknowledged', 'browser');
    }

    public function clearCurrentSiteData(): void
    {
        if ($this->clearingSiteData || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $id = $this->tabs->selection;
        $view = $this->views[$id] ?? null;
        $url = $view === null || $view->isDestroyed() ? '' : $view->page()->url();
        $origin = FaviconCache::origin($url);
        if ($origin === null || $view->page()->isLoading()) {
            $this->report('Open a loaded HTTP(S) website before clearing its data.');
            return;
        }
        if (!$this->mayCloseDownloads($id)) {
            return;
        }
        $this->clearingSiteData = true;
        try {
            $choice = Dialog::message(new MessageOptions(
                parent: $this->window,
                type: 'warning',
                title: String(localized: 'Clear Current Site Data?'),
                message: String(localized: 'Remove stored data for {origin}?', origin: $origin),
                detail: String(
                    localized: 'Cookies and website storage may be removed, including sign-in state. Cookies shared with related sites may also be affected. This is not a full browsing-data or HTTP cache reset. Open pages can create new data again; close other tabs for this site first.',
                ),
                buttons: [String(localized: 'Clear Site Data'), String(localized: 'Cancel')],
                defaultButton: 1,
                cancelButton: 1,
                destructiveButtons: [0],
            ));
            if ($choice->button !== 0) {
                $this->clearingSiteData = false;
                return;
            }
            if (
                $this->tabs->selection !== $id
                || ($this->views[$id] ?? null) !== $view
                || $view->isDestroyed()
                || $view->page()->isLoading()
                || !$this->mayCloseDownloads($id)
            ) {
                throw new \RuntimeException('The selected site changed; confirm again.');
            }
            $weak = \WeakReference::create($this);
            $view->page()->clearSiteData($url, static function (bool $ok) use ($weak, $origin): void {
                $self = $weak->get();
                if ($self === null) {
                    return;
                }
                $self->clearingSiteData = false;
                if (!$ok) {
                    $self->report('Site data clearing was not confirmed.');
                    return;
                }
                Logger::info('Browser site data clear acknowledged', 'browser');
                App::go(static function () use ($weak, $origin): void {
                    $state = $weak->get();
                    if ($state?->window === null || $state->window->isDestroyed()) {
                        return;
                    }
                    Dialog::message(new MessageOptions(
                        parent: $state->window,
                        title: String(localized: 'Site Data Cleared'),
                        message: String(
                            localized: 'Chromium completed the stored-data clear for {origin}.',
                            origin: $origin,
                        ),
                        detail: String(
                            localized: 'Open pages may create new data. Close and reopen the site to start a new visit.',
                        ),
                    ));
                });
            });
        } catch (Throwable $e) {
            $this->clearingSiteData = false;
            $this->report($e->getMessage());
        }
    }

    public function confirmNamedProfileAction(string $id, bool $delete): void
    {
        if (
            $this->preview !== null
            || $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || Profile::resetPending()
            || $this->clearingSiteData
            || !$this->mayCloseDownloads()
        ) {
            return;
        }
        try {
            $name = $this->profiles->name($id);
            if ($delete && $this->spaces->referencesProfile($id)) {
                throw new \RuntimeException(
                    'Delete the spaces using this profile before deleting its login data and identity.',
                );
            }
            $choice = Dialog::message(new MessageOptions(
                parent: $this->window,
                type: 'warning',
                title: $delete
                    ? String(localized: 'Delete Profile and Quit?')
                    : String(localized: 'Reset Profile Data and Quit?'),
                message: $delete
                    ? String(localized: 'Delete profile {name}?', name: $name)
                    : String(localized: 'Reset all data in profile {name}?', name: $name),
                detail: $delete
                    ? String(
                        localized: 'All tabs will close while Chromium shuts down. Only this named profile’s engine data is removed; Default, other profiles, downloaded files and application settings are kept. The name is removed only after disk cleanup succeeds. Reopen AGC Browser to see the result. This cannot be undone.',
                    )
                    : String(
                        localized: 'All tabs will close while Chromium shuts down. Only this named profile’s engine data is removed; Default, other profiles, downloaded files and application settings are kept. The name and ID are kept; its website data will start empty. Reopen AGC Browser to see the result. This cannot be undone.',
                    ),
                buttons: [
                    $delete ? String(localized: 'Delete and Quit') : String(localized: 'Reset and Quit'),
                    String(localized: 'Cancel'),
                ],
                defaultButton: 1,
                cancelButton: 1,
                destructiveButtons: [0],
            ));
            if ($choice->button !== 0 || $this->window->isDestroyed()) {
                return;
            }
            $this->requestNamedProfileAction($id, $delete);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** After explicit confirmation (also used by the isolated lifecycle smoke). */
    public function requestNamedProfileAction(string $id, bool $delete): void
    {
        if ($this->preview !== null) {
            throw new \LogicException('No persistent browser profile in preview');
        }
        $this->profiles->name($id);
        if ($delete && $this->spaces->referencesProfile($id)) {
            throw new \RuntimeException('A space still uses this profile.');
        }
        if (
            $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || Profile::resetPending()
            || $this->clearingSiteData
            || !$this->mayCloseDownloads()
        ) {
            throw new \RuntimeException('Profile action is not available while the browser is busy.');
        }
        if ($delete) {
            Profile::deleteNamedOnQuit($id);
        } else {
            Profile::resetNamedOnQuit($id);
        }
        App::menu()?->itemById('profile-reset-cancel')?->setEnabled(true);
        App::quit();
    }

    /** Save the app catalog first, then acknowledge the native disk result. */
    public function consumeNamedProfileResetResult(): ?NamedProfileResetResult
    {
        if ($this->preview !== null || $this->isPrivate()) {
            throw new \LogicException('Private window cannot acknowledge persistent catalog changes');
        }
        $result = Profile::namedResetResult();
        if ($result === null) {
            return null;
        }
        $this->profiles->applyNamedResetResult($result);
        Profile::ackNamedResetResult($result->token);
        return $result;
    }

    public function resetProfileAndQuit(): void
    {
        if (
            $this->preview !== null
            || $this->isPrivate()
            || $this->window === null
            || $this->window->isDestroyed()
            || Profile::resetPending()
            || $this->clearingSiteData
            || !$this->mayCloseDownloads()
        ) {
            return;
        }
        $choice = Dialog::message(new MessageOptions(
            parent: $this->window,
            type: 'warning',
            title: String(localized: 'Reset All Browser Profiles and Quit?'),
            message: String(localized: 'Delete Chromium data in Default and every named profile?'),
            detail: String(
                localized: 'This removes website sign-ins, cookies, website storage, cache, browser-engine settings and other data held in all profiles. All tabs will close. Profile names are kept, but their website data will start empty. Downloaded files, AGC Browser settings, crash reports and the system Safe Storage key outside the profile are kept. The reset runs only after a normal quit. If quit is delayed, Privacy > Cancel Pending Profile Reset cancels the request. Reopen the app to see the result. This cannot be undone.',
            ),
            buttons: [String(localized: 'Reset and Quit'), String(localized: 'Cancel')],
            defaultButton: 1,
            cancelButton: 1,
            destructiveButtons: [0],
        ));
        if (
            $choice->button !== 0
            || $this->window->isDestroyed()
            || $this->clearingSiteData
            || !$this->mayCloseDownloads()
        ) {
            return;
        }
        try {
            Profile::resetOnQuit();
            App::menu()?->itemById('profile-reset-cancel')?->setEnabled(true);
            App::quit();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function cancelProfileReset(): void
    {
        if ($this->preview !== null) {
            return;
        }
        try {
            Profile::cancelResetOnQuit();
            App::menu()?->itemById('profile-reset-cancel')?->setEnabled(false);
            Logger::info('Browser pending profile reset canceled', 'browser');
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function showProfileResetResult(): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        try {
            $named = Profile::namedResetResult();
            $name = $named === null ? '' : $this->profiles->items[$named->id]->name ?? String(localized: 'Profile');
            $named = $this->consumeNamedProfileResetResult();
            $result = Profile::takeResetResult();
        } catch (Throwable $e) {
            $this->report('Could not apply the previous profile reset result; reopen to retry.');
            return;
        }
        if ($named !== null) {
            Dialog::message(new MessageOptions(
                parent: $this->window,
                type: $named->completed ? 'info' : 'warning',
                title: $named->completed
                    ? (
                        $named->deleteIdentity
                            ? String(localized: 'Profile Deleted')
                            : String(localized: 'Profile Data Reset')
                    )
                    : String(localized: 'Profile Cleanup Incomplete'),
                message: $named->completed
                    ? (
                        $named->deleteIdentity
                            ? String(localized: '{name} was deleted.', name: $name)
                            : String(localized: '{name} has fresh website storage.', name: $name)
                    )
                    : String(
                        localized: 'Cleanup for {name} was not completed; the profile name was kept.',
                        name: $name,
                    ),
                detail: $named->completed
                    ? String(localized: 'Other profiles and application settings were kept.')
                    : String(localized: 'Close other running copies and retry this profile’s reset or deletion.'),
            ));
        }
        if ($result === null || $this->window === null || $this->window->isDestroyed()) {
            return;
        }
        Dialog::message(new MessageOptions(
            parent: $this->window,
            type: $result ? 'info' : 'warning',
            title: $result
                ? String(localized: 'Browser Profiles Reset')
                : String(localized: 'Browser Profile Reset Incomplete'),
            message: $result
                ? String(
                    localized: 'The previous Chromium profile data was removed. This launch uses fresh profile storage.',
                )
                : String(localized: 'The previous profile reset was not completed; old data may remain.'),
            detail: $result
                ? String(
                    localized: 'Browser settings, downloaded files, crash reports and the system Safe Storage key outside the profile were kept.',
                )
                : String(
                    localized: 'Close any other running copies, then try Reset All Browser Profiles and Quit again.',
                ),
        ));
    }

    public function shareCrashReport(): void
    {
        if (!CrashReporter::canShare()) {
            Dialog::message(new MessageOptions(
                parent: $this->window,
                title: String(localized: 'Crash Report'),
                message: String(localized: 'No local crash report is available to share.'),
            ));
            return;
        }
        $this->confirmCrashShare(
            String(localized: 'Share Crash Report?'),
            String(localized: 'Upload one sanitized crash report to the developer server?'),
        );
    }

    /** The one consent for sharing a crash report, from the menu or from the notice after a crash: nothing leaves this Mac before Share Report. */
    private function confirmCrashShare(string $title, string $message): void
    {
        $choice = Dialog::message(new MessageOptions(
            parent: $this->window,
            type: 'question',
            title: $title,
            message: $message,
            detail: String(
                localized: 'The report contains app and engine versions, OS architecture and code stack symbols. No browsing history, cookies, passwords, logs or file paths. Anyone with the generated link can view the report until it expires.',
            ),
            buttons: [String(localized: 'Share Report'), String(localized: 'Cancel')],
            defaultButton: 1,
            cancelButton: 1,
        ));
        if ($choice->button !== 0) {
            return;
        }
        $link = CrashReporter::shareLatest();
        if ($link === null) {
            Dialog::message(new MessageOptions(
                parent: $this->window,
                type: 'warning',
                title: String(localized: 'Crash Report'),
                message: String(localized: 'Could not share the report. It remains on this Mac; try again later.'),
            ));
            return;
        }
        $message = String(localized: 'The report link was copied. Send it to the developer.');
        try {
            Clipboard::writeText($link);
        } catch (Throwable $e) {
            $message = String(localized: 'Report shared. Copy the link below and send it to the developer.');
        }
        Dialog::message(new MessageOptions(
            parent: $this->window,
            title: String(localized: 'Crash Report Shared'),
            message: $message,
            detail: $link,
        ));
    }

    /** This preview keeps downloads with their source page; do not tear it down while active. */
    public function mayCloseDownloads(?string $tab = null): bool
    {
        if ($this->downloads->active($tab) === 0) {
            return true;
        }
        foreach ($this->downloads->items as $row) {
            if ($row['status'] === DownloadStatus::AwaitingDestination) {
                return false;
            } // the save panel is already visible
        }
        $this->showDownloads();
        Logger::warn('Browser close deferred until downloads finish or are canceled', 'browser');
        return false;
    }

    public function downloadControl(int $id, string $action): void
    {
        $row = $this->downloads->items[$id] ?? null;
        if ($row === null || !$row['status']->active()) {
            return;
        }
        $view = $this->views[$row['tab']] ?? null;
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        try {
            $page = $view->page();
            $ok = match ($action) {
                'cancel' => $page->cancelDownload($id),
                'pause' => $page->pauseDownload($id),
                'resume' => $page->resumeDownload($id),
            };
            if (!$ok) {
                Logger::warn('Browser download control not available yet', 'browser');
            }
        } catch (Throwable $e) {
            Logger::warn('Browser download control failed', 'browser');
        }
    }

    public function revealDownload(int $id): void
    {
        $row = $this->downloads->items[$id] ?? null;
        if (
            $row !== null
            && $row['status'] === DownloadStatus::Completed
            && $row['quarantined']
            && is_file($row['path'])
        ) {
            Shell::showItemInFolder($row['path']); // explicit reveal, never open/execute
        }
    }
}
