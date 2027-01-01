<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{
    App,
    Clipboard,
    Dialog,
    DownloadEvent,
    DownloadProgress,
    DownloadStatus,
    FileFilter,
    Logger,
    MemoryPressure,
    OpenDialogOptions,
    PageOptions,
    PathName,
    Point,
    SaveDialogOptions,
    Shell,
    TitleEvent,
    WebEngine,
    WebView,
    WebViewOptions
};
use MyPHP\Plugins\Chromium\Profile;
use Throwable;
use WeakReference;

/** Split View, Peek, Media Controls, Air Traffic Control, Content Blocker & Boosts methods for BrowserState. */
trait BrowserStateWindowing
{
    // --- M3.7: Split View (ref: Nook SplitViewManager) ---
    public function isSplit(): bool
    {
        if ($this->splitLeftId === null || $this->splitRightId === null || $this->splitLeftId === $this->splitRightId) {
            return false;
        }
        $l = $this->tabs->items[$this->splitLeftId] ?? null;
        $r = $this->tabs->items[$this->splitRightId] ?? null;
        if ($l === null || $r === null) {
            return false;
        }
        return (
            $this->tabVisibleInSpace($l, $this->spaces->selection)
            && $this->tabVisibleInSpace($r, $this->spaces->selection)
        );
    }

    public function isInSplit(string $id): bool
    {
        return $this->isSplit() && ($this->splitLeftId === $id || $this->splitRightId === $id);
    }

    public function splitSideOf(string $id): ?string
    {
        if (!$this->isSplit()) {
            return null;
        }
        if ($this->splitLeftId === $id) {
            return 'left';
        }
        if ($this->splitRightId === $id) {
            return 'right';
        }
        return null;
    }

    public function viewForTab(string $id): ?WebView
    {
        $tab = $this->tabs->items[$id] ?? null;
        return $tab !== null && $this->tabVisibleInSpace($tab, $this->spaces->selection)
            ? $this->views[$id] ?? null
            : null;
    }

    public function enterSplit(string $tabId, string $side = 'right'): void
    {
        if ($this->closed || !isset($this->tabs->items[$tabId])) {
            return;
        }
        $target = $this->tabs->items[$tabId];
        if (!$this->tabVisibleInSpace($target, $this->spaces->selection)) {
            return;
        }
        if ($this->isSplit()) {
            $left = $side === 'left' ? $tabId : $this->splitLeftId;
            $right = $side === 'right' ? $tabId : $this->splitRightId;
            if ($left === $right) {
                return;
            }
            $this->splitLeftId = $left;
            $this->splitRightId = $right;
            $this->tabs->selection = $tabId;
            $this->selectionChanged();
            return;
        }
        $current = $this->tabs->selection;
        if ($current === '' || $current === $tabId || !isset($this->tabs->items[$current])) {
            return;
        }
        $this->splitLeftId = $side === 'left' ? $tabId : $current;
        $this->splitRightId = $side === 'left' ? $current : $tabId;
        $this->splitFraction = 0.5;
        $this->splitLastActive = $current;
        $this->ensureTabLoaded($this->splitLeftId);
        $this->ensureTabLoaded($this->splitRightId);
        $this->showToast('rectangle.split.2x1', String(localized: 'Split View active'));
    }

    public function openNewTabInSplit(string $url = 'about:blank', string $side = 'right'): void
    {
        if ($this->closed || $this->tabs->selection === '') {
            return;
        }
        if ($this->preview !== null) {
            if ($url !== 'about:blank' && !$this->allowsWebNavigation()) {
                $this->rejectPreviewNavigation();
                return;
            }
            try {
                if ($url !== 'about:blank') {
                    $url = \AgcBrowser\IPad\WebKitPreview::destination($url);
                }
                if (($id = $this->openPreviewTab(true, initial: $url === 'about:blank')) !== null) {
                    if ($url !== 'about:blank') {
                        $this->navigateTab($id, $url);
                    }
                    $this->enterSplit($id, $side);
                }
            } catch (Throwable $error) {
                $this->report($error->getMessage());
            }
            return;
        }
        $prev = $this->tabs->selection;
        $id = $this->tabs->add($url, false, $this->activeProfile(), $this->spaces->selection);
        if ($url !== 'about:blank' && $this->window !== null && !$this->window->isDestroyed()) {
            try {
                $this->navigateTab($id, $url);
            } catch (Throwable) {
            }
        }
        $this->tabs->selection = $prev;
        $this->enterSplit($id, $side);
    }

    public function swapSplitPanes(): void
    {
        if (!$this->isSplit()) {
            return;
        }
        [$this->splitLeftId, $this->splitRightId] = [$this->splitRightId, $this->splitLeftId];
    }

    private function clearSplit(): void
    {
        $this->splitLeftId = $this->splitRightId = null;
        $this->splitLastActive = $this->hoveredSplitHalf = null;
        $this->splitDragStart = null;
        $this->splitDividerHovered = $this->hoveredSplitRow = false;
    }

