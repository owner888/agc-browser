<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Image;
use MyPHP\UI\InputEvent;
use WeakReference;

/**
 * The Library: History, Archive, Spaces and Downloads, lying under the browser, which moves over to show it.
 *
 * Follows Nook v1.7.0 (d4cc502), part for part: LibraryMotion and LibrarySwipeSurfaceView of LibraryOverlay.swift,
 * LibrarySwipeDecision.swift, and the onPageOverscrollLeading listener of SpacesSideBarView.swift. The sections below
 * carry those names. Two gestures move it: the Space pager (BrowserStateThemeSwipe) hands over a swipe that runs past
 * the first Space, and a sideways swipe over the open Library closes it again. Either ends in releaseLibrary().
 *
 * Its position is kept as Nook's BrowserWindowState keeps it, in two values: $libraryVisible for open or shut, and
 * $libraryDrag for the distance a gesture is holding it at. The view (BrowserLibraryOverlay) turns them into offsets
 * and opacities, and withAnimation() carries those from the old values to the new.
 */
trait BrowserStateLibraryMotion
{
    /** LibrarySwipeDecision.flick, in points a second: a release quicker than this goes the way it was moving. */
    public const LIBRARY_FLICK = 150.0;
    /** LibrarySwipeDecision.commit, in points: a slower release has to be this far from where the gesture started. */
    public const LIBRARY_COMMIT = 40.0;
    /** NookDesign.Size: libraryList, librarySpaces, libraryMin, libraryEdgeGap. */
    public const LIBRARY_LIST = 420.0, LIBRARY_SPACES = 840.0, LIBRARY_MIN = 417.0, LIBRARY_EDGE_GAP = 56.0;
    /** NookDesign.Motion.librarySpring: a response of 0.25 s with no overshoot, the same as the Space pager's. */
    public const LIBRARY_SPRING_RESPONSE = 0.25;
    /** NookDesign.Motion: libraryRubberBand, libraryVelocityWindow (seconds), swipeAxisLock (points), swipeIdleTimeout (seconds). */
    public const
        LIBRARY_RUBBER_BAND = 0.55,
        LIBRARY_VELOCITY_WINDOW = 0.1,
        LIBRARY_AXIS_LOCK = 10.0,
        LIBRARY_IDLE_TIMEOUT = 1.0
    ;

    /** The distance, in points, a gesture holds the Library out at. Null with no gesture under way: $libraryVisible decides then. */
    public ?float $libraryDrag = null;
    /** The window's width at the last layout of the push container. INF before the first one, which puts no cap on the Library's width. */
    public float $libraryWindowWidth = INF;
    /** The animation of the last open or close, reused for the window buttons, and the alpha they were last given (BrowserLibraryOverlay::trafficLights). */
    public ?Animation $libraryAnimation = null;
    public float $libraryLightsAlpha = 1.0;
    /** The id of the Library's tab, row or button under the pointer, '' for none. */
    public string $libraryHover = '';
    /** True while the search field of the page has keyboard focus. */
    public bool $libraryQueryFocused = false;
    /** Downloads page: the profile whose downloads are listed (SidebarMenuDownloadsTab.profileID), as downloadProfile() names it; '' for all. */
    public string $libraryDownloadsProfile = '';
    /** @var array<string,string> the title of the preview's Open button for the file at each path, once worked out (openTitle) */
    public array $downloadOpenTitles = [];
    /** History page: whether the filter chips are unfolded, the range picked ('today', 'week', 'month', 'all'), and the number of entries listed, which grows by a page when the list's last row is reached. */
    public bool $libraryFiltersShown = false;
    public string $libraryRange = 'week';
    public int $libraryHistoryShown = BrowserSidebarMenuHistoryTab::PAGE;
    /** @var array<string, ?Image> Finder icons for downloaded files, keyed by path (loadDownloadIcon). Null until the icon has arrived, and for a file without one. */
    public array $downloadIcons = [];
    /** The download open in the in-window preview: the id its row acts by (an int for one of this session, a string for a history record), null for none. */
    public int|string|null $previewingDownload = null;
    /** Whether the preview's card has come in: false as it opens and as it closes, which it animates from and to. */
    public bool $downloadPreviewAppeared = false;
    private int $downloadPreviewGen = 0;

