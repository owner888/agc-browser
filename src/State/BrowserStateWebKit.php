<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{Session, WebView};
use WeakReference;

/** Each iPad window can present its own private workspace. */
trait BrowserStateWebKit
{
    private ?WeakReference $privateOwner = null;
    private ?self $privateWorkspace = null;
    private ?\Closure $privateBody = null;

    /** @var ?\WeakMap<\MyPHP\UI\Image,array{string,string}> document and WebKit's raster, only while its image lives */
    private ?\WeakMap $webKitIcons = null;

    private function acceptWebKitIcon(string $id, string $url, string $png, \MyPHP\UI\Image $image): void
    {
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || $tab['url'] !== $url || !$tab['showWeb'] || $tab['pendingUrl'] !== null) {
            return;
        }
        $this->tabs->update($id, ['favicon' => $image]);
        if (!$this->profiles->webKitWorkspace || $this->isPrivate() || !self::restorableWebKitURL($url)) {
            return;
        }
        // A user may save before or after WebKit supplies its 32 px raster.
        // Do not key by origin: another page or login can have a different icon.
        $this->webKitIcons ??= new \WeakMap();
        $this->webKitIcons[$image] = [$url, $png];
        $saved = $tab['savedId'] === null ? null : $this->saved->items[$tab['savedId']] ?? null;
        if (
            $saved !== null
            && $saved->favicon === null
            && $saved->url === $url
            && isset($this->spaces->items[$saved->spaceId])
            && $this->spaces->items[$saved->spaceId]->profileId === $tab['profileId']
            && $this->webKitSavedPNG($this->tabs->items[$id]) !== null
        ) {
            $this->updateSavedIcon($id, $url, $png, $image);
        }
    }

    private function webKitSavedPNG(array $tab): ?string
    {
        if (
            $this->isPrivate()
            || !$tab['loadCommitted']
            || !$tab['showWeb']
            || $tab['pendingUrl'] !== null
            || $tab['loadError'] !== null
            || $tab['blockedUrl'] !== null
            || $tab['favicon'] === null
        ) {
            return null;
        }
        $source = $this->webKitIcons[$tab['favicon']] ?? null;
        return $source !== null && $source[0] === $tab['url'] ? $source[1] : null;
    }

    private function webKitSession(?string $profile): ?Session
    {
        if (!$this->preview?->browsing()) {
            return null;
        }
        if ($this->changingStorage || $this->websiteStorage?->clearing) {
            throw new \LogicException('Website data removal is in progress');
        }
        return $this->webKitSessions[$profile ?? ''] ??= $this->websiteStorage === null
            ? Session::newEphemeralSession()
            : $this->persistentSession($profile);
    }

    public readonly BrowserWebsiteData $websiteData;
    private ?BrowserWebsiteStorage $websiteStorage = null;
    private bool $changingStorage = false;
    public bool $confirmKeepWebKit = false;

    public function keepsWebsiteData(): bool
    {
        return $this->websiteStorage !== null && !$this->websiteStorage->clearing;
    }

    private function persistentSession(?string $profile): Session
    {
        if (
            $this->websiteStorage === null
            || $this->isPrivate()
            || $profile !== null && !isset($this->profiles->items[$profile])
        ) {
            throw new \LogicException('No regular WebKit profile');
        }
        return Session::newSession('agc-ipad:' . $this->websiteStorage->token . ':' . ($profile ?? 'default'));
    }

    /** Keep authorization requests and single-use responses out of automatic history and tab snapshots. */
    private static function restorableWebKitURL(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (
            !self::validWebKitURL($url)
            || BrowserRouting::isLikelyOAuth($url)
            || $host === 'translate.google.com'
            || str_ends_with($host, '.translate.goog')
        ) {
            return false;
        }
        foreach ([PHP_URL_QUERY, PHP_URL_FRAGMENT] as $part) {
            $fields = rawurldecode((string) parse_url($url, $part));
            if (
                preg_match(
                    '/(?:^|[?&;])(?:code|state|client_id|redirect_uri|response_type|access_token|id_token|refresh_token|oauth_token|oauth_verifier|session_state|samlresponse|samlrequest|relaystate)=/i',
                    $fields,
                ) !== 0
            ) {
                return false;
            }
        }
        return true;
    }

    private static function validWebKitURL(string $url): bool
    {
        try {
            return str_starts_with($url, 'https://') && WebKitPreview::destination($url) === $url;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** Reopen a saved home in this profile's WebKit session, never a
     * serialized Chromium history entry. A copy is an ordinary tab. */
    private function openWebKitSaved(BrowserSavedRecord $row, bool $background, bool $copy = false): ?string
    {
        if ($this->isPrivate() || !$this->isAccessibleSaved($row) || BrowserSavedItems::isFolder($row->kind)) {
            return null;
        }
        if (!$this->preview?->browsing()) {
            $this->rejectPreviewNavigation();
            return null;
        }
        $id = null;
        try {
            $url = WebKitPreview::destination($row->url);
            $id = $this->openPreviewTab($background, $copy ? null : $row->savedId, initial: false);
            if ($id === null) {
                return null;
            }
            if ($this->navigateTab($id, $url) === null) {
                $this->closeTab($id);
                return null;
            }
            $this->syncAddress($id);
            return $id;
        } catch (\Throwable $error) {
            if ($id !== null) {
                $this->closeTab($id);
            }
            $this->report($error->getMessage());
            return null;
        }
    }

    /** No CEF history or native view handles are carried across launches. */
    /** A custom scheme may come from any application. Never accept a truncated launcher event. */
    public static function externalWebKitAddress(string $input): ?string
    {
        if (
            strlen($input) >= 511
            || !preg_match('~^(?:agcbrowser|https)://([a-z0-9.-]+(?:/[a-z0-9_./-]*)?)$~iD', $input, $parts)
        ) {
            return null;
        }
        $url = 'https://' . $parts[1];
        return self::restorableWebKitURL($url) && !BrowserRouting::isLikelyOAuthPopup($url) ? $url : null;
    }

    /** Plain text is a draft, not a URL fallback or a request to search. */
    public static function droppedDraft(\MyPHP\Transfer\Data $data): ?string
    {
        $kind = $data->preferred(\MyPHP\Transfer\Format::URI_LIST, \MyPHP\Transfer\Format::TEXT);
        if (!$kind || count($data->items) !== 1) {
            return null;
        }
        $text = trim($data->read($kind), " \r\n\t");
        if ($kind === \MyPHP\Transfer\Format::URI_LIST || NavigationInput::isAddress($text)) {
            return self::externalWebKitAddress($text) === $text ? $text : null;
        }
        return strlen($text) <= 512 && preg_match('/^[\pL\pM\pN][\pL\pM\pN ,.!?，。？！_-]*$/uD', $text) ? $text : null;
    }

    public function reviewWebKitAddress(string $address, bool $fromDrop = false): void
    {
        $emptyLaunch = !$fromDrop && !$this->tabs->items && $this->draftNewTab && $this->address === '';
        if (
            !$this->preview?->browsing()
            || !$this->canOpenTab()
            || $this->privateWorkspace !== null
            || $this->isPrivate()
            || $this->settingsPresented
            || !$emptyLaunch && ($this->addressPanelVisible() || $this->commandPalette->opening)
            || $this->libraryVisible
            || $this->createMenuVisible
            || $this->moreMenuVisible
            || $this->readerVisible
            || $this->overviewVisible
            || $this->dialog->isVisible
            || $this->themeEditorVisible
            || $this->find->focused
            || $this->linkOffer !== null
            || (
                $fromDrop
                    ? self::droppedDraft(\MyPHP\Transfer\Data::text($address)) !== $address
                    : self::externalWebKitAddress($address) !== $address
            )
        ) {
            return;
        }
        $this->beginAddress(true, true, link: $address);
    }

    public function startWebKitWorkspace(): void
    {
        if ($this->preview === null || $this->closed || $this->isPrivate()) {
            return;
        }
        $this->watchWebKitMemory();
        $this->prepareSavedIcons();
        if ($this->websiteStorage?->clearing) {
            $this->clearWebKitData();
            return;
        }
        if ($this->tabs->items === []) {
            return;
        }
        if ($this->preview->browsing()) {
            $this->ensureActiveLoaded();
        } elseif ($this->window !== null) {
            $this->error = WebKitPreview::LOCAL_ONLY;
            $this->showError = true;
        }
    }

    private function mountRestoredWebKitPage(string $id): ?WebView
    {
        $tab = $this->tabs->items[$id] ?? null;
        if (
            !$this->canRestorePadTabs()
            || $this->window === null
            || $this->window->isDestroyed()
            || !$this->preview?->browsing()
            || !$tab
            || $tab['url'] !== 'about:blank' && !self::validWebKitURL($tab['url'])
        ) {
            return null;
        }
        [, $view] = $this->preview->create(
            $this->window,
            $this->webKitSession($tab['profileId']),
            initial: $tab['url'] === 'about:blank',
            uploads: !$this->isPrivate(),
            historyHosts: !$this->isPrivate(),
        );
        if ($view !== null) {
            $this->views[$id] = $view;
            $this->observePage($view, $id);
            $this->trimWebKitViews($id);
        }
        return $view;
    }

    private function canRememberWebKitTab(array $tab): bool
    {
        return (
            $this->canRestorePadTabs()
            && !$this->isPrivate()
            && !$this->changingStorage
            && $tab['pendingUrl'] === null
            && $tab['loadError'] === null
            && $tab['blockedUrl'] === null
            && !$tab['loading']
            && $tab['loadCommitted']
            && self::restorableWebKitURL($tab['url'])
        );
    }

    /** Space-local menu, newest first. A tab ID never repeats during this session. */
    public function recentWebKitTabs(): array
    {
        if (
            !$this->profiles->webKitWorkspace
            || $this->closed
            || $this->privateWorkspace !== null
            || $this->isPrivate()
        ) {
            return [];
        }
        $profile = $this->activeProfile();
        $space = $this->spaces->selection;
        return array_slice(
            array_values(array_filter(
                array_reverse($this->closedTabs),
                static fn(array $row) => $row['profileId'] === $profile && $row['spaceId'] === $space,
            )),
            0,
            10,
        );
    }

    public function reopenWebKitTab(string $key): void
    {
        if (
            !$this->preview?->browsing()
            || !$this->canOpenTab()
            || !in_array($key, array_column($this->recentWebKitTabs(), 'key'), true)
        ) {
            return;
        }
        foreach ($this->closedTabs as $i => $row) {
            if ($row['key'] !== $key || !self::restorableWebKitURL($row['url'])) {
                continue;
            }
            $id = $this->openPreviewTab(false, initial: false);
            if ($id === null) {
                return;
            }
            try {
                if ($this->navigateTab($id, $row['url']) === null) {
                    $this->closeTab($id);
                    return;
                }
            } catch (\Throwable) {
                $this->closeTab($id);
                $this->report('The operation couldn’t be completed.');
                return;
            }
            array_splice($this->closedTabs, $i, 1);
            $this->syncAddress($id);
            if ($this->libraryVisible) {
                $this->closeLibrary();
            }
            return;
        }
    }

    private function forgetClosedVisits(?string $url = null): void
    {
        if ($this->profiles->webKitWorkspace) {
            $profile = $this->activeProfile();
            $this->closedTabs = array_values(array_filter(
                $this->closedTabs,
                static fn(array $row) => $row['profileId'] !== $profile || $url !== null && $row['url'] !== $url,
            ));
        }
    }

    public function resignWebKitWorkspace(): void
    {
        $this->settingsPresented = false;
        $this->closeReader();
        $this->clearTabPreviews();
        $this->directWebKitLinks = null;
        // WebKit invalidates the document prompt token on background entry.
        // Do not show an obsolete Ask selection or accept its queued action.
        $this->webKitMediaVisible = false;
        $this->webKitMedia = [];
        $this->webKitDisplayVisible = false;
        $this->webKitDisplaySite = null;
        $this->saveWebKitWorkspace();
    }

    /** Save only on consent, scene deactivation and orderly close, never from scrolling or WebKit callbacks. */
    public function saveWebKitWorkspace(): void
    {
        if ($this->padSession !== null && !$this->closed && !$this->isPrivate()) {
            try {
                $this->savePadSession();
            } catch (\Throwable) {
                $this->report('The operation couldn’t be completed.');
            }
            return;
        }
        if (!$this->profiles->webKitWorkspace || $this->isPrivate() || $this->closed || $this->windowKey === '') {
            return;
        }
        try {
            if (!$this->restoreSession) {
                if ($this->sessionTabs->items !== []) {
                    $this->sessionTabs->sync([], [], '', '');
                }
                $this->profiles->sessionWindows()->remove($this->windowKey);
                return;
            }
            $tabs = [];
            foreach ($this->tabs->items as $id => $tab) {
                if ($tab['savedId'] !== null || !self::restorableWebKitURL($tab['url'])) {
                    continue;
                }
                // The desktop snapshot intentionally saves pending destinations.
                // An iPad snapshot must not replay a failed or unfinished request.
                if ($tab['pendingUrl'] !== null) {
                    $tab['title'] = $tab['url'];
                    $tab['pendingUrl'] = null;
                }
                $tabs[$id] = $tab;
            }
            $this->sessionTabs->sync(
                $tabs,
                $this->selectedBySpace,
                $this->spaces->selection,
                $this->tabs->selection,
                recent: $this->recentTabIds,
            );
            $this->mirrorWindow();
        } catch (\Throwable) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    /** @var array<string, array<string, 'desktop'|'mobile'>> Exact hosts per profile; private choices live only in memory. */
    private array $webKitContentModes = [];
    public bool $webKitDisplayVisible = false;
    public ?array $webKitDisplaySite = null;

    public function webKitSiteDisplay(): ?array
    {
        if (
            !$this->preview?->browsing()
            || $this->closed
            || $this->privateWorkspace !== null
            || $this->historyVisible
        ) {
            return null;
        }
        $tab = $this->tabs->active();
        if (
            !$tab
            || !$tab['showWeb']
            || $tab['loading']
            || $tab['pendingUrl'] !== null
            || $tab['loadError'] !== null
            || !self::validWebKitURL($tab['url'])
        ) {
            return null;
        }
        $host = strtolower((string) parse_url($tab['url'], PHP_URL_HOST));
        return [
            'tab' => $tab['id'],
            'url' => $tab['url'],
            'host' => $host,
            'profile' => $tab['profileId'] ?? '',
            'mode' => $this->webKitContentModes[$tab['profileId'] ?? ''][$host] ?? 'default',
        ];
    }

    public function webKitShareURL(): ?string
    {
        $site = $this->webKitSiteDisplay();
        return $site && !$this->isPrivate() && self::restorableWebKitURL($site['url']) ? $site['url'] : null;
    }

    /** Never strip a sensitive field and then translate a different address. */
    public static function translationCandidate(string $url): bool
    {
        return (
            strlen($url) <= 180
            && preg_match('~^https://[a-z0-9.-]+(?:/[a-z0-9_./-]*)?$~iD', $url) === 1
            && self::restorableWebKitURL($url)
            && !BrowserRouting::isLikelyOAuthPopup($url)
            && !preg_match(
                '~/(?:account|auth|session|password|reset|verify|token|payment|checkout|invite|secret|private|oauth|admin)~i',
                $url,
            )
            && !str_ends_with(strtolower($url), '.pdf')
        );
    }

    public function canTranslateWebKitSite(array $site): bool
    {
        return (
            $this->preview !== null
            && !$this->preview->scriptless()
            && !$this->isPrivate()
            && $this->canOpenTab()
            && $site === $this->webKitSiteDisplay()
            && ($this->tabs->active()['secureContent'] ?? false) === true
            && self::translationCandidate($site['url'])
        );
    }

    public function translateWebKitSite(array $site): void
    {
        if (!$this->canTranslateWebKitSite($site)) {
            return;
        }
        $request = $this->documentRequest;
        $locale = \MyPHP\App::locale();
        $target = match ($locale) {
            'zh-Hans' => 'zh-CN',
            'zh-Hant' => 'zh-TW',
            'nb' => 'no',
            default => explode('-', $locale)[0],
        };
        $result = \MyPHP\Dialog::message(new \MyPHP\MessageOptions(
            parent: $this->window,
            type: 'question',
            message: String(localized: 'Send this URL to Google Translate?'),
            detail: $site['url'] . "\n→ " . \MyPHP\I18n::autonym($locale),
            buttons: [String(localized: 'Cancel'), String(localized: 'Open in New Tab')],
            cancelButton: 0,
            defaultButton: 0,
        ));
        if ($result->button === 1 && $request === $this->documentRequest && $this->canTranslateWebKitSite($site)) {
            $this->openTab(self::translationAddress($site['url'], $target));
        }
    }

    public bool $readerVisible = false;
    public string $readerHost = '';
    public int $readerFont = 20;
    /** @var list<string> */
    public array $readerText = [];
    private int $documentRequest = 0;

    public function closeReader(): void
    {
        ++$this->documentRequest;
        $this->readerVisible = false;
        $this->readerHost = '';
        $this->readerText = [];
    }

    public function openReader(array $site): void
    {
        if ($site !== $this->webKitSiteDisplay() || $this->webKitShareURL() === null) {
            return;
        }
        $request = ++$this->documentRequest;
        $view = $this->activeView();
        try {
            $rows = $view?->page()->articleParagraphs($site['url']) ?? [];
        } catch (\Throwable) {
            $rows = [];
        }
        if (
            $request !== $this->documentRequest
            || $site !== $this->webKitSiteDisplay()
            || $view !== $this->activeView()
        ) {
            return;
        }
        if (!$rows) {
            $this->report('The operation couldn’t be completed.');
            return;
        }
        $this->readerText = $rows;
        $this->readerHost = $site['host'];
        $this->readerVisible = true;
    }

    public function printWebKitSite(array $site): void
    {
        if ($site !== $this->webKitSiteDisplay() || $this->webKitShareURL() === null) {
            return;
        }
        $this->printCurrentPage();
    }

    public function shareWebKitSite(array $site): void
    {
        if ($site !== $this->webKitSiteDisplay() || ($url = $this->webKitShareURL()) === null) {
            return;
        }
        if (\MyPHP\App::isIOS() && !\MyPHP\Native\iOS::share($url)) {
            $this->report(String(localized: 'Share') . ' · ' . String(localized: 'Try Again'));
        }
    }

    public function openWebKitSiteSettings(array $site): void
    {
        if ($this->webKitSiteDisplay() !== $site) {
            return;
        }
        $view = $this->activeView();
        $context =
            !$this->isPrivate() && $view && !$view->isDestroyed() && $view->page()->url() === $site['url']
                ? $view->page()->popupContext()
                : 0;
        $this->webKitDisplaySite = $site + ['popup' => $context];
        $this->webKitDisplayVisible = true;
    }

    public function allowWebKitPopup(array $site): void
    {
        if ($this->webKitDisplaySite !== $site || $this->isPrivate() || ($site['popup'] ?? 0) <= 0) {
            return;
        }
        $this->webKitDisplaySite = null;
        $context = $site['popup'];
        unset($site['popup']);
        if ($this->webKitSiteDisplay() !== $site) {
            return;
        }
        $view = $this->activeView();
        if (!$view || $view->isDestroyed() || !$view->page()->allowNextSameOriginPopup($context)) {
            $this->report('The operation couldn’t be completed.');
            return;
        }
        $this->showToast(
            'macwindow',
            String(localized: 'Allow One Same-Site Pop-Up (20s)'),
            $site['host'],
            tabId: $site['tab'],
        );
    }

    public function setWebKitSiteDisplay(array $site, string $mode): void
    {
        if (
            $this->webKitDisplaySite !== $site
            || $this->webKitSiteDisplay() !== array_diff_key($site, ['popup' => true])
            || !in_array($mode, ['default', 'desktop', 'mobile'], true)
            || $site['mode'] === $mode
        ) {
            return;
        }
        $view = $this->activeView();
        if (!$view || $view->isDestroyed() || $view->page()->isLoading() || $view->page()->url() !== $site['url']) {
            return;
        }
        $this->webKitDisplaySite = null;
        $modes = $this->webKitContentModes[$site['profile']] ?? [];
        unset($modes[$site['host']]);
        if ($mode !== 'default') {
            $modes[$site['host']] = $mode;
            if (count($modes) > 64) {
                array_shift($modes);
            }
        }
        if (!$view->page()->setWebsiteContentModes($modes)) {
            $this->report('The operation couldn’t be completed.');
            return;
        }
        if ($this->profiles->webKitWorkspace && !$this->isPrivate()) {
            try {
                $this->profiles->saveSiteDisplay($site['profile'], $modes);
            } catch (\Throwable) {
                $view->page()->setWebsiteContentModes($this->webKitContentModes[$site['profile']] ?? []);
                $this->report('The operation couldn’t be completed.');
                return;
            }
        }
        $this->webKitContentModes[$site['profile']] = $modes;
        foreach ($this->views as $id => $other) {
            if (
                $other !== $view
                && !$other->isDestroyed()
                && ($this->tabs->items[$id]['profileId'] ?? '') === $site['profile']
            ) {
                $other->page()->setWebsiteContentModes($modes);
            }
        }
        $this->reload($site['tab']);
    }

    public bool $webKitMediaVisible = false;
    public array $webKitMedia = [];
    /** @var array<string,array<int,true>> */
    public array $webKitCapture = [];

    /** The system manages providers and credentials. No page or form data crosses this boundary. */
    public function openAutoFillSettings(): void
    {
        if (!\MyPHP\App::isIOS() || !$this->canUsePadCommands() || !$this->canStartPrivateBrowsing()) {
            return;
        }
        try {
            \MyPHP\Native\ObjC::boot(['AuthenticationServices']);
            \MyPHP\Native\ObjC::msg(
                'v:p',
                \MyPHP\Native\ObjC::cls('ASSettingsHelper'),
                'openCredentialProviderAppSettingsWithCompletionHandler:',
                null,
            );
        } catch (\Throwable) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    public function showWebKitMedia(): void
    {
        $tab = $this->tabs->active();
        if (
            !$this->canStartPrivateBrowsing()
            || !$tab
            || !$tab['showWeb']
            || $tab['loading']
            || ($tab['secureContent'] ?? false) !== true
            || $tab['pendingUrl'] !== null
            || !self::validWebKitURL($tab['url'])
        ) {
            $this->webKitMediaVisible = false;
            $this->webKitMedia = [];
            $this->report('Open a loaded website to inspect its permissions.');
            return;
        }
        $view = $this->activeView();
        $choices =
            $view && !$view->isDestroyed() && $view->page()->url() === $tab['url']
                ? $view->page()->mediaCapturePrompts()
                : null;
        $this->webKitMedia =
            [
                'tab' => $tab['id'],
                'host' => parse_url($tab['url'], PHP_URL_HOST),
                'systemLocation' => $this->preview->usesSystemLocation(),
                'privacy' => $view && $this->preview->blocksTrackers($view),
                'chain' =>
                    $view && !$view->isDestroyed() && $view->page()->url() === $tab['url']
                        ? $view->page()->certificateChain()
                        : [],
                'url' => $tab['url'],
            ] + ($choices ?? ['context' => 0, 'camera' => false, 'microphone' => false]);
        $this->webKitMediaVisible = true;
    }

    public function toggleWebKitPrivacy(array $policy, bool $on): void
    {
        $view = $this->activeView();
        if (
            !$this->webKitMediaVisible
            || !$this->canStartPrivateBrowsing()
            || !$policy
            || $this->webKitMedia !== $policy
            || !$view
            || $view->isDestroyed()
            || $policy['tab'] !== $this->tabs->selection
            || $view->page()->url() !== $policy['url']
            || $this->webKitSiteDisplay() === null
            || ($this->tabs->active()['secureContent'] ?? false) !== true
        ) {
            return;
        }
        try {
            $this->preview->blockTrackers($view, $on);
            $this->webKitMedia['privacy'] = $on;
        } catch (\Throwable) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    public function chooseWebKitMedia(array $policy, string $kind, string $choice): void
    {
        if (
            !$this->webKitMediaVisible
            || !$this->canStartPrivateBrowsing()
            || !$policy
            || $policy !== $this->webKitMedia
            || !$policy['context']
            || !in_array($kind, ['camera', 'microphone'], true)
            || !in_array($choice, ['block', 'ask'], true)
        ) {
            return;
        }
        $policy[$kind] = $choice === 'ask';
        $this->applyWebKitMedia($policy);
    }

    public function resetWebKitMedia(array $policy): void
    {
        if (
            !$this->webKitMediaVisible
            || !$this->canStartPrivateBrowsing()
            || !$policy
            || $policy !== $this->webKitMedia
            || !$policy['context']
            || !$policy['camera'] && !$policy['microphone']
        ) {
            return;
        }
        $policy['camera'] = $policy['microphone'] = false;
        $this->applyWebKitMedia($policy);
    }

    private function applyWebKitMedia(array $policy): void
    {
        $tab = $this->tabs->active();
        $view = $this->activeView();
        if (
            ($tab['id'] ?? null) !== $policy['tab']
            || $tab['url'] !== $policy['url']
            || !$view
            || $view->isDestroyed()
            || $view->page()->url() !== $policy['url']
            || !$view->page()->setMediaCapturePrompts($policy['context'], $policy['camera'], $policy['microphone'])
        ) {
            $this->webKitMediaVisible = false;
            $this->webKitMedia = [];
            $this->report('The selected site changed; confirm again.');
            return;
        }
        $this->webKitMedia = $policy;
    }

    public function stopWebKitCapture(string $tab): void
    {
        $view = $this->views[$tab] ?? null;
        if (!$this->preview || !$view || $view->isDestroyed()) {
            return;
        }
        foreach ([\MyPHP\CaptureKind::Camera, \MyPHP\CaptureKind::Microphone] as $kind) {
            $view->page()->setCaptureState($kind, \MyPHP\CaptureState::None);
        }
        if (($this->webKitMedia['tab'] ?? null) === $tab) {
            $this->webKitMedia = [];
            $this->webKitMediaVisible = false;
        }
    }

    public bool $confirmClearWebKit = false;

    /** Retire every regular website store. A hidden page could otherwise write its cookies straight back. */
    public function clearWebKitData(bool $enable = false): void
    {
        if (
            !$this->canStartPrivateBrowsing()
            || $this->window?->isDestroyed()
            || $enable && (!$this->profiles->webKitWorkspace || $this->websiteStorage !== null)
        ) {
            return;
        }
        $this->websiteData->dismiss();
        $this->dismissAddress();
        $this->linkOffer = null;
        $this->clearSplit();
        // No successor selection: a restored background tab must not start loading during a reset.
        $this->tabs->selection = '';
        foreach (array_keys($this->tabs->items) as $id) {
            $this->closeTab($id);
        }
        if ($this->views !== [] || $this->tabs->items !== []) {
            $this->report('Site data clearing was not confirmed.');
            return;
        }
        $this->webKitSessions = [];
        $this->selectedBySpace = [];
        $this->closedTabs = [];
        $this->updateClosedMenu();
        $this->saveWebKitWorkspace();
        $this->changingStorage = true;
        try {
            if ($this->profiles->webKitWorkspace) {
                $this->profiles->saveSiteDisplay(null, []);
            }
            $this->webKitContentModes = [];
            if ($enable) {
                $this->websiteStorage = $this->profiles->changeWebsiteStorage(true);
            } elseif ($this->websiteStorage !== null) {
                $this->websiteStorage = $this->profiles->changeWebsiteStorage(false, clearing: true);
                foreach ([null, ...array_keys($this->profiles->items)] as $profile) {
                    $this->persistentSession($profile)->clearData(\MyPHP\SiteData::ALL);
                }
                $this->websiteStorage = $this->profiles->changeWebsiteStorage(false);
            }
        } catch (\Throwable) {
            $this->report($enable ? 'The operation couldn’t be completed.' : 'Site data clearing was not confirmed.');
            return;
        } finally {
            $this->changingStorage = false;
        }
        if (!$this->closed) {
            $this->openTab();
            $this->showToast(
                'checkmark.circle',
                $enable ? String(localized: 'Enabled') : String(localized: 'Site Data Cleared'),
            );
        }
    }

    public function canStartPrivateBrowsing(): bool
    {
        return (
            $this->preview !== null
            && !$this->changingStorage
            && !$this->closed
            && !$this->isPrivate()
            && $this->privateWorkspace === null
        );
    }

    public function startPrivateBrowsing(): ?self
    {
        if (!$this->canStartPrivateBrowsing() || $this->window?->isDestroyed()) {
            return null;
        }
        $child = new self(BrowserProfiles::memory(), preview: $this->preview, privateOwner: $this);
        $child->window = $this->window;
        $child->searchEngine = $this->searchEngine;
        $child->openTab();
        if ($child->tabs->items === []) {
            $this->report($child->error ?: 'Private Window Unavailable');
            $child->windowClosed();
            return null;
        }
        $this->dismissAddress();
        $this->createMenuVisible = $this->moreMenuVisible = false;
        $this->websiteData->dismiss();
        $this->confirmClearWebKit = false;
        $this->confirmKeepWebKit = false;
        $this->linkOffer = null;
        // Bind the same composition root before switching. Do not put this
        // short-lived state in a window's long-lived view-file cache.
        $this->privateBody = $child->bindPrivateWorkspace();
        // Revoke a still-pending Ask even before a capture indicator arrives.
        if (($this->webKitMedia['context'] ?? 0) !== 0) {
            $this->stopWebKitCapture($this->webKitMedia['tab']);
        }
        foreach (array_keys($this->webKitCapture) as $tab) {
            $this->stopWebKitCapture($tab);
        }
        $this->webKitMediaVisible = false;
        $this->webKitMedia = [];
        $this->clearTabPreviews();
        $this->privateWorkspace = $child;
        return $child;
    }

    private function bindPrivateWorkspace(): \Closure
    {
        return require dirname(__DIR__, 2) . '/view.php';
    }

    public function endPrivateBrowsing(): void
    {
        $owner = $this->privateOwner?->get();
        if ($owner === null || $owner->privateWorkspace !== $this) {
            return;
        }
        $owner->privateWorkspace = null;
        $owner->privateBody = null;
        foreach ($this->views as $view) {
            $view->destroy();
        }
        $this->webKitSessions = [];
        $this->webKitContentModes = [];
        $this->linkOffer = null;
        $this->windowClosed();
    }
}
