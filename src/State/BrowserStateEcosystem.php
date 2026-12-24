<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{
    App,
    Clipboard,
    Dialog,
    FileFilter,
    OpenDialogOptions,
    PathName,
    SaveDialogOptions,
    TitleEvent,
    WebEngine,
    WebView,
    WebViewOptions
};
use MyPHP\Plugins\Chromium\{Profile, Runtime};
use Throwable;
use WeakReference;

/** AI Assistant, DevMCP, Extensions, MCP Client, Look It Up, Tidy Suite, Notes/Easels & Live PRs methods for BrowserState. */
trait BrowserStateEcosystem
{
    // --- M5.2 & M5.3: AI Assistant & DevMCPServer ---
    public function setAiAssistantEnabled(bool $on): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->aiAssistantEnabled = $on;
        if (!$on) {
            $this->aiSidebarVisible = false;
        }
        try {
            $this->profiles->setAiAssistantEnabled($on);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function setAiConfig(string $provider, string $endpoint, string $model): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setAiConfig($provider, $endpoint, $model);
            $this->aiProvider = $this->profiles->aiProvider();
            $this->aiEndpoint = $this->profiles->aiEndpoint();
            $this->aiModel = $this->profiles->aiModel();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function toggleAiSidebar(): void
    {
        if ($this->isPrivate() || $this->closed || !$this->aiAssistantEnabled) {
            return;
        }
        $this->aiSidebarVisible = !$this->aiSidebarVisible;
    }

    public function clearAiChat(): void
    {
        $this->aiMessages = [];
        $this->aiDraft = '';
    }

    public function sendAiMessage(?string $overrideReply = null): void
    {
        if (
            $this->preview !== null
            || $this->isPrivate()
            || $this->closed
            || !$this->aiAssistantEnabled
            || $this->aiLoading
        ) {
            return;
        }
        $text = trim($this->aiDraft);
        if ($text === '') {
            return;
        }
        $this->aiDraft = '';
        $this->aiMessages[] = ['id' => Profile::newId(), 'role' => 'user', 'content' => $text];
        if ($overrideReply !== null) {
            $this->aiMessages[] = ['id' => Profile::newId(), 'role' => 'assistant', 'content' => $overrideReply];
            return;
        }
        $tab = $this->tabs->active();
        $ctx = $tab !== null && $tab['url'] !== 'about:blank' ? ['title' => $tab['title'], 'url' => $tab['url']] : null;
        $msgs = $this->aiMessages;
        $endpoint = $this->aiEndpoint;
        $model = $this->aiModel;
        $key = $this->aiApiKey;
        $this->aiLoading = true;
        $replyId = Profile::newId();
        $this->aiMessages[] = ['id' => $replyId, 'role' => 'assistant', 'content' => '…'];
        $replyIdx = count($this->aiMessages) - 1;
        App::go(function () use ($endpoint, $model, $key, $msgs, $ctx, $replyIdx, $replyId): void {
            try {
                $reply = BrowserAIAssistant::streamChat($endpoint, $model, $key, $msgs, $ctx, function (
                    string $_chunk,
                    string $full,
                ) use ($replyIdx, $replyId): void {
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
                if (!$this->closed) {
                    $this->aiLoading = false;
                }
            }
        });
    }

    public function setDevMcpEnabled(bool $on): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->devMcpEnabled = $on;
        try {
            $this->profiles->setDevMcpEnabled($on);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
        if ($this->onDevMcpToggle !== null) {
            ($this->onDevMcpToggle)($on);
        }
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
            if ($this->isPrivate()) {
                return $e['enabled'] && $e['allowInPrivate'];
            }
            return $e['shared'] || $e['profileId'] === $prof;
        }));
    }

