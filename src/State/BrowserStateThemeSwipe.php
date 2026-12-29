<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{
    App,
    AuthRequest,
    AuthResponse,
    Clipboard,
    CrashReporter,
    Dialog,
    DownloadEvent,
    DownloadProgress,
    DownloadStatus,
    FileFilter,
    FileSelectionRequest,
    Logger,
    MenuItem,
    MessageOptions,
    OpenDialogOptions,
    PathName,
    PermissionDecision,
    PermissionRequest,
    SaveDialogOptions,
    Shell,
    Window
};
use MyPHP\Plugins\Chromium\{NamedProfileResetResult, Profile};
use MyPHP\UI\{Image, InputEvent};
use Throwable;
use WeakReference;

/** Space Theme Editor, Sidebar Resize, Inline Rename & Trackpad Space Swipe methods for BrowserState. */
trait BrowserStateThemeSwipe
{
    public function activeTheme(): ?BrowserTheme
    {
        if ($this->isPrivate()) {
            return null;
        }
        return $this->themePreview && $this->themeSpace === $this->spaces->selection
            ? $this->themeDraft
            : $this->spaces->active()->theme();
    }

    public function openThemeEditor(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->dismissAddress();
        $this->themeGrabOffset = null;
        $this->themeSpace = $this->spaces->selection;
        $this->themeDraft = $this->spaces->active()->theme() ?? new BrowserTheme();
        $this->themePreview = false;
        $this->themeEditorVisible = true;
        $this->themePresetPage = 0;
    }