    public function exitSplit(string $keep = 'active'): void
    {
        if ($this->splitLeftId === null && $this->splitRightId === null) {
            return;
        }
        $left = $this->splitLeftId;
        $right = $this->splitRightId;
        $this->clearSplit();
        $target = match ($keep) {
            'left' => $left,
            'right' => $right,
            default => $this->tabs->selection,
        };
        if ($target !== null && isset($this->tabs->items[$target])) {
            $this->tabs->selection = $target;
            $this->selectionChanged();
        }
    }

    // Either pane can become active: four 28pt buttons, four 8pt
    // spaces including the spacer's edges, and two 7.5pt insets.
    private const int SPLIT_TOOLBAR_WIDTH = (4 * 28) + (4 * 8) + 15;

    /** Left share of the space available after the divider and gutters. */
    public function splitLeftWidth(float $available): float
    {
        $minimum = min(self::SPLIT_TOOLBAR_WIDTH, $available / 2);
        return max($minimum, min($available - $minimum, $available * $this->splitFraction));
    }

    public function resizeSplit(float $deltaX, float $totalWidth): void
    {
        if (!$this->isSplit() || $totalWidth <= (2 * self::SPLIT_TOOLBAR_WIDTH)) {
            return;
        }
        if ($this->splitDragStart === null) {
            $this->splitDragStart = $this->splitLeftWidth($totalWidth) / $totalWidth;
        }
        $this->splitFraction = max(0.2, min(0.8, $this->splitDragStart + ($deltaX / $totalWidth)));
    }

    public function finishSplitResize(): void
    {
        $this->splitDragStart = null;
    }

    public function resetSplitFraction(): void
    {
        $this->splitFraction = 0.5;
        $this->splitDragStart = null;
    }