    /** Set by the Space pager for as long as its swipe is past the first Space (PlatformPageView's leadingPull): the distance pulled. */
    private ?float $libraryLeadingPull = null;
    /** LibrarySwipeSurfaceView's claim on the current gesture: null undecided, true taken, false left to the views below. */
    private ?bool $librarySwipeClaimed = null;
    private float $librarySwipeTravelX = 0.0, $librarySwipeTravelY = 0.0;
    /** True after a gesture was taken, so that the momentum events that follow it are swallowed as well. */
    private bool $librarySwipeKeptLast = false;
    /** The gesture being tracked: its current distance and the [time, distance] samples of the last 0.1 s, for the release velocity. */
    private float $librarySwipeDistance = 0.0;
    /** @var list<array{0: float, 1: float}> */
    private array $librarySwipeSamples = [];
    private int $librarySwipeToken = 0;

    // MARK: LibrarySwipeDecision

    /** Width rule taken from Arc: the preferred width, but at least 56 points short of the window's and never below 417. */
    public static function libraryWidthIn(
        float $preferred,
        float $windowWidth,
        float $minimum = self::LIBRARY_MIN,
        float $edgeGap = self::LIBRARY_EDGE_GAP,
    ): float {
        return max($minimum, min($preferred, $windowWidth - $edgeGap));
    }

    /**
     * Decides open (true) or shut for a released gesture. $distance runs from 0 (shut) to $width (open), $velocity is
     * in points a second with opening as the positive direction, and $wasOpen tells which state the gesture began in.
     */
    public static function libraryOpens(float $distance, float $velocity, float $width, bool $wasOpen): bool
    {
        if (abs($velocity) > self::LIBRARY_FLICK) {
            return $velocity > 0;
        }
        return $wasOpen ? $distance > ($width - self::LIBRARY_COMMIT) : $distance > self::LIBRARY_COMMIT;
    }

    // MARK: LibraryMotion

    /** Preferred width per page. The Spaces page needs twice the room, for two columns next to each other. */
    public static function libraryPreferredWidth(string $tab): float
    {
        return $tab === 'spaces' ? self::LIBRARY_SPACES : self::LIBRARY_LIST;
    }

    public static function libraryWidth(string $tab, float $windowWidth): float
    {
        return self::libraryWidthIn(self::libraryPreferredWidth($tab), $windowWidth);
    }

    /**
     * Points of the Library currently uncovered, which is also the browser's displacement before the sidebar is
     * discounted. During a gesture it is the drag distance, with growing resistance beyond $width; without one it is
     * $width or 0.
     */
    public function libraryShown(float $width): float
    {
        $drag = $this->libraryDrag;
        if ($drag === null) {
            return $this->libraryVisible ? $width : 0.0;
        }
        if ($drag <= $width) {
            return max($drag, 0.0);
        }
        $over = $drag - $width;
        $k = self::LIBRARY_RUBBER_BAND;
        return $width + (($over * $k * $width) / ($width + ($k * $over)));
    }

    /** The settle spring. $initialVelocity is relative: 1 means the whole remaining change per second. */
    private static function librarySpring(float $initialVelocity = 0.0): Animation
    {
        return Animation::interpolatingSpring(
            duration: self::LIBRARY_SPRING_RESPONSE,
            bounce: 0.0,
            initialVelocity: $initialVelocity,
        );
    }

    /** Ends a gesture: picks open or shut with libraryOpens() and springs there, starting at the release velocity. */
    public function releaseLibrary(float $distance, float $velocity, float $width): void
    {
        $wasOpen = $this->libraryVisible;
        $opens = self::libraryOpens($distance, $velocity, $width, $wasOpen);
        $remaining = ($opens ? $width : 0.0) - min(max($distance, 0.0), $width);
        $relativeVelocity = abs($remaining) > 1.0 ? $velocity / $remaining : 0.0;
        $this->moveLibrary(self::librarySpring($relativeVelocity), $opens);
    }

    /** Opens without a gesture. An unfinished drag is discarded, so a click on the button cannot be overruled by it. */
    public function presentLibrary(): void
    {
        $this->moveLibrary(self::librarySpring(), true);
    }

    public function closeLibrary(): void
    {
        $this->moveLibrary(self::librarySpring(), false);
    }

    private function moveLibrary(Animation $animation, bool $visible): void
    {
        $this->libraryAnimation = $animation;
        withAnimation($animation, function () use ($visible): void {
            $this->libraryDrag = null;
            $this->libraryVisible = $visible;
        });
        if (!$visible) {
            $this->libraryPageGone();
        }
    }

    // MARK: AGC Browser's additions

    /** The pages on offer. A private window has no archive and no Spaces. @return list<string> */
    public function libraryTabs(): array
    {
        return $this->isPrivate() ? ['history', 'downloads'] : ['history', 'archive', 'spaces', 'downloads'];
    }

