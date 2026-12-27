<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{App, MemoryPressure};
use WeakReference;

/** Only untouched first visits can be reconstructed from one address. Never snapshot the document. */
trait BrowserStateWebKitSleep
{
    /** @var array<string,string> tab ID to first host-issued GET, removed on interaction or another navigation */
    private array $sleepableVisits = [];
    private ?int $idleTimer = null;

    public function ownsWebKitView(string $id, ?\MyPHP\WebView $view): bool
    {
        return $view !== null && ($this->views[$id] ?? null) === $view;
    }

    private function watchWebKitMemory(): void
    {
        if (
            !$this->profiles->webKitWorkspace
            || !$this->window
            || !$this->preview?->browsing()
            || $this->stopMemoryWatch
        ) {
            return;
        }
        $weak = WeakReference::create($this);
        $this->stopMemoryWatch = App::onMemoryPressure(static function (MemoryPressure $level) use ($weak): void {
            if ($level !== MemoryPressure::Normal) {
                $weak->get()?->releaseWebKitVisits();
            }
        });
        $this->scheduleWebKitIdleCheck();
    }

    private function scheduleWebKitIdleCheck(): void
    {
        if ($this->idleUnloadMinutes <= 0 && $this->idleTimer !== null) {
            App::cancelTimer($this->idleTimer);
            $this->idleTimer = null;
        }
        if ($this->closed || $this->idleTimer !== null || $this->idleUnloadMinutes <= 0 || !$this->stopMemoryWatch) {
            return;
        }
        $weak = WeakReference::create($this);
        $this->idleTimer = App::after(60.0, static function () use ($weak): void {
            $state = $weak->get();
            if (!$state || $state->closed) {
                return;
            }
            $state->idleTimer = null;
            $state->hibernateIdleTabs();
            $state->scheduleWebKitIdleCheck();
        });
    }

    private function releaseWebKitVisits(): void
    {
        $this->clearTabPreviews();
        foreach (array_keys($this->views) as $id) {
            $this->sleepWebKitTab($id, true);
        }
    }

    /** Prefer a bundled start page over a real visit, then the least recently active. */
    private function trimWebKitViews(?string $creating = null): void
    {
        if (!$this->profiles->webKitWorkspace || $this->closed || count($this->views) <= WebKitPreview::LIVE_TARGET) {
            return;
        }
        $order = [];
        foreach ($this->views as $id => $_) {
            if ($id !== $creating && !$this->shows($id)) {
                $order[$id] = [$this->tabs->items[$id]['url'] !== 'about:blank', $this->tabLastActive[$id] ?? 0.0];
            }
        }
        asort($order);
        foreach ($order as $id => $_) {
            if (count($this->views) <= WebKitPreview::LIVE_TARGET) {
                break;
            }
            $this->sleepWebKitTab($id, true);
        }
    }

    private function sleepWebKitTab(string $id, bool $includeStart = false): bool
    {
        $tab = $this->tabs->items[$id] ?? null;
        $view = $this->views[$id] ?? null;
        $start =
            $includeStart
            && $tab
            && $tab['url'] === 'about:blank'
            && $tab['pendingUrl'] === null
            && $tab['loadError'] === null
            && $tab['blockedUrl'] === null
            && $this->preview?->browsing();
        if (
            !$tab
            || !$view
            || $view->isDestroyed()
            || $this->closed
            || $this->shows($id)
            || !$this->profiles->webKitWorkspace
            || $this->isPrivate()
            || $this->changingStorage
            || !$start && (($this->sleepableVisits[$id] ?? null) !== $tab['url'] || !$this->canRememberWebKitTab($tab))
            || !$tab['showWeb']
            || $tab['savedId'] !== null
            || $tab['back']
            || $tab['forward']
            || $tab['audible']
            || $tab['zoom'] !== 1.0
            || ($this->linkOffer['tab'] ?? null) === $id
            || ($this->webKitMedia['tab'] ?? null) === $id
            || isset($this->pendingExports[$id])
            || isset($this->webKitTransfers[$id])
            || isset($this->webKitCapture[$id])
        ) {
            return false;
        }
        // Only the bundled start page can be retired before its first commit.
        // A host-issued request already has a pending URL or a visit marker.
        $page = $view->page();
        $initial = $start && $page->url() === '' && !isset($this->sleepableVisits[$id]);
        if (!$initial && ($page->isLoading() || $page->url() !== $tab['url'])) {
            return false;
        }
        // Never retire the last holder of a temporary profile while tabs still refer to it.
        foreach ($this->views as $otherId => $other) {
            if (
                $otherId !== $id
                && !$other->isDestroyed()
                && $this->tabs->items[$otherId]['profileId'] === $tab['profileId']
            ) {
                unset(
                    $this->views[$id],
                    $this->sleepableVisits[$id],
                    $this->tabPreviews[$id],
                    $this->iconRequests[$id],
                    $this->navigationRequests[$id],
                );
                $view->destroy();
                \MyPHP\Logger::debug("Released inactive WebKit view $id", 'browser');
                $this->tabs->update($id, ['showWeb' => false, 'secureContent' => null, 'loading' => false]);
                return true;
            }
        }
        return false;
    }
}
