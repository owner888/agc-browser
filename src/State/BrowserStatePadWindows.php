<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{App, Native\iOS};
use WeakReference;

trait BrowserStatePadWindows
{
    /** @var ?array{string,int,string,string,WeakReference} A single outstanding, process-local move. */
    private ?array $padTransfer = null;
    private ?\WeakMap $padOwners = null;

    private ?string $padSession = null;

    public function canRestorePadTabs(): bool
    {
        return $this->profiles->webKitWorkspace || $this->padSession !== null;
    }

    public function attachPadSession(string $file): void
    {
        if (
            !$this->preview
            || !$this->profiles->inMemory()
            || $this->isPrivate()
            || $this->tabs->items
            || $this->padSession !== null
        ) {
            throw new \LogicException('Expected a new temporary window');
        }
        $this->padSession = $file;
        $this->restoreSession = is_file($file);
        if (!$this->restoreSession) {
            return;
        }
        $data = filesize($file) <= 131072 ? json_decode(file_get_contents($file), true, 4) : null;
        $urls = $data['urls'] ?? null;
        if (
            !is_array($urls)
            || !array_is_list($urls)
            || count($urls) > IPad\WebKitPreview::TAB_LIMIT
            || !is_int($data['active'] ?? null)
            || array_any($urls, static fn($url) => !is_string($url) || !self::restorableWebKitURL($url))
        ) {
            throw new \RuntimeException('Invalid tab snapshot');
        }
        foreach ($urls as $i => $url) {
            $this->tabs->add(
                $url,
                select: $i === 0 || $i === $data['active'],
                spaceId: $this->spaces->selection,
                lazy: true,
            );
        }
    }

    private function savePadSession(): void
    {
        $file = $this->padSession;
        if (!$this->restoreSession) {
            if (is_file($file) && !unlink($file)) {
                $this->restoreSession = true;
                throw new \RuntimeException('Cannot remove window');
            }
            return;
        }
        $urls = [];
        $active = 0;
        foreach ($this->tabs->items as $id => $tab) {
            if ($tab['profileId'] !== null || $tab['savedId'] !== null || !self::restorableWebKitURL($tab['url'])) {
                continue;
            }
            if ($id === $this->tabs->selection) {
                $active = count($urls);
            }
            $urls[] = $tab['url'];
        }
        BrowserPadSessions::replace($file, json_encode(
            compact('active', 'urls'),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }

    public function canMovePadTab(): bool
    {
        $tab = $this->tabs->active();
        $id = $this->tabs->selection;
        return (
            $this->canRestorePadTabs()
            && $this->webKitShareURL() !== null
            && $this->canRememberWebKitTab($tab)
            && ($tab['secureContent'] ?? false) === true
            && $tab['savedId'] === null
            && $tab['profileId'] === null
            && !$this->isSplit()
            && !$this->find->visible
            && !$this->changingStorage
            && !$this->keepsWebsiteData()
            && $this->linkOffer === null
            && !isset($this->pendingExports[$id])
            && !isset($this->webKitTransfers[$id])
            && !isset($this->webKitCapture[$id])
            && !$tab['audible']
        );
    }

    private ?BrowserPadDrag $padDrag = null;

    public function padGrip(string $id): BrowserPadDrag|string
    {
        if (
            $id !== $this->tabs->selection
            || !$this->canUsePadCommands()
            || !$this->canMovePadTab()
            || !$this->holdsPage($id)
        ) {
            return $id;
        }
        $url = $this->tabs->items[$id]['url'];
        if (
            $this->padDrag?->id !== $id
            || $this->padDrag->url !== $url
            || $this->padDrag->page->get() !== $this->views[$id]
        ) {
            $this->padDrag = new BrowserPadDrag(
                WeakReference::create($this),
                WeakReference::create($this->views[$id]),
                $id,
                $url,
            );
        }
        return $this->padDrag;
    }

    public function acceptsPadDrop(): bool
    {
        return (
            $this->canUsePadCommands()
            && $this->canOpenTab()
            && !$this->keepsWebsiteData()
            && !$this->isSplit()
            && !$this->find->visible
            && $this->linkOffer === null
            && $this->activeProfile() === null
        );
    }

    public function receivePadDrag(BrowserPadDrag $drag, string $selected): void
    {
        $origin = $drag->origin->get();
        if (
            !$origin
            || $origin === $this
            || $origin->padDrag !== $drag
            || !$this->acceptsPadDrop()
            || $this->tabs->selection !== $selected
            || isset($this->tabs->items[$drag->id])
        ) {
            return;
        }
        $origin->padDrag = null;
        $origin->movePadPage($this, $drag->id, $drag->url, $drag->page);
    }

    public function requestPadMove(string $id): void
    {
        if (
            !App::isIOS()
            || !$this->canUsePadCommands()
            || !$this->canMovePadTab()
            || $id !== $this->tabs->selection
            || !$this->holdsPage($id)
        ) {
            return;
        }
        $ticket = bin2hex(random_bytes(16));
        $this->padTransfer = [
            $ticket,
            hrtime(true),
            $id,
            $this->tabs->items[$id]['url'],
            WeakReference::create($this->views[$id]),
        ];
        if (!iOS::openWindow($ticket)) {
            $this->padTransfer = null;
            $this->report('The operation couldn’t be completed.');
        }
    }

    /** A new connection may consume a matching request once, before it builds its start tab. */
    public function deliverPadTab(string $ticket, self $target): bool
    {
        if ($ticket === '' || ($this->padTransfer[0] ?? null) !== $ticket) {
            return false;
        }
        [, $at, $id, $url, $ref] = $this->padTransfer;
        $this->padTransfer = null;
        return (
            (hrtime(true) - $at) <= 15_000_000_000
            && $target->profiles->inMemory()
            && !$target->tabs->items
            && $this->movePadPage($target, $id, $url, $ref)
        );
    }

    private function movePadPage(self $target, string $id, string $url, WeakReference $ref): bool
    {
        $view = $ref->get();
        if (
            !$this->canUsePadCommands()
            || !$this->canMovePadTab()
            || $id !== $this->tabs->selection
            || $url !== $this->tabs->items[$id]['url']
            || !$this->ownsWebKitView($id, $view)
            || !$this->holdsPage($id)
            || !isset($this->padOwners[$view])
            || $view->isDestroyed()
            || $target->preview !== $this->preview
            || !$target->canStartPrivateBrowsing()
            || !$target->acceptsPadDrop()
            || !$target->window
            || $target->window === $this->window
            || $target->window->isDestroyed()
        ) {
            return false;
        }

        // No yield between the preflight, synchronous native move and ownership change.
        try {
            $view->moveTo($target->window);
        } catch (\Throwable) {
            $this->report('The operation couldn’t be completed.');
            return false;
        }
        $this->padDrag = null;
        $this->padTransfer = null;
        $target->padOwners ??= new \WeakMap();
        $target->padOwners[$view] = $this->padOwners[$view];
        $target->tabs->acceptMovedTab($this->tabs, $id, $target->spaces->selection);
        $target->views[$id] = $view;
        $this->padOwners[$view]->rebind($target->siblings);
        unset($this->padOwners[$view], $this->views[$id]);
        $this->removeTab($id, true);
        $target->selectionChanged();
        if (!$this->tabs->items) {
            $this->openTab();
        }
        $this->saveWebKitWorkspace();
        $target->saveWebKitWorkspace();
        return true;
    }
}
