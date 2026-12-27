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
