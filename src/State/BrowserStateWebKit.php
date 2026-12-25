<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{Session, WebView};
use WeakReference;

/** The iPad window can present a private workspace, never a second native window. */
trait BrowserStateWebKit
{
    private ?WeakReference $privateOwner = null;
    private ?self $privateWorkspace = null;
    private ?\Closure $privateBody = null;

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

    private static function restorableWebKitURL(string $url): bool
    {
        try {
            return str_starts_with($url, 'https://') && WebKitPreview::destination($url) === $url;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** No CEF history or native view handles are carried across launches. */
    public function startWebKitWorkspace(): void
    {
        if ($this->preview === null || $this->closed || $this->isPrivate()) {
            return;
        }
        if ($this->websiteStorage?->clearing) {
            $this->clearWebKitData();
            return;
        }
        if ($this->tabs->items === []) {
            $this->openTab();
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
            !$this->profiles->webKitWorkspace
            || $this->window === null
            || $this->window->isDestroyed()
            || !$this->preview?->browsing()
            || !$tab
            || !self::restorableWebKitURL($tab['url'])
        ) {
            return null;
        }
        [, $view] = $this->preview->create(
            $this->window,
            $this->webKitSession($tab['profileId']),
            initial: false,
            uploads: !$this->isPrivate(),
        );
        if ($view !== null) {
            $this->views[$id] = $view;
            $this->observePage($view, $id);
        }
        return $view;
    }

    /** Save only on consent, scene deactivation and orderly close, never from scrolling or WebKit callbacks. */
    public function saveWebKitWorkspace(): void
    {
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
        $this->createMenuVisible = false;
        $this->websiteData->dismiss();
        $this->confirmClearWebKit = false;
        $this->confirmKeepWebKit = false;
        $this->linkOffer = null;
        // Bind the same composition root before switching. Do not put this
        // short-lived state in a window's long-lived view-file cache.
        $this->privateBody = $child->bindPrivateWorkspace();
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
        $this->linkOffer = null;
        $this->windowClosed();
    }
}