    public function refreshWebStore(): void
    {
        if ($this->preview !== null || $this->closed || $this->isPrivate() || !Runtime::webStoreSupported()) {
            return;
        }
        $profile = $this->activeProfile();
        try {
            if ($profile !== null) {
                Profile::prepare($profile);
            }
            $rows = Runtime::webStoreItems($profile);
            if ($rows !== null && !$this->closed) {
                $this->storeInventory[$profile ?? ''] = $rows;
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** @return list<array{id:string,name:string,version?:string,enabled?:bool}> */
    public function webStoreRows(): array
    {
        if ($this->closed || $this->isPrivate()) {
            return [];
        }
        $key = $this->activeProfile() ?? '';
        return array_values(
            array_column($this->storeInventory[$key] ?? [], null, 'id')
            + array_column($this->storeSuggestions[$key] ?? [], null, 'id'),
        );
    }

    public function actOnWebStoreItem(?string $profile, string $id, string $action): void
    {
        if (
            $this->closed
            || $this->isPrivate()
            || $this->preview !== null
            || $profile !== $this->activeProfile()
            || !preg_match('/^[a-p]{32}$/D', $id)
        ) {
            return;
        }
        $item = array_column($this->webStoreRows(), null, 'id')[$id] ?? null;
        if ($item === null) {
            return;
        }
        if ($action === 'review') {
            $this->window?->focus();
            $this->openTab('https://chromewebstore.google.com/detail/' . $id);
            return;
        }
        if (!isset($item['enabled']) || !in_array($action, ['enable', 'disable', 'remove'], true)) {
            return;
        }
        if ($action === 'remove') {
            $choice = Dialog::message(new \MyPHP\MessageOptions(
                type: 'warning',
                title: String(localized: 'Extensions'),
                message: String(localized: 'Delete {name}?', name: $item['name']),
                detail: $id,
                buttons: [String(localized: 'Remove'), String(localized: 'Cancel')],
                defaultButton: 1,
                cancelButton: 1,
                destructiveButtons: [0],
            ));
            if ($choice->button !== 0 || $this->closed || $profile !== $this->activeProfile()) {
                return;
            }
        }
        if (!Runtime::manageWebStoreItem($profile, $id, $action)) {
            $this->report('The operation couldn’t be completed.');
        }
        $this->refreshWebStore();
    }

    public function canInstallWebStoreExtension(): bool
    {
        return (
            !$this->closed
            && !$this->isPrivate()
            && $this->preview === null
            && \MyPHP\Plugins\Chromium\Runtime::webStoreSupported()
            && BrowserExtensions::webStoreId($this->tabs->active()['url'] ?? '') !== null
            && $this->activeView()?->page() !== null
        );
    }

    public function installSelectedWebStoreExtension(): bool
    {
        if (!$this->canInstallWebStoreExtension()) {
            return false;
        }
        $page = $this->activeView()?->page();
        $id = $page === null ? null : BrowserExtensions::webStoreId($page->url());
        if ($id === null) {
            return false;
        }
        $weak = WeakReference::create($this);
        $started = $page->installWebStoreExtension($id, static function (?bool $installed) use ($weak): void {
            $state = $weak->get();
            if ($state === null || $state->closed || $installed === null) {
                return;
            }
            if ($installed) {
                $state->refreshWebStore();
                $state->showToast('puzzlepiece.extension', String(localized: 'Extension installed'));
            } else {
                $state->report('The operation couldn’t be completed.');
            }
        });
        if (!$started) {
            $this->report('The operation couldn’t be completed.');
        }
        return $started;
    }

    public function pickUnpackedExtension(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $paths = Dialog::open(new OpenDialogOptions(
            parent: $this->window,
            title: String(localized: 'Choose Extension Folder, .zip or .crx'),
            files: true,
            directories: true,
            filters: [new FileFilter(String(localized: 'Browser Extension'), ['zip', 'crx'])],
        ));
        if ($paths !== null && isset($paths[0])) {
            $this->beginInstallExtension($paths[0]);
        }
    }

    public function beginInstallExtension(string $dir): bool
    {
        if ($this->isPrivate() || $this->closed) {
            return false;
        }
        try {
            $meta = BrowserExtensions::inspectSource($dir);
            if ($meta['manifestVersion'] !== 3) {
                $this->report('This version of AGC Browser cannot run Manifest V2 extensions.');
                return false;
            }
            $meta['consentLines'] = BrowserExtensions::describePermissions(
                $meta['permissions'],
                $meta['hostPermissions'],
            );
            $this->pendingExtensionConsent = $meta;
            return true;
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return false;
        }
    }

    public function cancelInstallExtension(): void
    {
        $this->pendingExtensionConsent = null;
    }

    public function confirmInstallExtension(?string $stageRoot = null, bool $shared = true): ?string
    {
        if ($this->isPrivate() || $this->closed || $this->pendingExtensionConsent === null) {
            return null;
        }
        $meta = $this->pendingExtensionConsent;
        $this->pendingExtensionConsent = null;
        $id = Profile::newId();
        $dest = rtrim($stageRoot ?? $this->extensionsDir(), '/') . '/' . $id;
        try {
            BrowserExtensions::stageDirectory($meta['sourcePath'], $dest);
            $list = $this->profiles->extensions();
            $list[] = [
                'id' => $id,
                'name' => $meta['name'],
                'version' => $meta['version'],
                'manifestVersion' => $meta['manifestVersion'],
                'description' => $meta['description'],
                'path' => $dest,
                'profileId' => $shared ? null : $this->activeProfile(),
                'shared' => $shared,
                'enabled' => true,
                'allowInPrivate' => false,
                'popup' => $meta['popup'] ?? null,
                'permissions' => $meta['permissions'],
                'hostPermissions' => $meta['hostPermissions'],
            ];
            $this->profiles->setExtensions($list);
            $this->showToast(
                'puzzlepiece.extension',
                String(localized: 'Installed {name}', name: $meta['name']),
                String(localized: 'Restart to activate in Chromium'),
            );
            return $id;
        } catch (Throwable $e) {
            BrowserExtensions::removeDirectory($dest);
            $this->report($e->getMessage());
            return null;
        }
    }

    public function setExtensionEnabled(string $id, bool $enabled): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = $this->profiles->extensions();
        foreach ($list as &$e) {
            if ($e['id'] === $id) {
                $e['enabled'] = $enabled;
                break;
            }
        }
        unset($e);
        $this->profiles->setExtensions($list);
    }

    public function setExtensionAllowInPrivate(string $id, bool $allow): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = $this->profiles->extensions();
        foreach ($list as &$e) {
            if ($e['id'] === $id) {
                $e['allowInPrivate'] = $allow;
                break;
            }
        }
        unset($e);
        $this->profiles->setExtensions($list);
    }

    public function uninstallExtension(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        if (($this->activeExtensionPopup['id'] ?? null) === $id) {
            $this->closeExtensionPopup();
        }
        $list = $this->profiles->extensions();
        $kept = [];
        foreach ($list as $e) {
            if ($e['id'] === $id) {
                BrowserExtensions::removeDirectory($e['path']);
                continue;
            }
            $kept[] = $e;
        }
        $this->profiles->setExtensions($kept);
        $this->showToast('puzzlepiece.extension', String(localized: 'Extension removed'));
    }

    /** Opens an installed extension's default_popup HTML in a floating popover (ref: Nook Extension toolbar popup). */
    public function openExtensionPopup(string $id): bool
    {
        if ($this->preview !== null || $this->closed) {
            return false;
        }
        if (($this->activeExtensionPopup['id'] ?? null) === $id) {
            $this->closeExtensionPopup();
            return true;
        }
        $ext = null;
        foreach ($this->extensionsForCurrentProfile() as $e) {
            if ($e['id'] === $id && $e['enabled']) {
                $ext = $e;
                break;
            }
        }
        if ($ext === null) {
            return false;
        }
        $this->closeExtensionPopup();
        $popupRel = $ext['popup'] ?? null;
        $html = '';
        if ($popupRel !== null) {
            $full = rtrim($ext['path'], '/') . '/' . ltrim($popupRel, '/');
            if (is_file($full) && !is_link($full)) {
                $html = substr((string) @file_get_contents($full), 0, 131072);
            }
        }
        if ($html === '') {
            $html =
                '<!doctype html><html><body style="font-family:-apple-system,sans-serif;padding:16px"><h3>'
                . htmlspecialchars($ext['name'], ENT_QUOTES, 'UTF-8')
                . '</h3><p>Version '
                . htmlspecialchars($ext['version'], ENT_QUOTES, 'UTF-8')
                . '</p></body></html>';
        }
        $view = null;
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try {
                $dataUrl = 'data:text/html;charset=utf-8,' . rawurlencode($html);
                $view = new WebView($this->window, new WebViewOptions(engine: WebEngine::Chromium, url: $dataUrl));
            } catch (Throwable) {
            }
        }
        $this->activeExtensionPopup = ['id' => $ext['id'], 'name' => $ext['name'], 'html' => $html, 'view' => $view];
        return true;
    }

