<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Edge;
use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;

/**
 * The controls of a page that is a PDF: zoom, open in the default PDF application, print, save. One group floating
 * over the bottom of the page, in place of the engine's own viewer toolbar, which is off. Shown as the PDF appears
 * and whenever the pointer moves over the page, gone three seconds later unless the pointer is on it. Follows Nook
 * v1.7.0's PDFControlsView.
 */
final class BrowserPdfControls
{
    /** NookDesign.Spacing.xxs, between the buttons and around them; Radius.md; Spacing.xxxl, under the group. */
    private const GAP = 2.0, RADIUS = 8.0, BOTTOM = 24.0;
    /** NookDesign.Motion.standard: a smooth 0.22 s. */
    private const STANDARD_DURATION = 0.22;

    public static function view(BrowserState $s): View
    {
        $visible = $s->pdfControlsVisible();
        return VStack(spacing: 0)(
            Spacer(),
            HStack(spacing: self::GAP)(
                BrowserSidebarMenu::iconButton(
                    $s,
                    'pdf-zoom-out',
                    'Zoom Out',
                    'minus.magnifyingglass',
                    fn() => App::later(fn() => $s->zoom(-1)),
                ),
                BrowserSidebarMenu::iconButton($s, 'pdf-zoom-in', 'Zoom In', 'plus.magnifyingglass', fn() => App::later(
                    fn() => $s->zoom(1),
                )),
                BrowserSidebarMenu::iconButton(
                    $s,
                    'pdf-open',
                    'Open in Preview',
                    'arrow.up.forward.app',
                    fn() => App::later(fn() => $s->openCurrentPdfInDefaultApp()),
                ),
                BrowserSidebarMenu::iconButton($s, 'pdf-print', 'Print', 'printer', fn() => App::later(
                    fn() => $s->printCurrentPage(),
                )),
                BrowserSidebarMenu::iconButton($s, 'pdf-save', 'Save PDF', 'arrow.down.circle', fn() => App::later(
                    fn() => $s->saveCurrentPdf(),
                )),
            )
                ->padding(self::GAP)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(self::RADIUS)
                ->overlay(
                    RoundedRectangle(cornerRadius: self::RADIUS)
                        ->stroke(Color::primary->opacity(0.08), lineWidth: 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.16), radius: 32, y: 12)
                ->opacity($visible ? 1.0 : 0.0)
                ->allowsHitTesting($visible)
                ->animation(Animation::spring(duration: self::STANDARD_DURATION), value: $visible)
                ->onHover(static function (bool $inside) use ($s): void {
                    $s->pdfControlsHovered = $inside;
                })
                ->onAppear(fn() => $s->pdfControlsDidAppear())
                ->id('pdf-controls-bar'),
        )
            ->padding(Edge::bottom, self::BOTTOM)
            ->frame(maxWidth: INF, maxHeight: INF);
    }
}