    // --- M3.7: Peek Preview Overlay (ref: Nook PeekManager) ---
    public function openPeek(string $url, string $title = '', ?Point $origin = null): void
    {
        if ($this->preview !== null || $this->closed) {
            return;
        }
        try {
            $url = NavigationInput::url($url);
        } catch (\Throwable) {
            return;
        }
        if ($url === 'about:blank') {
            return;
        }
        $url = BrowserContentBlocker::sanitizeUrl($url, $this->stripTrackingParams);
        if (BrowserContentBlocker::shouldBlockNavigation(
            $url,
            $this->adBlockerEnabled(),
            $this->adBlockerAllowlist(),
            array_keys($this->sessionBlockedBypass),
        )) {
            $this->report(String(localized: 'AGC Browser blocked this page'));
            return;
        }
        // Tapping the same link toggles Peek closed (Nook PeekManager).
        if ($this->peek !== null && $this->peek['url'] === $url) {
            $this->dismissPeek();
            return;
        }
        $this->dismissPeek();
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->siteSettingsVisible = false;
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? $url);
        $generation = ++$this->peekGeneration;
        $source = $this->tabs->selection;
        $sourceView = $this->views[$source] ?? null;
        $this->peek = [
            'url' => $url,
            'title' => trim($title) !== '' ? trim($title) : $host,
            'view' => null,
            'loading' => true,
            'generation' => $generation,
            'opening' => $this->window !== null && App::running() && !App::reduceMotion() ? 0 : null,
            'origin' => $origin,
            'source' => $source,
            'sourceView' => $sourceView === null ? null : WeakReference::create($sourceView),
            'sourceUrl' => $this->tabs->items[$source]['url'] ?? '',
            'space' => $this->spaces->selection,
            'profile' => $this->activeProfile(),
        ];
        if ($this->window === null || $this->window->isDestroyed()) {
            return;
        }
        $weak = WeakReference::create($this);
        App::go(function () use ($weak, $url, $generation): void {
            $s = $weak->get();
            if (
                $s === null
                || $s->closed
                || ($s->peek['generation'] ?? null) !== $generation
                || $s->window === null
                || $s->window->isDestroyed()
            ) {
                return;
            }
            $view = null;
            try {
                $opts = new WebViewOptions(
                    page: new PageOptions(untrusted: true),
                    engine: WebEngine::Chromium,
                    chromiumProfile: $s->isPrivate() ? null : $s->activeProfile(),
                    chromiumPrivate: $s->private,
                );
                $view = $s->window->newWebView($opts);
                if (($s->peek['generation'] ?? null) !== $generation) {
                    $view->destroy();
                    return;
                }
                $view->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak, $generation): void {
                    $e->preventDefault();
                    if ($e->title !== '') {
                        $weak->get()?->updatePeek($generation, ['title' => $e->title]);
                    }
                });
                $view->page()->on('loadingChanged', static fn(bool $loading) => $weak->get()?->updatePeek($generation, [
                    'loading' => $loading,
                ]));
                $view->page()->on('renderProcessGone', static function () use ($weak, $generation): void {
                    $s = $weak->get();
                    if (($s?->peek['generation'] ?? $s?->parkedPeek['generation'] ?? null) === $generation) {
                        $s->dismissPeek();
                    }
                });
                $s->peek = [...$s->peek, 'view' => $view];
                $view->page()->loadURL($url);
            } catch (Throwable $e) {
                $view?->destroy();
                if (($s->peek['generation'] ?? null) === $generation) {
                    $s->peek = null;
                }
                Logger::warn('Browser Peek could not open: ' . $e->getMessage(), 'browser');
            }
        });
    }

    public function beginPeekOpening(int $generation, float $duration): void
    {
        if (($this->peek['generation'] ?? null) !== $generation || $this->peek['opening'] !== 0) {
            return;
        }
        $this->peek['opening'] = hrtime(true);
        $weak = WeakReference::create($this);
        App::after($duration, static function () use ($weak, $generation): void {
            $s = $weak->get();
            if (($s?->peek['generation'] ?? null) === $generation) {
                $s->peek['opening'] = null;
            }
        });
    }

    private function updatePeek(int $generation, array $changes): void
    {
        if (($this->peek['generation'] ?? null) === $generation) {
            $this->peek = [...$this->peek, ...$changes];
        } elseif (($this->parkedPeek['generation'] ?? null) === $generation) {
            $this->parkedPeek = [...$this->parkedPeek, ...$changes];
        }
    }

    /** The original tab and its live document must still belong to this window and Space. */
    private function ownsPeekSource(array $peek): bool
    {
        $source = $peek['source'];
        $row = $this->tabs->items[$source] ?? null;
        $view = $peek['sourceView']?->get();
        return (
            $row !== null
            && $row['url'] === $peek['sourceUrl']
            && $peek['space'] === $this->spaces->selection
            && $peek['profile'] === $this->activeProfile()
            && $this->tabVisibleInSpace($row, $this->spaces->selection)
            && $view !== null
            && $this->holdsPage($source)
            && ($this->views[$source] ?? null) === $view
            && !$view->isDestroyed()
        );
    }

    private function peekSelectionChanged(): void
    {
        $next = $this->tabs->selection;
        if ($this->peek !== null && $next !== $this->peek['source']) {
            $view = $this->peek['view'];
            if (
                $next === ''
                || $this->isPrivate()
                || $this->peek['opening'] !== null
                || $this->peek['loading']
                || $view === null
                || $view->isDestroyed()
                || !$this->ownsPeekSource($this->peek)
            ) {
                $this->dismissPeek();
                return;
            }
            $this->parkedPeekWasMuted = $view->page()->isAudioMuted();
            $view->page()->setAudioMuted(true);
            $this->parkedPeek = $this->peek;
            $this->peek = null;
            $weak = WeakReference::create($this);
            $this->stopPeekMemoryWatch = App::onMemoryPressure(static function (MemoryPressure $level) use (
                $weak,
            ): void {
                if ($level !== MemoryPressure::Normal) {
                    $weak->get()?->dismissPeek();
                }
            });
            return;
        }
        $parked = $this->parkedPeek;
        if ($parked === null || $parked['source'] !== $next) {
            return;
        }
        if (!$this->ownsPeekSource($parked) || $parked['view']->isDestroyed()) {
            $this->dismissPeek();
            return;
        }
        $parked['view']->page()->setAudioMuted($this->parkedPeekWasMuted);
        $this->parkedPeek = null;
        $this->stopWatchingParkedPeek();
        $this->peek = $parked;
    }

    private function stopWatchingParkedPeek(): void
    {
        $this->stopPeekMemoryWatch?->__invoke();
        $this->stopPeekMemoryWatch = null;
        $this->parkedPeekWasMuted = false;
    }

    private function prunePeekSource(): void
    {
        $peek = $this->peek ?? $this->parkedPeek;
        if ($peek !== null && $peek['sourceView'] !== null && !$this->ownsPeekSource($peek)) {
            $this->dismissPeek();
        }
    }

    private function discardPeekFrom(string $id): void
    {
        if (($this->peek['source'] ?? $this->parkedPeek['source'] ?? null) === $id) {
            $this->dismissPeek();
        }
    }

    private function retirePeekFromTab(string $id): void
    {
        $this->discardPeekFrom($id);
        foreach ($this->otherWindows() as $state) {
            $state->discardPeekFrom($id);
        }
    }

    public function dismissPeek(): void
    {
        $view = $this->peek['view'] ?? $this->parkedPeek['view'] ?? null;
        $this->peek = $this->parkedPeek = null;
        $this->stopWatchingParkedPeek();
        $view?->destroy();
    }

    public function expandPeekToTab(): void
    {
        if ($this->peek === null) {
            return;
        }
        $url = $this->peek['view']?->page()->url();
        if ($url === null || $url === '' || $url === 'about:blank') {
            $url = $this->peek['url'];
        }
        $this->dismissPeek();
        $this->openTab($url);
    }

    public function expandPeekToSplit(): void
    {
        if ($this->peek === null) {
            return;
        }
        $url = $this->peek['url'];
        $title = $this->peek['title'];
        $this->dismissPeek();
        if ($this->tabs->selection === '') {
            $this->openTab($url, true);
            return;
        }
        $this->openNewTabInSplit($url, 'right');
        if ($this->splitRightId !== null && $title !== '') {
            $this->tabs->titleChanged($this->splitRightId, $title);
        }
    }

    public function adoptMiniIntoSpace(?string $spaceId = null): void
    {
        if (!$this->miniMode || $this->onAdoptMini === null) {
            return;
        }
        $url = $this->tabs->displayAddress();
        if ($url === '') {
            return;
        }
        ($this->onAdoptMini)($url, $spaceId);
    }

    // --- M3.8: Media Controls, Audio Mute, Print & PDF Controls ---
    public function toggleTabMute(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) {
            return;
        }
        $next = !($row['muted'] ?? false);
        $view = $this->views[$id] ?? null;
        if ($view !== null && !$view->isDestroyed()) {
            try {
                $view->page()->setAudioMuted($next);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
                return;
            }
        }
        $this->tabs->update($id, ['muted' => $next]);
        $this->showToast(
            $next ? 'speaker.slash' : 'speaker.wave.2',
            $next ? String(localized: 'Tab muted') : String(localized: 'Tab unmuted'),
        );
    }

    public function setTabAudible(string $id, bool $audible): void
    {
        if (!isset($this->tabs->items[$id])) {
            return;
        }
        $this->tabs->update($id, ['audible' => $audible]);
    }

    /** Most recent background tab playing or muted media (ref: Nook MediaControlsView). */
    public function audibleBackgroundTab(): ?array
    {
        $active = $this->tabs->selection;
        foreach ($this->recentTabIds as $id) {
            if ($id === $active || !isset($this->tabs->items[$id])) {
                continue;
            }
            $row = $this->tabs->items[$id];
            if (($row['audible'] ?? false) || ($row['muted'] ?? false)) {
                return $row;
            }
        }
        foreach ($this->tabs->items as $id => $row) {
            if ($id !== $active && (($row['audible'] ?? false) || ($row['muted'] ?? false))) {
                return $row;
            }
        }
        return null;
    }

    public function returnToMediaTab(string $id): void
    {
        $row = $this->tabs->items[$id] ?? null;
        if ($row === null) {
            return;
        }
        if (
            !$this->isPrivate()
            && $row['spaceId'] !== null
            && $row['spaceId'] !== $this->spaces->selection
            && isset($this->spaces->items[$row['spaceId']])
        ) {
            $this->switchSpace($row['spaceId']);
        }
        $this->tabs->selection = $id;
        $this->selectionChanged();
    }

    public function printCurrentPage(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        try {
            $view->page()->print();
        } catch (Throwable $e) {
            $this->report($this->preview === null ? $e->getMessage() : 'The operation couldn’t be completed.');
        }
    }

    public function isCurrentPagePdf(): bool
    {
        $url = $this->tabs->displayAddress();
        if ($url === '') {
            return false;
        }
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return str_ends_with($path, '.pdf');
    }

    /** PDFControlsView.autoHideDelay, and the least time between two reveals by the pointer (PageSession.pointerMovedOverPage), in seconds. */
    public const PDF_CONTROLS_AUTO_HIDE = 3.0, PDF_CONTROLS_REVEAL_EVERY = 0.25;

    /** PDFControlsView's isAutoHidden and isHovered. */
    public bool $pdfControlsAutoHidden = false, $pdfControlsHovered = false;
    /** PageSession.pdfControlsReveal, counted up whenever the controls should show, and when the pointer last did that, in seconds. */
    public int $pdfControlsReveal = 0;
    private float $pdfControlsRevealedAt = 0.0;
    /** @var array<string,array{url:string,id:?int,chosen:bool}> by tab: the PDF being fetched for its default application, 'id' its download once the engine has started one, 'chosen' once that download has its path */
    private array $pdfOpening = [];

    /** PDFControlsView's isVisible: shown until they hide themselves, and while the pointer is on them. */
    public function pdfControlsVisible(): bool
    {
        return !$this->pdfControlsAutoHidden || $this->pdfControlsHovered;
    }

    /** The controls of another PDF, or of this one again: as a new PDFControlsView starts, the pointer not on them, shown. */
    public function pdfControlsDidAppear(): void
    {
        $this->pdfControlsHovered = false;
        $this->revealPdfControls();
    }

    /** PDFControlsView's task(id: pdfControlsReveal): the controls show, and hide themselves three seconds later unless they were asked to show again meanwhile. */
    public function revealPdfControls(): void
    {
        $this->pdfControlsAutoHidden = false;
        $reveal = ++$this->pdfControlsReveal;
        $weak = WeakReference::create($this);
        App::after(self::PDF_CONTROLS_AUTO_HIDE, static function () use ($weak, $reveal): void {
            $weak->get()?->autoHidePdfControls($reveal);
        });
    }

    /** The end of the three seconds counted from reveal number $reveal. */
    public function autoHidePdfControls(int $reveal): void
    {
        if ($this->closed || $this->pdfControlsReveal !== $reveal) {
            return;
        }
        $this->pdfControlsAutoHidden = true;
        $this->window?->invalidate(); // a timer's change: the frame that shows it is asked for
    }

    /** PageSession.pointerMovedOverPage: called for every move of the pointer over the page. Nothing on an ordinary page; on a PDF it shows the controls, at most four times a second. */
    public function pointerMovedOverPage(?float $now = null): void
    {
        if (!$this->isCurrentPagePdf()) {
            return;
        }
        $now ??= hrtime(true) / 1e9;
        if (($now - $this->pdfControlsRevealedAt) < self::PDF_CONTROLS_REVEAL_EVERY) {
            return;
        }
        $this->pdfControlsRevealedAt = $now;
        $this->revealPdfControls();
    }

    /**
     * PDFControlsView's Open in Preview (PageSession.openPDFInDefaultApp): the PDF goes to its default application
     * as a read-only copy in a temporary folder of its own. Nook writes the bytes the page already holds; here the
     * engine fetches the address again, with the tab's session, as a download that is not listed
     * (pdfOpenStarted, pdfOpenDestination, pdfOpenProgressed).
     */
    public function openCurrentPdfInDefaultApp(): void
    {
        $view = $this->activeView();
        $tab = $this->tabs->selection;
        if ($view === null || $view->isDestroyed() || !$this->isCurrentPagePdf()) {
            return;
        }
        if (($this->pdfOpening[$tab]['id'] ?? null) !== null) {
            return;
        } // this tab's PDF is on its way already
        $url = $view->page()->url();
        $this->pdfOpening[$tab] = ['url' => self::withoutFragment($url), 'id' => null, 'chosen' => false];
        try {
            $view->page()->downloadURL($url);
        } catch (Throwable $e) {
            unset($this->pdfOpening[$tab]);
            $this->report($e->getMessage());
        }
    }

    /** Whether the download $e, just asked of $tab, is the one fetching the tab's PDF for its default application; it is that from then on. */
    private function pdfOpenStarted(string $tab, DownloadProgress $e): bool
    {
        $asked = $this->pdfOpening[$tab] ?? null;
        if ($asked === null || $asked['id'] !== null || $asked['url'] !== self::withoutFragment($e->url)) {
            return false;
        }
        $this->pdfOpening[$tab]['id'] = $e->id;
        return true;
    }

    /** Where the PDF fetched for its default application goes, once: a new folder under the temporary files, the file by the name the engine suggests; null for any other download. */
    private function pdfOpenDestination(string $tab, DownloadEvent $event): ?string
    {
        $asked = $this->pdfOpening[$tab] ?? null;
        if (
            $asked === null
            || $asked['id'] === null
            || $asked['chosen']
            || $asked['url'] !== self::withoutFragment($event->url)
        ) {
            return null;
        }
        $this->pdfOpening[$tab]['chosen'] = true;
        $folder = rtrim(App::path(PathName::Temp), '/') . '/AGCBrowserPDFs/' . bin2hex(random_bytes(16));
        if (!mkdir($folder, 0700, true)) {
            throw new \RuntimeException('The temporary folder for the PDF could not be made');
        }
        $name = $event->suggestedName;
        return $folder . '/' . (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf' ? $name : $name . '.pdf');
    }

    /** The progress of the download fetching $tab's PDF for its default application: done, the file is made read-only and opened; ended otherwise, the toast says so. */
    private function pdfOpenProgressed(string $tab, DownloadProgress $e): void
    {
        if ($e->status->active()) {
            return;
        }
        unset($this->pdfOpening[$tab]);
        // The same condition as a listed download's Open: only a file that carries the system's quarantine mark.
        if ($e->status !== DownloadStatus::Completed || !$e->quarantined || !is_file($e->path)) {
            $this->showToast('exclamationmark.triangle', String(localized: 'The PDF could not be opened'));
            return;
        }
        chmod($e->path, 0400);
        try {
            Shell::openPath($e->path);
        } catch (Throwable $error) {
            $this->report($error->getMessage());
        }
    }

    private static function withoutFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    /**
     * PDFControlsView's Save PDF: downloads the PDF the selected tab shows, as any download goes: the save dialog
     * asks where, and the file is listed on the Downloads page. Chromium fetches the address again, with the
     * tab's session.
     */
    public function saveCurrentPdf(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed() || !$this->isCurrentPagePdf()) {
            return;
        }
        try {
            $view->page()->downloadURL($view->page()->url());
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    // --- M3.9: Air Traffic Control, Site Search & Launcher Settings ---
    public function setAllowLauncherUrls(bool $allow): void
    {
        $this->allowLauncherUrls = $allow;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setAllowLauncherUrls($allow);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function setExternalLinksInMiniWindow(bool $mini): void
    {
        $this->externalLinksInMiniWindow = $mini;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setExternalLinksInMiniWindow($mini);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    /** @return list<array{id:string,domain:string,spaceId:string,enabled:bool}> */
    public function routingRules(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->routingRules();
    }

    public function addRoutingRule(string $domain, string $spaceId): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $dom = BrowserRouting::normalizeDomain($domain);
        if ($dom === '' || !isset($this->spaces->items[$spaceId])) {
            return null;
        }
        $rules = $this->profiles->routingRules();
        $id = Profile::newId();
        $rules[] = ['id' => $id, 'domain' => $dom, 'spaceId' => $spaceId, 'enabled' => true];
        $this->profiles->setRoutingRules($rules);
        $this->newRuleDomain = '';
        return $id;
    }

    public function toggleRoutingRule(string $ruleId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $rules = $this->profiles->routingRules();
        foreach ($rules as &$r) {
            if ($r['id'] === $ruleId) {
                $r['enabled'] = !$r['enabled'];
                break;
            }
        }
        unset($r);
        $this->profiles->setRoutingRules($rules);
    }

    public function deleteRoutingRule(string $ruleId): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $rules = array_values(array_filter(
            $this->profiles->routingRules(),
            static fn(array $r) => $r['id'] !== $ruleId,
        ));
        $this->profiles->setRoutingRules($rules);
    }

    /** Matches URL against Air Traffic Control rules and routes to target Space (never in private windows or OAuth flows). */
    public function routeUrl(string $url, bool $fromPage = false): bool
    {
        if ($this->isPrivate() || $this->closed) {
            return false;
        }
        if ($fromPage && BrowserRouting::isLikelyOAuth($url)) {
            return false;
        }
        $target = BrowserRouting::matchSpace($url, $this->profiles->routingRules(), array_keys($this->spaces->items));
        if ($target === null || $target === $this->spaces->selection || !isset($this->spaces->items[$target])) {
            return false;
        }
        $this->switchSpace($target);
        $this->openTab($url, true);
        $this->showToast('arrow.triangle.branch', String(
            localized: 'Routed to {space}',
            space: $this->spaces->items[$target]->name,
        ));
        return true;
    }

    /** @return list<array{id:string,keyword:string,name:string,template:string}> */
    public function siteSearches(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->siteSearches();
    }

    public function addSiteSearch(string $keyword, string $name, string $template): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $kw = strtolower(trim($keyword));
        $name = trim($name);
        $tpl = trim($template);
        if ($kw === '' || str_contains($kw, ' ') || $name === '' || !BrowserRouting::validSearchTemplate($tpl)) {
            return null;
        }
        $list = array_values(array_filter(
            $this->profiles->siteSearches(),
            static fn(array $e) => $e['keyword'] !== $kw,
        ));
        $id = Profile::newId();
        $list[] = ['id' => $id, 'keyword' => $kw, 'name' => $name, 'template' => $tpl];
        $this->profiles->setSiteSearches($list);
        $this->newSearchKeyword = $this->newSearchName = $this->newSearchTemplate = '';
        return $id;
    }

    public function deleteSiteSearch(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = array_values(array_filter($this->profiles->siteSearches(), static fn(array $e) => $e['id'] !== $id));
        $this->profiles->setSiteSearches($list);
    }

    public function findSpaceByNameOrId(string $query): ?string
    {
        $q = trim($query);
        if ($q === '') {
            return null;
        }
        if (isset($this->spaces->items[$q])) {
            return $q;
        }
        $lower = mb_strtolower($q);
        foreach ($this->spaces->items as $sp) {
            if (mb_strtolower($sp->name) === $lower) {
                return $sp->spaceId;
            }
        }
        return null;
    }

    // --- M3.10: Built-in Ad & Tracker Blocker ---
    public function filterListsDir(): string
    {
        return rtrim(App::path(PathName::UserData), '/') . '/FilterLists';
    }

    /** @return list<string> */
    public function enabledFilterLists(): array
    {
        return $this->profiles->enabledFilterLists();
    }

    public function toggleFilterList(string $listId, bool $on): void
    {
        if ($this->isPrivate() || $this->closed || !isset(BrowserFilterLists::CATALOG[$listId])) {
            return;
        }
        $list = $this->profiles->enabledFilterLists();
        if ($on && !in_array($listId, $list, true)) {
            $list[] = $listId;
        } elseif (!$on) {
            $list = array_values(array_filter($list, static fn(string $x) => $x !== $listId));
        }
        $this->profiles->setEnabledFilterLists($list);
        $this->filterLists->loadFromCache($this->filterListsDir(), $list);
    }

    public function updateFilterLists(): void
    {
        if ($this->preview !== null || $this->isPrivate() || $this->closed || $this->filterLists->updating) {
            return;
        }
        $this->filterLists->updating = true;
        $dir = $this->filterListsDir();
        $ids = $this->profiles->enabledFilterLists();
        App::go(function () use ($dir, $ids): void {
            try {
                $ok = $this->filterLists->refreshFromNetwork($dir, $ids);
                $rules = $this->filterLists->loadFromCache($dir, $this->profiles->enabledFilterLists());
                if ($this->closed) {
                    return;
                }
                if (!$ok) {
                    $this->report('Some filter lists could not be updated. Previously downloaded rules were kept.');
                    return;
                }
                $this->profiles->setFilterListsUpdatedAt(time());
                $this->showToast('checkmark.shield', String(
                    localized: 'Filter lists updated ({rules} rules)',
                    rules: (string) $rules,
                ));
            } catch (Throwable $e) {
                if (!$this->closed) {
                    $this->report($e->getMessage());
                }
            } finally {
                $this->filterLists->updating = false;
            }
        });
    }

    public function syncNativeContentBlocker(): void
    {
        if ($this->preview === null && !$this->isPrivate()) {
            $this->bundledBlocker?->configure($this->adBlockerEnabled(), $this->adBlockerAllowlist());
            \MyPHP\Plugins\Chromium\Runtime::configureContentBlocker(
                $this->adBlockerEnabled(),
                BrowserContentBlocker::DEFAULT_BLOCKED_DOMAINS,
                $this->adBlockerAllowlist(),
            );
        }
    }

    public function applyCosmeticBlockerToTab(string $id): void
    {
        if ($this->closed) {
            return;
        }
        $view = $this->views[$id] ?? null;
        $tab = $this->tabs->items[$id] ?? null;
        if ($view === null || $view->isDestroyed() || $tab === null) {
            return;
        }
        $host = strtolower((string) parse_url($tab['url'], PHP_URL_HOST));
        $css = $host !== '' && $this->isHostBlockingAds($host) ? $this->filterLists->cosmeticCssForHost($host) : '';
        try {
            if (method_exists($view->page(), 'applyStyle')) {
                $view->page()->applyStyle('adblock-cosmetic', $css);
            }
        } catch (Throwable) {
        }
    }

    public function adBlockerEnabled(): bool
    {
        return $this->isPrivate() || $this->profiles->adBlockerEnabled();
    }

    public function setAdBlockerEnabled(bool $on): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->profiles->setAdBlockerEnabled($on);
            $this->syncNativeContentBlocker();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function setStripTrackingParams(bool $on): void
    {
        $this->stripTrackingParams = $on;
        if (!$this->isPrivate() && !$this->closed) {
            try {
                $this->profiles->setStripTrackingParams($on);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    /** @return list<string> */
    public function adBlockerAllowlist(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->adBlockerAllowlist();
    }

    public function isHostBlockingAds(string $host): bool
    {
        if (!$this->adBlockerEnabled() || $host === '') {
            return false;
        }
        return BrowserContentBlocker::coveringAllowlistRule($host, $this->adBlockerAllowlist()) === null;
    }

    public function setHostBlockingAds(string $host, bool $block): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $dom = BrowserRouting::normalizeDomain($host);
        if ($dom === '') {
            return;
        }
        $list = $this->profiles->adBlockerAllowlist();
        if ($block) {
            $list = array_values(array_filter($list, static fn(string $d) => $d !== $dom));
        } elseif (!in_array($dom, $list, true)) {
            $list[] = $dom;
        }
        $this->profiles->setAdBlockerAllowlist($list);
        $this->syncNativeContentBlocker();
        $this->showToast(
            'hand.raised',
            $block
                ? String(localized: 'Blocking ads on {domain}', domain: $dom)
                : String(localized: 'Paused ad blocker on {domain}', domain: $dom),
        );
        if (BrowserRouting::normalizeDomain($this->currentHost()) === $dom && $this->activeView() !== null) {
            $this->applyCosmeticBlockerToTab($this->tabs->selection);
            $this->reloadIgnoringCache();
        }
    }

    public function removeAdBlockerAllowlist(string $domain): void
    {
        $this->setHostBlockingAds($domain, true);
    }

    public function continueBlockedPage(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        $url = $tab['blockedUrl'] ?? null;
        if ($tab === null || $url === null) {
            return;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host !== '') {
            $this->sessionBlockedBypass[$host] = true;
        }
        $this->tabs->update($id, ['blockedUrl' => null]);
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try {
                $this->navigateTab($id, $url);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        }
    }

    public function leaveBlockedPage(?string $id = null): void
    {
        $id ??= $this->tabs->selection;
        $tab = $this->tabs->items[$id] ?? null;
        if ($tab === null || ($tab['blockedUrl'] ?? null) === null) {
            return;
        }
        $this->tabs->update($id, ['blockedUrl' => null]);
        if ($tab['url'] === 'about:blank') {
            $this->closeTab($id);
        }
    }

    // --- M3.11: Boosts & Site Tweaks ---
    /** @return list<array{id:string,host:string,name:string,enabled:bool,fontFamily:string,fontScale:int,customCss:string}> */
    public function boosts(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->boosts();
    }

    /** @return array<string,bool> */
    public function siteTweaks(): array
    {
        return $this->isPrivate() ? [] : $this->profiles->siteTweaks();
    }

    public function setSiteTweak(string $key, bool $on): void
    {
        if ($this->isPrivate() || $this->closed || !isset(BrowserBoosts::SITE_TWEAKS[$key])) {
            return;
        }
        $tweaks = $this->profiles->siteTweaks();
        if ($on) {
            $tweaks[$key] = true;
        } else {
            unset($tweaks[$key]);
        }
        $this->profiles->setSiteTweaks($tweaks);
        if ($this->tabs->selection !== '') {
            $this->applyBoostsToTab($this->tabs->selection);
        }
    }

    public function openBoostEditor(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $host = BrowserRouting::normalizeDomain($this->currentHost());
        if ($host === '') {
            return;
        }
        $this->closeSiteSettings();
        $this->dismissAddress();
        $existing = null;
        foreach ($this->profiles->boosts() as $b) {
            if ($b['host'] === $host) {
                $existing = $b;
                break;
            }
        }
        $this->boostDraftId = $existing['id'] ?? '';
        $this->boostDraftHost = $host;
        $this->boostDraftName = $existing['name'] ?? $host . ' Boost';
        $this->boostDraftFont = $existing['fontFamily'] ?? '';
        $this->boostDraftScale = $existing['fontScale'] ?? 100;
        $this->boostDraftCss = $existing['customCss'] ?? '';
        $this->boostDraftZaps = $existing['zapSelectors'] ?? [];
        $this->boostDraftZapInput = '';
        $this->boostDraftEnabled = $existing['enabled'] ?? true;
        $this->boostEditorVisible = true;
    }

    public function addBoostZap(string $selector): bool
    {
        $sel = trim($selector);
        if (!BrowserBoosts::safeSelector($sel)) {
            return false;
        }
        if (!in_array($sel, $this->boostDraftZaps, true)) {
            $this->boostDraftZaps[] = $sel;
        }
        $this->boostDraftZapInput = '';
        return true;
    }

    public function removeBoostZap(string $selector): void
    {
        $this->boostDraftZaps = array_values(array_filter(
            $this->boostDraftZaps,
            static fn(string $s) => $s !== $selector,
        ));
    }

    public function exportBoostJson(): string
    {
        $json = BrowserBoosts::exportJson([
            'host' => $this->boostDraftHost,
            'name' => $this->boostDraftName,
            'fontFamily' => $this->boostDraftFont,
            'fontScale' => $this->boostDraftScale,
            'zapSelectors' => $this->boostDraftZaps,
            'customCss' => $this->boostDraftCss,
        ]);
        Clipboard::writeText($json);
        $this->showToast('doc.on.doc', String(localized: 'Copied Boost JSON'));
        return $json;
    }

    public function importBoostJson(string $json): bool
    {
        $parsed = BrowserBoosts::importJson($json);
        if ($parsed === null) {
            $this->report('Invalid Boost JSON format.');
            return false;
        }
        $this->boostDraftHost = $parsed['host'];
        $this->boostDraftName = $parsed['name'];
        $this->boostDraftFont = $parsed['fontFamily'];
        $this->boostDraftScale = $parsed['fontScale'];
        $this->boostDraftZaps = $parsed['zapSelectors'];
        $this->boostDraftCss = $parsed['customCss'];
        $this->boostDraftEnabled = true;
        $this->showToast('square.and.arrow.down', String(
            localized: 'Imported Boost draft for {host}',
            host: $parsed['host'],
        ));
        return true;
    }

    public function setThemeAppearance(string $appearance): void
    {
        if ($this->themeDraft === null || !isset(BrowserTheme::APPEARANCES[$appearance])) {
            return;
        }
        $this->themeDraft->appearance = $appearance;
        $this->commitTheme();
    }

    public function startInteractiveZap(): void
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed() || !method_exists($view->page(), 'setZapMode')) {
            return;
        }
        $this->closeBoostEditor();
        $view->page()->setZapMode(true);
        $this->showToast(
            'wand.and.stars',
            String(localized: 'Click any element to hide it'),
            String(localized: 'CSS selector copied to clipboard · Esc to cancel'),
        );
    }

    public function closeBoostEditor(): void
    {
        $this->boostEditorVisible = false;
    }

    public function saveBoostDraft(): ?string
    {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        $host = BrowserRouting::normalizeDomain($this->boostDraftHost);
        if ($host === '') {
            return null;
        }
        $list = $this->profiles->boosts();
        $id = $this->boostDraftId !== '' ? $this->boostDraftId : Profile::newId();
        $entry = [
            'id' => $id,
            'host' => $host,
            'name' => trim($this->boostDraftName) !== '' ? trim($this->boostDraftName) : $host,
            'enabled' => $this->boostDraftEnabled,
            'fontFamily' => isset(BrowserBoosts::FONT_FAMILIES[$this->boostDraftFont]) ? $this->boostDraftFont : '',
            'fontScale' => max(75, min(150, $this->boostDraftScale)),
            'zapSelectors' => $this->boostDraftZaps,
            'customCss' => substr($this->boostDraftCss, 0, 32768),
        ];
        $replaced = false;
        foreach ($list as &$b) {
            if ($b['id'] === $id) {
                $b = $entry;
                $replaced = true;
                break;
            }
        }
        unset($b);
        if (!$replaced) {
            $list[] = $entry;
        }
        $this->profiles->setBoosts($list);
        $this->boostDraftId = $id;
        $this->boostEditorVisible = false;
        if ($this->tabs->selection !== '') {
            $this->applyBoostsToTab($this->tabs->selection);
        }
        $this->showToast('paintbrush.pointed', String(localized: 'Saved Boost for {host}', host: $host));
        return $id;
    }

    public function toggleBoost(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = $this->profiles->boosts();
        foreach ($list as &$b) {
            if ($b['id'] === $id) {
                $b['enabled'] = !$b['enabled'];
                break;
            }
        }
        unset($b);
        $this->profiles->setBoosts($list);
        if ($this->tabs->selection !== '') {
            $this->applyBoostsToTab($this->tabs->selection);
        }
    }

    public function deleteBoost(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $list = array_values(array_filter($this->profiles->boosts(), static fn(array $b) => $b['id'] !== $id));
        $this->profiles->setBoosts($list);
        if ($this->boostDraftId === $id) {
            $this->boostEditorVisible = false;
        }
        if ($this->tabs->selection !== '') {
            $this->applyBoostsToTab($this->tabs->selection);
        }
    }

    public function applyBoostsToTab(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $view = $this->views[$id] ?? null;
        $tab = $this->tabs->items[$id] ?? null;
        if ($view === null || $view->isDestroyed() || $tab === null) {
            return;
        }
        $host = strtolower((string) parse_url($tab['url'], PHP_URL_HOST));
        if ($host === '') {
            return;
        }
        $css = BrowserBoosts::compileCss($this->profiles->boosts(), $host, $this->profiles->siteTweaks());
        try {
            if (method_exists($view->page(), 'applyStyle')) {
                $view->page()->applyStyle('boost', $css);
            }
        } catch (Throwable) {
        }
    }
}