    public function closeExtensionPopup(): void
    {
        if ($this->activeExtensionPopup === null) {
            return;
        }
        ($this->activeExtensionPopup['view'] ?? null)?->destroy();
        $this->activeExtensionPopup = null;
    }

    // --- M5.2b: MCP Client Servers & Look It Up Multi-Page Research ---
    /** @return list<array{id:string,name:string,url:string,enabled:bool}> */
    public function mcpServers(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->mcpServers();
    }

    public function addMcpServer(string $name, string $url): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $name = trim($name);
        $url = trim($url);
        if ($name === '' || !BrowserAIAssistant::validEndpoint($url)) {
            return null;
        }
        $list = $this->profiles->mcpServers();
        $id = Profile::newId();
        $list[] = ['id' => $id, 'name' => $name, 'url' => $url, 'enabled' => true];
        $this->profiles->setMcpServers($list);
        $this->newMcpName = $this->newMcpUrl = '';
        return $id;
    }

    public function deleteMcpServer(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = array_values(array_filter($this->profiles->mcpServers(), static fn(array $s) => $s['id'] !== $id));
        $this->profiles->setMcpServers($list);
    }

    /** Runs a Look It Up multi-page web research digest (ref: Nook v1.7.0 LookupManager). */
    public function runLookItUp(string $query, ?array $mockSources = null): void
    {
        if ($this->preview !== null) {
            return;
        }
        $q = trim($query);
        if ($this->closed || $q === '') {
            return;
        }
        $this->dismissAddress();
        if ($mockSources !== null) {
            $this->lookupLoading = false;
            $this->lookupResult = BrowserLookItUp::buildDigest($q, $mockSources);
            return;
        }
        $this->lookupLoading = true;
        $this->lookupResult = [
            'query' => $q,
            'summary' => String(localized: 'Searching web sources…'),
            'sources' => [],
        ];
        App::go(function () use ($q): void {
            try {
                $sources = BrowserLookItUp::fetchSources($q, 4);
                $aiSum = null;
                if (!$this->isPrivate() && $this->aiAssistantEnabled && $sources !== []) {
                    $context = array_map(
                        static fn(array $s) => $s['title'] . ' (' . $s['host'] . '): ' . $s['snippet'],
                        $sources,
                    );
                    try {
                        $aiSum = BrowserAIAssistant::sendChat($this->aiEndpoint, $this->aiModel, $this->aiApiKey, [
                            [
                                'id' => 'lu',
                                'role' => 'user',
                                'content' =>
                                    "Synthesize a concise answer for \"{$q}\" from these sources:\n"
                                        . implode("\n", $context),
                            ],
                        ]);
                    } catch (Throwable) {
                    }
                }
                if (!$this->closed) {
                    $this->lookupResult = BrowserLookItUp::buildDigest($q, $sources, $aiSum);
                }
            } finally {
                if (!$this->closed) {
                    $this->lookupLoading = false;
                }
            }
        });
    }

    public function dismissLookItUp(): void
    {
        $this->lookupResult = null;
        $this->lookupLoading = false;
    }

    // --- M6.1: Arc Max / Tidy Suite, Media Mini-Player & Ask on Page ---
    public function setTidyTabTitles(bool $on): void
    {
        $this->tidyTabTitles = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setTidyTabTitles($on);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function setTidyDownloads(bool $on): void
    {
        $this->tidyDownloads = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setTidyDownloads($on);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function setAutoPiP(bool $on): void
    {
        $this->autoPiP = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setAutoPiP($on);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    /** Controls HTML5 media playback on $tabId (0 = play/pause, 1 = next, -1 = previous). */
    public function mediaControl(string $tabId, int $action): void
    {
        $view = $this->views[$tabId] ?? null;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'mediaControl')) {
            try {
                $view->page()->mediaControl($action);
            } catch (Throwable) {
            }
        }
    }

    /** Shortens a tab's title using BrowserTidy::tidyTitle() and sets it as customTitle. */
    public function tidyTabTitle(string $id): bool
    {
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) {
            return false;
        }
        $clean = BrowserTidy::tidyTitle($row['customTitle'] ?? $row['title']);
        if ($clean === '' || $clean === ($row['customTitle'] ?? $row['title'])) {
            return false;
        }
        $this->tabs->update($id, ['customTitle' => $clean]);
        if (($sid = $row['savedId'] ?? null) !== null && !$this->isPrivate()) {
            try {
                $this->saved->rename($sid, $clean);
            } catch (Throwable) {
            }
        }
        $this->persistSession();
        return true;
    }

    /** Computes suggested download filename, applying Tidy Downloads when enabled. */
    public function suggestedDownloadName(string $rawName, ?string $tabId = null): string
    {
        if (!$this->tidyDownloads) {
            return $rawName;
        }
        $tab = $tabId !== null ? $this->tabs->items[$tabId] ?? null : $this->tabs->active();
        return BrowserTidy::tidyDownloadFilename($rawName, $tab['title'] ?? '', $tab['url'] ?? '');
    }

    /** Arc Max Ask on Page: answers $this->find->query about the active tab inside Cmd+F bar. */
    public function askOnPage(?string $overrideAnswer = null): void
    {
        if ($this->isPrivate() || $this->closed || !$this->aiAssistantEnabled) {
            return;
        }
        $q = trim($this->find->query);
        if ($q === '') {
            return;
        }
        if ($overrideAnswer !== null) {
            $this->find->asking = false;
            $this->find->askAnswer = trim($overrideAnswer);
            return;
        }
        $tab = $this->tabs->active();
        $ctx = $tab !== null && $tab['url'] !== 'about:blank' ? ['title' => $tab['title'], 'url' => $tab['url']] : null;
        $this->find->asking = true;
        $this->find->askAnswer = '…';
        $ep = $this->aiEndpoint;
        $model = $this->aiModel;
        $key = $this->aiApiKey;
        App::go(function () use ($ep, $model, $key, $q, $ctx): void {
            try {
                $ans = BrowserAIAssistant::streamChat(
                    $ep,
                    $model,
                    $key,
                    [
                        ['id' => 'ask', 'role' => 'user', 'content' => $q],
                    ],
                    $ctx,
                    function (string $_c, string $full): void {
                        if (!$this->closed && $this->find->visible) {
                            $this->find->askAnswer = $full;
                        }
                    },
                );
                if (!$this->closed && $this->find->visible) {
                    $this->find->askAnswer = $ans;
                }
            } catch (Throwable $e) {
                if (!$this->closed && $this->find->visible) {
                    $this->find->askAnswer = 'Error: ' . $e->getMessage();
                }
            } finally {
                if (!$this->closed) {
                    $this->find->asking = false;
                }
            }
        });
    }

    // --- M6.2: Multi-Window Live Workspace Sync ---
    public function notifyWorkspaceMutated(): void
    {
        if (!$this->isPrivate() && $this->onWorkspaceMutated !== null) {
            ($this->onWorkspaceMutated)($this);
        }
    }

    public function syncFromSiblingWindow(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->sidebarWidth = $this->profiles->sidebarWidth();
        $this->searchEngine = $this->profiles->searchEngine();
        $this->siblingTabsChanged(); // a space another window removed, and its tabs
    }

    // --- M6.3: Built-in Notes & Easels ---
    /** @return list<BrowserNoteRecord> */
    public function spaceNotes(): array
    {
        return $this->isPrivate() ? [] : $this->notes->forSpace($this->spaces->selection);
    }

    public function activeNote(): ?BrowserNoteRecord
    {
        return $this->activeNoteId !== null && !$this->isPrivate() ? $this->notes->get($this->activeNoteId) : null;
    }

    public function createNote(?string $title = null): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $row = $this->notes->create(
            $this->spaces->selection,
            BrowserNoteRecord::NOTE,
            $title ?? String(localized: 'Untitled Note'),
        );
        $this->openNote($row->noteId);
        $this->notifyWorkspaceMutated();
        return $row->noteId;
    }

    public function createEasel(?string $title = null): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $row = $this->notes->create(
            $this->spaces->selection,
            BrowserNoteRecord::EASEL,
            $title ?? String(localized: 'Untitled Easel'),
        );
        $this->openNote($row->noteId);
        $this->notifyWorkspaceMutated();
        return $row->noteId;
    }

    public function openNote(string $noteId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $row = $this->notes->get($noteId);
        if ($row === null) {
            return;
        }
        $this->activeNoteId = $row->noteId;
        $this->closeHistory(restoreTab: false);
        $this->noteDraftTitle = $row->title;
        $this->noteDraftBody = $row->body;
        $this->easelCardTitle = $this->easelCardText = '';
    }

    public function closeNote(): void
    {
        $this->activeNoteId = null;
    }

    public function saveActiveNote(): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return;
        }
        $this->notes->update($this->activeNoteId, $this->noteDraftTitle, $this->noteDraftBody);
        $this->notifyWorkspaceMutated();
        $this->showToast('doc.text', String(localized: 'Note saved'));
    }

    public function addCardToActiveEasel(string $title, string $text, string $url = ''): ?string
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return null;
        }
        $cid = $this->notes->addEaselCard($this->activeNoteId, $title, $text, $url);
        if ($cid !== null) {
            $this->easelCardTitle = $this->easelCardText = '';
            $this->notifyWorkspaceMutated();
        }
        return $cid;
    }

    public function removeCardFromActiveEasel(string $cardId): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return;
        }
        $this->notes->removeEaselCard($this->activeNoteId, $cardId);
        $this->notifyWorkspaceMutated();
    }

    public function moveEaselCard(string $cardId, float $x, float $y): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return;
        }
        $this->notes->moveEaselCard($this->activeNoteId, $cardId, $x, $y);
        $this->notifyWorkspaceMutated();
    }

    public function dragEaselDraw(float $sx, float $sy, float $x, float $y): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return;
        }
        if ($this->easelTool === 'pen') {
            if ($this->easelLiveStroke === []) {
                $this->easelLiveStroke[] = [$sx, $sy];
            }
            $this->easelLiveStroke[] = [$x, $y];
        } elseif ($this->easelTool === 'arrow' || $this->easelTool === 'box') {
            $this->easelLiveShape = [
                'kind' => $this->easelTool,
                'color' => $this->easelColor,
                'x1' => $sx,
                'y1' => $sy,
                'x2' => $x,
                'y2' => $y,
            ];
        }
    }

    public function endEaselDraw(): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            $this->easelLiveStroke = [];
            $this->easelLiveShape = null;
            return;
        }
        if ($this->easelTool === 'pen' && count($this->easelLiveStroke) >= 2) {
            $this->notes->addEaselStroke(
                $this->activeNoteId,
                $this->easelLiveStroke,
                $this->easelColor,
                $this->easelStrokeWidth,
            );
            $this->notifyWorkspaceMutated();
        } elseif ($this->easelLiveShape !== null) {
            $sh = $this->easelLiveShape;
            $this->notes->addEaselShape(
                $this->activeNoteId,
                $sh['kind'],
                $sh['x1'],
                $sh['y1'],
                $sh['x2'],
                $sh['y2'],
                $sh['color'],
            );
            $this->notifyWorkspaceMutated();
        }
        $this->easelLiveStroke = [];
        $this->easelLiveShape = null;
    }

    public function undoEaselDrawing(): bool
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return false;
        }
        $ok = $this->notes->undoEaselDrawing($this->activeNoteId);
        if ($ok) {
            $this->notifyWorkspaceMutated();
        }
        return $ok;
    }

    public function clearEaselDrawings(): void
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return;
        }
        $this->notes->clearEaselDrawings($this->activeNoteId);
        $this->notifyWorkspaceMutated();
    }

    public function easelCardImage(string $path): ?\MyPHP\UI\Image
    {
        if ($path === '' || !is_file($path)) {
            return null;
        }
        if (isset($this->easelImages[$path])) {
            return $this->easelImages[$path];
        }
        try {
            $bytes = @file_get_contents($path);
            if (is_string($bytes) && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
                return $this->easelImages[$path] = \MyPHP\UI\Image::fromBytes($bytes, 512);
            }
        } catch (Throwable) {
        }
        return null;
    }

    public function captureActiveTabToEasel(?string $captureDir = null): ?string
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return null;
        }
        $tab = $this->tabs->active();
        if ($tab === null || $tab['url'] === 'about:blank') {
            return null;
        }
        $dir = rtrim($captureDir ?? rtrim(App::path(PathName::UserData), '/') . '/Easels', '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $pngPath = $dir . '/' . Profile::newId() . '.png';
        $captured = false;
        $view = $this->activeView();
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'captureToFile')) {
            $captured = $view->page()->captureToFile($pngPath);
        }
        $cid = $this->notes->addEaselCard(
            $this->activeNoteId,
            $this->tabLabel($tab),
            $tab['url'],
            $tab['url'],
            $captured ? $pngPath : '',
        );
        if ($cid !== null) {
            $this->notifyWorkspaceMutated();
            $this->showToast('camera.viewfinder', String(localized: 'Captured tab to Easel'));
        }
        return $cid;
    }

    public function refreshEaselSnapshot(string $cardId): bool
    {
        if ($this->isPrivate() || $this->closed || $this->activeNoteId === null) {
            return false;
        }
        $note = $this->activeNote();
        if ($note === null) {
            return false;
        }
        foreach ($note->easelCards() as $c) {
            if ($c['id'] !== $cardId || $c['url'] === '') {
                continue;
            }
            foreach ($this->tabs->items as $tid => $t) {
                if (
                    ($t['url'] ?? '') === $c['url']
                    && isset($this->views[$tid])
                    && !$this->views[$tid]->isDestroyed()
                    && method_exists($this->views[$tid]->page(), 'captureToFile')
                    && $c['imagePath'] !== ''
                ) {
                    if ($this->views[$tid]->page()->captureToFile($c['imagePath'])) {
                        unset($this->easelImages[$c['imagePath']]);
                        $this->showToast('arrow.clockwise', String(localized: 'Snapshot refreshed'));
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public function deleteNote(string $noteId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        if ($this->activeNoteId === $noteId) {
            $this->activeNoteId = null;
        }
        $this->notes->remove($noteId);
        $this->notifyWorkspaceMutated();
    }

    // --- M6.4: Site-Aware Live Folders (GitHub PRs) ---
    public function setLiveGithubRepo(string $repo): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $norm = BrowserLiveFeeds::normalizeRepo($repo);
        $this->liveGithubRepo = $this->liveGithubRepoDraft = $norm;
        $this->livePrs = [];
        try {
            $this->profiles->setLiveGithubRepo($norm);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
        if ($norm !== '') {
            $this->showToast('arrow.triangle.pull', String(localized: 'Live PR folder set to {repo}', repo: $norm));
        }
    }

    public function toggleLivePrsExpanded(): void
    {
        $this->livePrsExpanded = !$this->livePrsExpanded;
    }

    public function refreshLivePrs(?string $mockJson = null): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->closed || $this->liveGithubRepo === '') {
            return;
        }
        if ($mockJson !== null) {
            $this->livePrsLoading = false;
            $this->livePrs = BrowserLiveFeeds::parseGitHubPrsJson($mockJson);
            return;
        }
        if ($this->livePrsLoading) {
            return;
        }
        $this->livePrsLoading = true;
        $repo = $this->liveGithubRepo;
        $tok = getenv('GITHUB_TOKEN');
        $token = is_string($tok) ? trim($tok) : '';
        App::go(function () use ($repo, $token): void {
            try {
                $prs = BrowserLiveFeeds::fetchGitHubPrs($repo, $token);
                if (!$this->closed && $this->liveGithubRepo === $repo) {
                    $this->livePrs = $prs;
                }
            } finally {
                if (!$this->closed) {
                    $this->livePrsLoading = false;
                }
            }
        });
    }
}
