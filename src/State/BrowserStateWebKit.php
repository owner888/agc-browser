<?php

declare(strict_types=1);

namespace AgcBrowser;

use WeakReference;

/** The iPad window can present a private workspace, never a second native window. */
trait BrowserStateWebKit
{
    private ?WeakReference $privateOwner = null;
    private ?self $privateWorkspace = null;
    private ?\Closure $privateBody = null;

    public function canStartPrivateBrowsing(): bool
    {
        return $this->preview !== null && !$this->closed && !$this->isPrivate() && $this->privateWorkspace === null;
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