    /** Entry point for the sidebar button, the menu item and the shortcut. Without $tab the page shown last time comes back. */
    public function openLibrary(?string $tab = null): void
    {
        if ($this->closed || $this->window?->isDestroyed()) {
            return;
        }
        if ($tab !== null && $tab !== $this->libraryTab) {
            $this->selectLibraryTab($tab);
        }
        $this->libraryComesOut();
        $this->presentLibrary();
    }

    public function toggleLibrary(?string $tab = null): void
    {
        if ($this->libraryVisible && ($tab === null || $this->libraryTab === $tab)) {
            $this->closeLibrary();
        } else {
            $this->openLibrary($tab);
        }
    }

    /** Switches page. Search text, filters and hover belong to the page left behind and are reset, like the @State of a SwiftUI view that goes away. */
    public function selectLibraryTab(string $tab): void
    {
        $this->libraryTab = $tab;
        $this->libraryPageGone();
    }

    /**
     * Action of the brush button on a Space column. AGC Browser's theme editor is a panel of the window that edits the
     * selected Space, so the Library closes, the Space is selected and the editor opens. Nook shows a popover on the column.
     */
    public function editLibrarySpaceTheme(string $id): void
    {
        if ($this->isPrivate() || $this->closed || !isset($this->spaces->items[$id])) {
            return;
        }
        $this->closeLibrary();
        $this->switchSpace($id);
        $this->openThemeEditor();
    }

    /** Resets the per-page state. */
    private function libraryPageGone(): void
    {
        $this->libraryQuery = '';
        $this->libraryQueryFocused = false;
        $this->libraryFiltersShown = false;
        $this->libraryDownloadsProfile = '';
        $this->libraryRange = 'week';
        $this->libraryHistoryShown = BrowserSidebarMenuHistoryTab::PAGE;
        $this->libraryHover = '';
    }

    /** Before the Library shows: closes the address panel, the theme editor and site settings, and falls back to the first page if the current one is not offered in this window. */
    private function libraryComesOut(): void
    {
        $this->dismissAddress();
        if ($this->themeEditorVisible) {
            $this->closeThemeEditor();
        }
        $this->siteSettingsVisible = false;
        $tabs = $this->libraryTabs();
        if (!in_array($this->libraryTab, $tabs, true)) {
            $this->selectLibraryTab($tabs[0]);
        }
    }

    /** Favicon for a History or Archive row: the one cached this session for $url's site in the active profile, or null. Nothing is fetched. */
    public function libraryFavicon(string $url): ?Image
    {
        return $this->favicons->peek(FaviconCache::scoped($this->activeProfile(), FaviconCache::origin($url)));
    }

    // MARK: SpacesSideBarView.onPageOverscrollLeading, called by the Space pager (PlatformPageView)

    /**
     * Called by the pager for every event of a swipe that is past the first Space. $raw is the strip position, which
     * is negative there and moves at half the fingers' speed, so the drag distance is twice its size.
     */
    private function pullLibraryPast(float $raw): void
    {
        $distance = -$raw * 2.0;
        $this->libraryLeadingPull = $distance;
        // First event of a pull: it always opens on the Spaces page.
        if ($this->libraryDrag === null && $distance > 0.0) {
            if ($this->libraryTab !== 'spaces') {
                $this->selectLibraryTab('spaces');
            }
            $this->libraryComesOut();
        }
        // A distance of 0 is stored as null. Kept as 0.0 it would count as a drag in progress and hold the Library closed.
        $this->libraryDrag = $distance > 0.0 ? $distance : null;
    }

    /** True while a pager swipe is driving the Library. */
    private function pullsLibrary(): bool
    {
        return $this->libraryLeadingPull !== null;
    }

    /** The pager's swipe ended at $distance points with the fingers moving at $velocity points a second. */
    private function endLibraryPull(float $distance, float $velocity): void
    {
        $this->libraryLeadingPull = null;
        $this->releaseLibrary($distance, $velocity, self::libraryWidth('spaces', $this->libraryWindowWidth));
    }

    // MARK: LibrarySwipeSurface

