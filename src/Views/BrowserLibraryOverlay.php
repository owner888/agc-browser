<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Color;
use GeometryProxy;
use KeyEquivalent;
use KeyPressResult;
use MyPHP\UI\Animation;
use MyPHP\UI\Context;
use MyPHP\UI\Declarative\View;
use MyPHP\UI\Node;

/**
 * Layout of the Library and the browser above it. The Library is drawn on the window background, starting at the
 * window's left edge, and the whole browser (sidebar and page together) is shifted right to uncover it.
 *
 * Follows Nook v1.7.0 (d4cc502) LibraryOverlay.swift view for view: LibraryPushContainer, LibraryFade, LibraryPanel
 * and LibrarySwipeSurface, plus TrafficLights from WindowView.swift. The state and the gesture rules are in
 * BrowserStateLibraryMotion.
 */
final class BrowserLibraryOverlay
{
    /**
     * All the numbers of the layout in one place, for the Library uncovered by $shown of its $width points next to a
     * sidebar that is $sidebarWidth wide (0 when hidden). They are those of LibraryPushContainer, LibraryFade,
     * LibraryPanel and TrafficLights.
     *
     * progress: $shown as a fraction of $width, at most 1.
     * push: the browser's shift. The sidebar's width is taken off in proportion to progress, because the sidebar
     *   fades out instead of travelling, so that the page ends up directly beside the Library.
     * sidebarOpacity: reaches 0 at progress 0.5.
     * panelOffset: the Library lags behind by 30% of the part still covered, which makes it look like a lower layer.
     * panelOpacity: reaches 1 at progress 0.5.
     * lights: alpha of the window buttons. It drops to 0 at progress 0.5 and is back at 1 when the Library is open.
     * @return array{progress: float, push: float, sidebarOpacity: float, panelOffset: float, panelOpacity: float, lights: float}
     */
    public static function stand(float $width, float $shown, float $sidebarWidth): array
    {
        $progress = $width > 0.0 ? min($shown / $width, 1.0) : 0.0;
        return [
            'progress' => $progress,
            'push' => max($shown - ($sidebarWidth * $progress), 0.0),
            'sidebarOpacity' => 1.0 - min($progress * 2.0, 1.0),
            'panelOffset' => -($width - $shown) * 0.3,
            'panelOpacity' => min(1.0, $shown / max($width * 0.5, 1.0)),
            'lights' => abs(1.0 - (2.0 * $progress)),
        ];
    }

    /**
     * LibraryPushContainer. $browser is the NavigationSplitView, $sidebar its sidebar list (LibraryFade is applied to
     * it here), and $sidebarWidth the width the sidebar currently takes, 0 when it is hidden.
     */
    public static function pushContainer(BrowserState $s, View $browser, View $sidebar, float $sidebarWidth): View
    {
        return GeometryReader(static function (GeometryProxy $proxy) use ($s, $browser, $sidebar, $sidebarWidth) {
            $windowWidth = (float) $proxy->size[0];
            if ($s->libraryWindowWidth !== $windowWidth) {
                $s->libraryWindowWidth = $windowWidth;
            }
            $width = BrowserState::libraryWidth($s->libraryTab, $windowWidth);
            $shown = $s->libraryShown($width);
            $at = self::stand($width, $shown, $sidebarWidth);
            // LibraryFade. Hit testing goes off as soon as anything of the Library shows, because the Library is then partly under the sidebar and must get the clicks.
            // The same for assistive technology: a control of the sidebar under the Library is not to be read or pressed.
            $sidebar
                ->opacity($at['sidebarOpacity'])
                ->allowsHitTesting($at['progress'] == 0.0)
                ->accessibilityHidden($at['progress'] > 0.0);
            return ZStack(alignment: Alignment::topLeading)(
                self::trafficLights($s, $at['lights']),
                // LibraryPanel. It exists only while $shown > 0 and has no transition: on a button click it is
                // complete from the first frame and the browser slides away from it; on close it is removed
                // immediately while the browser slides back.
                $shown > 0.0
                    ? BrowserSidebarMenu::body($s)
                        ->frame(width: $width)
                        ->frame(maxHeight: INF)
                        ->offset(x: $at['panelOffset'])
                        ->opacity($at['panelOpacity'])
                        ->frame(maxWidth: INF, alignment: Alignment::leading)
                        ->id('library-panel')
                    : null,
                $browser->offset(x: $at['push'])->id('library-browser'),
                // Click target that closes the Library. It spans only the part of the window to the right of the
                // Library; the first, non-interactive column keeps it off the Library itself.
                $shown > 0.0
                    ? HStack(spacing: 0)(
                        Color(Color::clear)->frame(width: $shown)->allowsHitTesting(false),
                        Color(Color::clear)->onTapGesture(fn() => $s->closeLibrary())->id('library-dismiss'),
                    )->id('library-beside')
                    : null,
                $s->libraryVisible ? self::swipeSurface($s, $width) : null,
            );
        });
    }

    /**
     * TrafficLights. Sets the alpha of the window's close, minimize and zoom buttons. During a drag the value is
     * applied directly; after a release or a button click it runs along $s->libraryAnimation, in step with the
     * offsets and opacities that withAnimation() is moving.
     */
    private static function trafficLights(BrowserState $s, float $alpha): View
    {
        return Representable(static function (Context $c) use ($s, $alpha): Node {
            $n = $c->box(0, 0, 0);
            $animation =
                $s->libraryDrag === null && $s->libraryAnimation !== null
                    ? $s->libraryAnimation
                    : new Animation(Animation::NONE);
            $shown = $c->animateTo($n, 'alpha', $alpha, $animation);
            if ($shown !== $s->libraryLightsAlpha) {
                $s->libraryLightsAlpha = $shown;
                $s->window?->setWindowButtonAlpha($shown);
            }
            return $n;
        })->id('library-traffic-lights');
    }

    /**
     * LibrarySwipeSurface. A clear view over the whole window, present while the Library is open. It handles scroll
     * events only (BrowserState::swipeLibrary decides which); clicks fall through to the views below.
     */
    private static function swipeSurface(BrowserState $s, float $width): View
    {
        $surface = Color(Color::clear)
            ->onScrollWheel(
                fn(float $dx, float $dy, bool $precise, bool $momentum, int $phase = 0): bool => $s->swipeLibrary(
                    $dx,
                    $dy,
                    $precise,
                    $momentum,
                    $phase,
                    $width,
                ),
            );
        // Not in Nook: Escape closes the Library, as it closes AGC Browser's other panels. While a download is previewed
        // over the Library the key is the preview's: a view that asks for a key takes it, whatever its handler answers.
        if ($s->previewingDownload === null) {
            $surface = $surface->onKeyPress(KeyEquivalent::escape, function () use ($s): KeyPressResult {
                $s->closeLibrary();
                return KeyPressResult::handled;
            });
        }
        return $surface->id('library-swipe');
    }
}
