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
            $this->profiles->webKitWorkspace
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
        $view = $ref->get();
        if (
            (hrtime(true) - $at) > 15_000_000_000
            || !$this->canUsePadCommands()
            || !$this->canMovePadTab()
            || $id !== $this->tabs->selection
            || $url !== $this->tabs->items[$id]['url']
            || !$this->ownsWebKitView($id, $view)
            || !$this->holdsPage($id)
            || !isset($this->padOwners[$view])
            || $view->isDestroyed()
            || $target->preview !== $this->preview
            || !$target->profiles->inMemory()
            || !$target->canStartPrivateBrowsing()
            || $target->tabs->items !== []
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
        $target->tabs->acceptInEmptyWindow($this->tabs, $id, $target->spaces->selection);
        $target->views[$id] = $view;
        $this->padOwners[$view]->rebind($target->siblings);
        unset($this->padOwners[$view], $this->views[$id]);
        $this->removeTab($id, true);
        $target->selectionChanged();
        if (!$this->tabs->items) {
            $this->openTab();
        }
        $this->saveWebKitWorkspace();
        return true;
    }
}