    /**
     * Scroll handler of the surface that covers the window while the Library is open. It takes a touchpad gesture
     * once that has moved more than 10 points and mostly sideways, and from then on the Library follows the fingers.
     * Everything else returns false and goes to the views below: mouse wheels, vertical scrolling, and the first
     * events of a gesture. $dx and $dy arrive as onScrollWheel passes them, with the sign of the scrolling deltas flipped.
     */
    public function swipeLibrary(
        float $dx,
        float $dy,
        bool $precise,
        bool $momentum,
        int $phase,
        float $width,
        ?float $now = null,
    ): bool {
        if (!$this->libraryVisible || !$precise) {
            return false;
        }
        if ($momentum) {
            return $this->librarySwipeKeptLast;
        }
        $time = $now ?? (hrtime(true) / 1e9);
        if ($this->librarySwipeClaimed === true) {
            return $this->trackLibrarySwipe(-$dx, $phase, $width, $time);
        }
        if ($phase === InputEvent::PHASE_BEGAN || $phase === InputEvent::PHASE_MAY_BEGIN) {
            $this->librarySwipeClaimed = null;
            $this->librarySwipeKeptLast = false;
            $this->librarySwipeTravelX = $this->librarySwipeTravelY = 0.0;
            return false;
        }
        if ($phase !== InputEvent::PHASE_CHANGED || $this->librarySwipeClaimed !== null) {
            return false;
        }
        $this->librarySwipeTravelX += -$dx;
        $this->librarySwipeTravelY += -$dy;
        // The axis is fixed for the rest of the gesture by whichever direction passes the 10-point threshold first.
        if (
            abs($this->librarySwipeTravelX) > self::LIBRARY_AXIS_LOCK
            && abs($this->librarySwipeTravelX) > abs($this->librarySwipeTravelY)
        ) {
            $this->librarySwipeClaimed = true;
            $this->librarySwipeKeptLast = true;
            $this->librarySwipeDistance = $width + $this->librarySwipeTravelX;
            $this->librarySwipeSamples = [[$time, $this->librarySwipeDistance]];
            $this->libraryDrag = max($this->librarySwipeDistance, 0.0);
            $this->armLibrarySwipeIdle($width);
            return true;
        }
        if (abs($this->librarySwipeTravelY) > self::LIBRARY_AXIS_LOCK) {
            $this->librarySwipeClaimed = false;
        }
        return false;
    }

    /** One event of a taken gesture. $towardOpen is the horizontal step, positive when the fingers move right. */
    private function trackLibrarySwipe(float $towardOpen, int $phase, float $width, float $time): bool
    {
        if ($phase === InputEvent::PHASE_CHANGED) {
            $this->librarySwipeDistance += $towardOpen;
            $this->librarySwipeSamples[] = [$time, $this->librarySwipeDistance];
            $this->librarySwipeSamples = array_values(array_filter(
                $this->librarySwipeSamples,
                static fn(array $s): bool => ($time - $s[0]) <= self::LIBRARY_VELOCITY_WINDOW,
            ));
            $this->libraryDrag = max($this->librarySwipeDistance, 0.0);
            $this->armLibrarySwipeIdle($width);
        } elseif ($phase === InputEvent::PHASE_ENDED || $phase === InputEvent::PHASE_CANCELLED) {
            $this->endLibrarySwipe($width, false);
        }
        return true;
    }

    /** Safety net for a gesture whose end event never arrives: after a second without events it is released as it stands. */
    private function armLibrarySwipeIdle(float $width): void
    {
        $token = ++$this->librarySwipeToken;
        $weak = WeakReference::create($this);
        App::after(self::LIBRARY_IDLE_TIMEOUT, static function () use ($weak, $token, $width): void {
            $s = $weak->get();
            if ($s !== null && !$s->closed && $s->librarySwipeToken === $token && $s->librarySwipeClaimed === true) {
                $s->endLibrarySwipe($width, false);
            }
        });
    }

    /** Called when the window stops being the key window. A gesture in progress is released with zero velocity, so distance alone decides. */
    public function interruptLibrarySwipe(): void
    {
        if ($this->librarySwipeClaimed === true) {
            $this->endLibrarySwipe(self::libraryWidth($this->libraryTab, $this->libraryWindowWidth), true);
        }
    }

    private function endLibrarySwipe(float $width, bool $interrupted): void
    {
        ++$this->librarySwipeToken;
        $velocity = 0.0;
        $a = array_first($this->librarySwipeSamples);
        $b = array_last($this->librarySwipeSamples);
        if (!$interrupted && $a !== null && $b !== null && $b[0] > $a[0]) {
            $velocity = ($b[1] - $a[1]) / ($b[0] - $a[0]);
        }
        $this->librarySwipeClaimed = null;
        $this->librarySwipeSamples = [];
        $this->releaseLibrary($this->librarySwipeDistance, $velocity, $width);
    }
}
