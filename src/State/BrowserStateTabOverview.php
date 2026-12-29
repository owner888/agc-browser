<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Image;

trait BrowserStateTabOverview
{
    public bool $overviewVisible = false;
    /** @var array<string,array{string,Image}> Only active pages explicitly previewed by the user. */
    private array $tabPreviews = [];

    private function clearTabPreviews(): void
    {
        ++$this->documentRequest;
        $this->tabPreviews = [];
        $this->overviewVisible = false;
    }

    public function tabPreview(array $row): ?Image
    {
        $preview = $this->tabPreviews[$row['id']] ?? null;
        return $preview
        && $preview[0] === $row['url']
        && $this->canRememberWebKitTab($row)
        && $row['showWeb']
        && $row['secureContent'] === true
            ? $preview[1]
            : null;
    }

    public function showTabOverview(): void
    {
        if (!$this->profiles->webKitWorkspace || $this->closed || $this->privateWorkspace || $this->isPrivate()) {
            return;
        }
        $this->dismissAddress();
        $row = $this->tabs->active();
        $view = $this->activeView();
        $request = ++$this->documentRequest;
        if (
            $row
            && $view
            && $row['savedId'] === null
            && $this->canRememberWebKitTab($row)
            && $this->webKitShareURL() === $row['url']
            && self::externalWebKitAddress($row['url']) === $row['url']
            && isset($this->sleepableVisits[$row['id']])
            && !isset($this->webKitCapture[$row['id']])
        ) {
            $id = $row['id'];
            unset($this->tabPreviews[$id]);
            try {
                $bytes = $view->page()->viewportThumbnail($row['url']);
                if (
                    $bytes
                    && $request === $this->documentRequest
                    && $this->webKitShareURL() === $row['url']
                    && $view === $this->activeView()
                    && $this->tabs->items[$id]['savedId'] === null
                    && isset($this->sleepableVisits[$id])
                ) {
                    $this->tabPreviews[$id] = [$row['url'], Image::fromBytes($bytes, 322)];
                    if (count($this->tabPreviews) > 8) {
                        array_shift($this->tabPreviews);
                    }
                }
            } catch (\Throwable) {
                // A missing preview must not prevent switching tabs.
            }
        }
        if ($request === $this->documentRequest && !$this->closed && !$this->privateWorkspace) {
            $this->overviewVisible = true;
        }
    }

    public function canUsePadCommands(): bool
    {
        return (
            $this->canUseWorkspaceCommands()
            && $this->canRestorePadTabs()
            && !$this->isPrivate()
            && !$this->addressPanelVisible()
            && !$this->commandPalette->opening
        );
    }

    public function openPadWindow(): void
    {
        if ($this->canUsePadCommands() && \MyPHP\App::isIOS() && !\MyPHP\Native\iOS::openWindow()) {
            $this->report('The operation couldn’t be completed.');
        }
    }

    public function canUseWorkspaceCommands(): bool
    {
        return (
            $this->preview !== null
            && !$this->closed
            && !$this->privateWorkspace
            && !$this->onboardingVisible
            && !$this->settingsPresented
            && !$this->libraryVisible
            && !$this->createMenuVisible
            && !$this->moreMenuVisible
            && !$this->readerVisible
            && !$this->overviewVisible
            && !$this->dialog->isVisible
            && !$this->themeEditorVisible
            && !$this->changingStorage
            && !$this->websiteData->visible
            && !$this->webKitMediaVisible
            && !$this->webKitDisplayVisible
            && !$this->showError
        );
    }

    public function runWorkspaceCommand(string $id, string $key): void
    {
        if (!$this->canUseWorkspaceCommands() || $this->tabs->selection !== $id) {
            return;
        }
        if (in_array($key, BrowserShortcuts::BASIC, true)) {
            $tab = $this->tabs->active();
            match ($key) {
                'command_bar' => $this->openCommandBar(),
                'new_tab' => $this->requestNewTab(),
                'close_tab' => $this->requestCloseTab(),
                'reload' => $tab !== null && !($tab['loading'] ?? false) ? $this->reload($id) : null,
                'find' => $this->showFind(),
            };
            return;
        }
        if (!$this->profiles->webKitWorkspace || !$this->canUsePadCommands()) {
            return;
        }
        if (strlen($key) === 1 && $key >= '1' && $key <= '9') {
            $rows = $this->visibleTabs();
            $target = $rows[$key === '9' ? count($rows) - 1 : (int) $key - 1]['id'] ?? null;
            if ($target !== null && $target !== $id) {
                $this->tabs->selection = $target;
                $this->selectionChanged();
            }
            return;
        }
        $site = $this->webKitSiteDisplay();
        match ($key) {
            'settings' => $this->presentSettings(),
            'reopen_tab' => $this->reopenClosedTab(),
            'private_window' => $this->startPrivateBrowsing(),
            'new_window' => $this->openPadWindow(),
            'toggle_sidebar' => $this->toggleSidebar(),
            'history' => $this->openLibrary('history'),
            'downloads' => $this->openLibrary('downloads'),
            'back' => $this->back(),
            'forward' => $this->forward(),
            'next_match', 'previous_match' => $this->find->visible
                ? $this->searchFind(true, $key === 'previous_match')
                : null,
            '=', '+', '-', '0' => $site ? $this->zoom($key === '0' ? 0 : ($key === '-' ? -1 : 1)) : null,
            'print' => $site && $this->webKitShareURL() ? $this->printWebKitSite($site) : null,
            'pin_tab' => $this->webKitShareURL() ? $this->togglePinCurrentTab() : null,
            default => null,
        };
    }

    public function chooseOverviewTab(string $id, bool $close = false): void
    {
        $row = $this->tabs->items[$id] ?? null;
        if (
            !$this->overviewVisible
            || $this->privateWorkspace
            || !$row
            || $this->closed
            || $row['spaceId'] !== $this->spaces->selection
            || $row['savedId'] !== null
        ) {
            return;
        }
        if ($close) {
            $this->closeTab($id);
            if (!$this->visibleTabs()) {
                $this->overviewVisible = false;
            }
            return;
        }
        $this->overviewVisible = false;
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }
}