    public function moveThemePoint(float $x, float $y): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null || !is_finite($x) || !is_finite($y)) {
            return;
        }
        $x = max(0, min(1, $x));
        $y = max(0, min(1, $y));
        if ($x !== $this->themeDraft->x || $y !== $this->themeDraft->y) {
            $this->themeDraft->tone = null;
        }
        $this->themeDraft->x = $x;
        $this->themeDraft->y = $y;
        $this->themePreview = true;
    }

    public function dragThemePoint(\MyPHP\UI\Declarative\DragGestureValue $v, float $w, float $h): void
    {
        if ($this->themeDraft === null || $w <= 40 || $h <= 40) {
            return;
        }
        if ($this->themeGrabOffset === null) {
            $dx = 20 + ($this->themeDraft->x * ($w - 40)) - $v->startLocation->x;
            $dy = 20 + ($this->themeDraft->y * ($h - 40)) - $v->startLocation->y;
            $this->themeGrabOffset = hypot($dx, $dy) <= 20 ? [$dx, $dy] : [0.0, 0.0];
        }
        $this->moveThemePoint(
            ($v->location->x + $this->themeGrabOffset[0] - 20) / ($w - 40),
            ($v->location->y + $this->themeGrabOffset[1] - 20) / ($h - 40),
        );
    }

    public function changeThemePresetPage(int $delta): void
    {
        $this->themePresetPage = max(0, min(2, $this->themePresetPage + $delta));
    }

    public function chooseThemePreset(int $index): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null) {
            return;
        }
        $this->themeDraft->applyPreset($this->themePresetPage, $index);
        $this->commitTheme();
    }

    public function cycleThemeTexture(): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null) {
            return;
        }
        $index = array_search($this->themeDraft->texture, BrowserTheme::TEXTURES, true);
        $this->themeDraft->texture = BrowserTheme::TEXTURES[($index + 1) % count(BrowserTheme::TEXTURES)];
        $this->commitTheme();
    }

    public function setThemeGrain(float $value): void
    {
        if (!$this->themeEditorVisible || $this->themeDraft === null || !is_finite($value)) {
            return;
        }
        $this->themeDraft->grain = max(0, min(1, $value));
        $this->themePreview = true;
    }

    public function dragThemeGrain(\MyPHP\UI\Declarative\DragGestureValue $v): void
    {
        $draft = $this->themeDraft;
        if ($draft === null) {
            return;
        }
        $angle = rad2deg(atan2($v->location->x - 28, 28 - $v->location->y));
        $this->setThemeGrain(abs($angle) > 135 ? ($draft->grain > 0.5 ? 1 : 0) : ($angle + 135) / 270);
    }

    public function commitTheme(): void
    {
        $this->themeGrabOffset = null;
        if ($this->isPrivate() || $this->themeDraft === null || !isset($this->spaces->items[$this->themeSpace])) {
            return;
        }
        try {
            $this->spaces->setTheme($this->themeSpace, $this->themeDraft);
            $this->themePreview = false;
        } catch (Throwable $e) {
            $this->themePreview = false;
            $this->report($e->getMessage());
        }
    }

    public function closeThemeEditor(): void
    {
        if ($this->themePreview) {
            $this->commitTheme();
        }
        $this->themeEditorVisible = false;
        $this->themeDraft = null;
        $this->themeSpace = '';
    }

    public function resetTheme(): void
    {
        if ($this->isPrivate() || !isset($this->spaces->items[$this->themeSpace])) {
            return;
        }
        try {
            $this->spaces->setTheme($this->themeSpace, null);
            $this->themePreview = false;
            $this->closeThemeEditor();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Nook's desktop geometry: clamp 164...500, hide under 82, and
     * stick to 260 within 14pt until movement leaves the snap. */
    public function resizeSidebar(float $delta, float $velocity): void
    {
        if (
            $this->visibility === \NavigationSplitViewVisibility::detailOnly
            || !is_finite($delta)
            || !is_finite($velocity)
        ) {
            return;
        }
        if ($this->sidebarDragStart === null) {
            $this->sidebarDragStart = $this->sidebarWidth;
            $this->sidebarSnapped = abs($this->sidebarWidth - 260) < 0.001;
            $this->sidebarReleasedSnap = false;
        }
        $raw = $this->sidebarDragStart + $delta;
        if ($raw < 82) {
            $this->sidebarWidth = $this->sidebarDragStart;
            $this->finishSidebarResize();
            $this->sidebarResizeHovered = false;
            $this->visibility = \NavigationSplitViewVisibility::detailOnly;
            return;
        }
        $width = min(500, max(164, $raw));
        if (abs($raw - 260) > 14) {
            $this->sidebarSnapped = $this->sidebarReleasedSnap = false;
        } elseif ($this->sidebarSnapped) {
            if (abs($velocity) >= 50 && (($raw - 260) * $velocity) > 0) {
                $this->sidebarSnapped = false;
                $this->sidebarReleasedSnap = true;
            } else {
                $width = 260;
            }
        } elseif (!$this->sidebarReleasedSnap) {
            $width = 260;
            $this->sidebarSnapped = true;
        }
        $this->sidebarWidth = $width;
    }

    public function finishSidebarResize(): void
    {
        if ($this->sidebarDragStart === null) {
            return;
        }
        $this->sidebarDragStart = null;
        try {
            $this->profiles->setSidebarWidth($this->sidebarWidth);
        } catch (Throwable $e) {
            $this->sidebarWidth = $this->profiles->sidebarWidth();
            $this->report($e->getMessage());
        }
    }

    public function resetSidebarWidth(): void
    {
        $this->sidebarDragStart = $this->sidebarWidth;
        $this->sidebarWidth = 260;
        $this->finishSidebarResize();
    }

    public function visibleTabs(): array
    {
        return array_values(array_filter(
            $this->tabs->items,
            fn(array $row) => $row['spaceId'] === $this->spaces->selection && $row['savedId'] === null,
        ));
    }

    public function tabLabel(array $row): string
    {
        // A tab that has no page's title yet is called by the browser's own words, said in the language; a page's title is shown as it is.
        $title =
            $row['customTitle']
            ?? (
                $row['title'] === BrowserTabs::NEW_TAB_TITLE
                && (
                    ($row['titleIsFallback'] ?? false)
                    || ($row['url'] ?? '') === 'about:blank'
                    && $this->preview?->browsing()
                )
                    ? String(localized: 'New Tab')
                    : $row['title']
            );
        return $this->isPrivate() ? String(localized: '[Private] {title}', title: $title) : $title;
    }

    public function startRename(string $id, string $current): void
    {
        if ($this->closed) {
            return;
        }
        $this->dismissAddress();
        $this->renamingId = $id;
        $this->renameDraft = $current;
        $this->renameFocused = true;
    }

    public function cancelRename(): void
    {
        $this->renamingId = null;
        $this->renameDraft = '';
        $this->renameFocused = false;
    }

    public function commitRename(): void
    {
        $id = $this->renamingId;
        if ($id === null) {
            return;
        }
        $draft = trim($this->renameDraft);
        $this->renamingId = null;
        $this->renameDraft = '';
        $this->renameFocused = false;
        try {
            if (isset($this->saved->items[$id])) {
                if ($draft !== '') {
                    $this->saved->rename($id, $draft);
                }
                $live = $this->savedTab($id);
                if ($live !== null && $draft !== '') {
                    $this->tabs->update($live, ['customTitle' => $draft]);
                }
            } elseif (isset($this->tabs->items[$id])) {
                $this->tabs->update($id, ['customTitle' => $draft === '' ? null : mb_substr($draft, 0, 512)]);
                $this->persistSession();
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function renameFocusChanged(): void
    {
        if (!$this->renameFocused && $this->renamingId !== null) {
            $this->commitRename();
        }
    }

    public function resetTabName(string $tabId): void
    {
        if (!isset($this->tabs->items[$tabId])) {
            return;
        }
        $this->tabs->update($tabId, ['customTitle' => null]);
        $this->persistSession();
    }

    /** Returns the adjacent Space ID without wrapping (null at first/last Space for rubber-band). */
    private function adjacentSpaceId(int $delta): ?string
    {
        $keys = array_keys($this->spaces->items);
        $idx = array_search($this->spaces->selection, $keys, true);
        if ($idx === false) {
            return null;
        }
        return $keys[$idx + $delta] ?? null;
    }

    /** Continuous 0..1 selection progress for bottom Space dots (follows live swipe like Nook SpacesList). */
    public function spaceDotProgress(string $spaceId): float
    {
        $p = $this->spaceSwipeNeighbor !== null
            ? min(1.0, abs($this->spaceSwipeOffset) / max(1.0, $this->sidebarWidth))
            : 0.0;
        if ($spaceId === $this->spaces->selection) {
            return 1.0 - $p;
        }
        if ($spaceId === $this->spaceSwipeNeighbor) {
            return $p;
        }
        return 0.0;
    }

    /** Arc/Nook rubber-band curve (PlatformPageView+macOS.swift): asymptotic 255pt cap past ends. */
    private static function spaceRubberBand(float $raw, float $upper): float
    {
        $clamped = min(max($raw, 0.0), $upper);
        $over = abs($raw - $clamped);
        if ($over <= 0.0) {
            return $raw;
        }
        return $clamped + (($raw < $clamped ? -1.0 : 1.0) * 255.0 * (1.0 - (1.0 / ((($over * 0.15) / 255.0) + 1.0))));
    }

    /**
     * Nook PlatformPageView+macOS.swift exact constants: 0.5x delta, 0.1s velocity window, 5pt/s fling, 0.25s critically damped spring.
     * A touchpad swipe that runs past the first Space is handed to the Library (PlatformPageView's
     * onLeadingOverscroll, BrowserStateLibraryMotion::pullLibraryPast) and the strip stays at 0. That needs the pager
     * even in a window with a single Space.
     */
    public function handleSidebarScroll(
        float $dx,
        float $dy,
        bool $precise,
        bool $momentum,
        int $phase = 0,
        ?float $now = null,
    ): bool {
        if ($this->isPrivate() || $this->closed) {
            return false;
        }
        // Swallow diagonal momentum after a horizontal Space swipe ends so vertical list never nudges/bounces.
        // This runs before the Library check on purpose: a swipe that just opened the Library still owns its
        // momentum, which would otherwise scroll the Library's lists.
        if ($momentum) {
            return $this->spaceSwipeAxis === 1 || $this->spaceSwipeWasHoriz;
        }
        // Nook's pageSwipeEnabled(!isSidebarMenuVisible): no Space paging while the Library is open. Its own swipe surface handles gestures then.
        if ($this->libraryVisible) {
            return false;
        }
        // Unphased wheel events can only page between Spaces, so a single Space ignores them as before.
        if ($phase === 0 && count($this->spaces->items) <= 1) {
            return false;
        }
        $t = $now ?? (hrtime(true) / 1e9);
        $keys = array_keys($this->spaces->items);
        $selIdx = array_search($this->spaces->selection, $keys, true);
        if ($selIdx === false) {
            return false;
        }
        $w = max(164.0, $this->sidebarWidth);
        $maxPos = (count($keys) - 1) * $w;

        if ($phase === InputEvent::PHASE_MAY_BEGIN) {
            $this->spaceSwipeAxis = 0;
            $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            return false;
        }
        if ($phase === InputEvent::PHASE_BEGAN) {
            $this->spaceSwipeAxis = 0;
            $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            $this->spaceSwipeAdopted = abs($this->spaceSwipeOffset) > 0.5;
            $this->spaceSwipeRaw = ($selIdx * $w) - $this->spaceSwipeOffset;
            $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
            ++$this->spaceSwipeToken;
        }
        if ($phase === InputEvent::PHASE_ENDED || $phase === InputEvent::PHASE_CANCELLED) {
            $wasHoriz = $this->spaceSwipeAxis === 1;
            $this->spaceSwipeAxis = 0;
            $this->spaceSwipeWasHoriz = $wasHoriz;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            if ($wasHoriz) {
                $this->finishSpaceSwipe($phase === InputEvent::PHASE_CANCELLED);
                return true;
            }
            return false;
        }
        if ($phase === 0 && ($t - $this->spaceSwipeLast) > 0.25) {
            $this->spaceSwipeAxis = 0;
            $this->spaceSwipeWasHoriz = false;
            $this->spaceSwipeAccumX = $this->spaceSwipeAccumY = 0.0;
            $this->spaceSwipeAdopted = false;
            $this->spaceSwipeRaw = $selIdx * $w;
            $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
        }
        if ($this->spaceSwipeAxis === -1) {
            return false;
        }
        if ($this->spaceSwipeAxis === 0) {
            $this->spaceSwipeAccumX += abs($dx);
            $this->spaceSwipeAccumY += abs($dy);
            if ($this->spaceSwipeAccumY >= 6.0 && $this->spaceSwipeAccumY > ($this->spaceSwipeAccumX * 1.15)) {
                $this->spaceSwipeAxis = -1;
                return false;
            }
            if ($this->spaceSwipeAccumX < 2.0 || $this->spaceSwipeAccumX <= ($this->spaceSwipeAccumY * 1.15)) {
                // While axis is undecided on a trackpad gesture, absorb small diagonal jitter if horizontal is present.
                return $precise && abs($dx) > 0.0 && $this->spaceSwipeAccumX >= ($this->spaceSwipeAccumY * 0.5);
            }
            $this->spaceSwipeAxis = 1;
            // A vertical gesture must not strand an outgoing page. Adopt
            // the current presentation only when the horizontal axis wins.
            if ($this->spaceSpring !== null || $phase === 0) {
                $this->spaceSpring = null;
                $this->spaceSwipeRaw = ($selIdx * $w) - $this->spaceSwipeOffset;
                $this->spaceSwipeSamples = [[$t, $this->spaceSwipeRaw]];
            }
            ++$this->spaceSwipeToken;
        }
        $this->spaceSwipeLast = $t;
        // PlatformPageView+macOS.swift: raw += scrollingDeltaX * -0.5 (our $dx is -scrollingDeltaX).
        $this->spaceSwipeRaw += $dx * 0.5;
        $this->spaceSwipeSamples[] = [$t, $this->spaceSwipeRaw];
        while (count($this->spaceSwipeSamples) > 1 && ($t - $this->spaceSwipeSamples[0][0]) > 0.1) {
            array_shift($this->spaceSwipeSamples);
        }
        // PlatformPageView.drag(.changed) with a leading-overscroll listener: on the first Space a negative strip
        // position moves the Library instead of the strip. Touchpad gestures only ($phase !== 0); Nook sends
        // unphased wheel events to wheelPage, which never pulls.
        if ($this->spaceSwipeRaw < 0.0 && $selIdx === 0 && $phase !== 0) {
            $this->spaceSwipeOffset = 0.0;
            $this->spaceSwipeNeighbor = null;
            $this->spaceSwipeSide = 0;
            $this->pullLibraryPast($this->spaceSwipeRaw);
            return true;
        }
        // The same gesture has come back to a position of 0 or more: release the Library closed and page normally from here.
        if ($this->pullsLibrary()) {
            $this->endLibraryPull(0.0, 0.0);
        }
        $shown = self::spaceRubberBand($this->spaceSwipeRaw, $maxPos);
        $this->spaceSwipeOffset = ($selIdx * $w) - $shown;
        if ($shown < ($selIdx * $w) && $selIdx > 0) {
            $this->spaceSwipeNeighbor = $keys[$selIdx - 1];
            $this->spaceSwipeSide = -1;
        } elseif ($shown > ($selIdx * $w) && ($selIdx + 1) < count($keys)) {
            $this->spaceSwipeNeighbor = $keys[$selIdx + 1];
            $this->spaceSwipeSide = 1;
        } else {
            $this->spaceSwipeNeighbor = null;
            $this->spaceSwipeSide = 0;
        }
        if ($phase === 0) {
            $tok = ++$this->spaceSwipeToken;
            $weak = WeakReference::create($this);
            App::after(0.10, static function () use ($weak, $tok): void {
                $s = $weak->get();
                if ($s !== null && !$s->closed && $s->spaceSwipeToken === $tok) {
                    $s->spaceSwipeAxis = 0;
                    $s->finishSpaceSwipe(false);
                }
            });
        }
        return true;
    }

    /** Points/second over the last 100ms of raw strip positions (PlatformPageView+macOS.swift). */
    public function spaceSwipeVelocity(): float
    {
        if (count($this->spaceSwipeSamples) < 2) {
            return 0.0;
        }
        [$t0, $p0] = $this->spaceSwipeSamples[0];
        [$t1, $p1] = array_last($this->spaceSwipeSamples);
        $elapsed = $t1 - $t0;
        if ($elapsed <= 0.0 || $elapsed >= 0.1) {
            return 0.0;
        }
        return ($p1 - $p0) / $elapsed;
    }

    public function finishSpaceSwipe(bool $cancelled = false): void
    {
        // PlatformPageView.drag, cases .ended with a leading pull and .cancelled. The Library is released at the
        // finger distance and velocity, both twice the strip's because the strip moves at half speed. A cancelled
        // gesture releases it at 0. The strip itself goes back to rest without animation.
        if ($this->pullsLibrary()) {
            $velocity = $cancelled ? 0.0 : $this->spaceSwipeVelocity();
            $distance = $cancelled ? 0.0 : max(-$this->spaceSwipeRaw * 2.0, 0.0);
            $this->spaceSwipeSamples = [];
            $this->spaceSwipeRaw = 0.0;
            $this->spaceSwipeOffset = 0.0;
            $this->spaceSwipeNeighbor = null;
            $this->spaceSwipeSide = 0;
            $this->endLibraryPull($distance, -$velocity * 2.0);
            return;
        }
        $keys = array_keys($this->spaces->items);
        $count = count($keys);
        $selIdx = array_search($this->spaces->selection, $keys, true);
        if ($selIdx === false) {
            return;
        }
        $w = max(164.0, $this->sidebarWidth);
        $raw = $this->spaceSwipeRaw;
        $velocity = $cancelled ? 0.0 : $this->spaceSwipeVelocity();
        $this->spaceSwipeSamples = [];

        if ($cancelled || $raw < 0.0) {
            $target = $cancelled ? $selIdx : 0;
        } else {
            $floor = min((int) floor($raw / $w), $count - 1);
            if (abs($velocity) >= 5.0) { // PlatformPageView.flingVelocity = 5
                $pick = $this->spaceSwipeAdopted
                    ? $floor + ($velocity > 0 ? 1 : -1)
                    : ($velocity > 0 ? $floor + 1 : $floor);
            } else {
                $pick = (int) round($raw / $w);
            }
            $target = min(max($pick, $floor - 1, 0), $floor + 1, $count - 1);
        }
        $targetPos = $target * $w;
        // Carry the flick into the spring only when it heads for the target.
        if ($velocity >= 0.0 === $targetPos < $raw) {
            $velocity = 0.0;
        }

        $changed = $target !== $selIdx;
        if ($changed) {
            $prev = $this->spaces->selection;
            $this->switchSpace($keys[$target]);
            $this->spaceSwipeNeighbor = $prev;
            $this->spaceSwipeSide = $selIdx < $target ? -1 : 1;
        }
        $this->spaceSwipeOffset = $targetPos - self::spaceRubberBand($raw, ($count - 1) * $w);
        $this->spaceSwipeRaw = $targetPos;
        $this->animateSpaceSpring(-$velocity);
    }

    /** @var array{int,float,float,string}|null Start time (ns), displacement, velocity and target Space. */
    private ?array $spaceSpring = null;

    private function resetSpaceSpring(): void
    {
        $this->spaceSpring = null;
        $this->spaceSwipeOffset = 0.0;
        $this->spaceSwipeNeighbor = null;
        $this->spaceSwipeSide = 0;
    }

    private function animateSpaceSpring(float $velocity): void
    {
        ++$this->spaceSwipeToken;
        $rt = $this->window?->runtime;
        if ($rt?->reduceMotion || $rt?->occluded || abs($this->spaceSwipeOffset) < 0.1 && abs($velocity) < 1.0) {
            $this->resetSpaceSpring();
        } else {
            $this->spaceSpring = [hrtime(true), $this->spaceSwipeOffset, $velocity, $this->spaces->selection];
        }
        $this->window?->invalidate();
    }

    /** Sample the same critically damped response as the dots, once per display time, without a timer chain. */
    public function advanceSpaceSpring(\MyPHP\UI\Runtime $rt): void
    {
        if ($this->spaceSpring === null) {
            return;
        }
        [$start, $x0, $v0, $target] = $this->spaceSpring;
        $dt = max(0.0, ($rt->now - $start) / 1e9);
        if ($this->closed || $rt->reduceMotion || $rt->occluded || $target !== $this->spaces->selection || $dt >= 0.6) {
            $this->resetSpaceSpring();
            return;
        }
        $omega = (2.0 * M_PI) / 0.25;
        $decay = exp(-$omega * $dt);
        $travel = ($v0 + ($omega * $x0)) * $dt;
        $x = ($x0 + $travel) * $decay;
        $v = ($v0 - ($omega * $travel)) * $decay;
        if (abs($x) < 0.1 && abs($v) < 1.0) {
            $this->resetSpaceSpring();
            return;
        }
        $this->spaceSwipeOffset = $x;
        $rt->animationFrame();
    }

    private function saveFolderDestination(string $folderId, string $url): string
    {
        $id = $this->saved->create(
            $this->spaces->selection,
            BrowserSavedItems::PINNED,
            $url,
            $url,
            null,
            $folderId,
        );
        $this->saved->toggleFolder($folderId, true);
        return $id;
    }

    /** User intent is a draft. Explicit page creation is also used by split panes and fixtures. */
    public function requestNewTab(?string $folderId = null): void
    {
        if (!$this->canOpenTab() || $this->onboardingVisible || $this->window?->isDestroyed()) {
            return;
        }
        if (!$this->allowsWebNavigation()) {
            $this->openPreviewTab(false);
            return;
        }
        $this->beginAddress(true, true, $folderId);
    }

    public function openTab(string $url = 'about:blank', bool $background = false, ?string $folderId = null): void
    {
        if ($this->closed || $this->window?->isDestroyed()) {
            return;
        }
        $targetFolder = !$background ? $folderId ?? $this->draftFolderId : $folderId;
        if ($this->preview !== null) {
            if ($url === 'about:blank') {
                $this->openPreviewTab($background);
            } elseif (!$this->allowsWebNavigation()) {
                $this->rejectPreviewNavigation();
            } else {
                try {
                    $url = WebKitPreview::destination($url);
                    if ($targetFolder !== null) {
                        if ($this->isPrivate() || !$this->canOpenTab() || !self::restorableWebKitURL($url)) {
                            $this->report('The operation couldn’t be completed.');
                            return;
                        }
                        $saved = $this->saveFolderDestination($targetFolder, $url);
                        if (!$background) {
                            $this->dismissAddress();
                        }
                        if ($this->openWebKitSaved($this->saved->get($saved), $background) === null) {
                            $this->saved->remove($saved);
                        }
                        return;
                    }
                    if (($id = $this->openPreviewTab($background, initial: false)) !== null) {
                        if (!$background) {
                            $this->dismissAddress();
                            $this->draftNewTab = false;
                        }
                        $this->navigateTab($id, $url);
                        $this->syncAddress($id);
                    }
                } catch (\Throwable $error) {
                    $this->report($error->getMessage());
                }
            }
            return;
        }
        if ($url === 'about:blank') {
            if (!$background) {
                $this->requestNewTab($folderId);
            }
            return;
        }
        if (!$background) {
            $this->draftNewTab = false;
            $this->addressFocused = false;
            $this->draftFolderId = null;
            $this->commandPalette->close();
            $this->paletteSearchFocused = false;
        }
        if ($targetFolder !== null && !$this->isPrivate()) {
            try {
                $url = NavigationInput::url($url);
                $savedId = $this->saveFolderDestination($targetFolder, $url);
                $this->addTab($url, $background, $this->spaces->selection, $savedId);
                return;
            } catch (Throwable $e) {
                $this->report($e->getMessage());
                return;
            }
        }
        $this->addTab($url, $background, $this->spaces->selection);
    }
}
