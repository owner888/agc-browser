<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Color;
use Edge;
use Font;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\{AnyTransition, CGSize, GraphicsContext, View};
use MyPHP\UI\Path;
use Weight;

/**
 * The sidebar's Library button, at the bottom bar's leading side: Nook v1.7.0's SidebarBottomBar menuButton, its
 * "View Library" hint beside it on hover as Arc's, and the newest download's ring on its corner (DownloadIndicator).
 */
final class BrowserSidebarLibraryButton
{
    /** NookDesign.SidebarChrome.button and .icon; Spacing.xs between the button and its hint; Spacing.lg, the ring's offset. */
    private const BUTTON = 30.0, ICON = 15.0, HINT_GAP = 4.0, RING_OFFSET = 12.0;

    public static function view(BrowserState $s, bool $desktopDock): View
    {
        $hovered = $s->libraryHover === 'sidebar-library';
        $button = BrowserSidebarMenu::iconButton(
            $s,
            'sidebar-library',
            'Library',
            'archivebox',
            fn() => $s->toggleLibrary(),
            self::BUTTON,
            8.0,
            $desktopDock
                ? BrowserDockGlyphs::library(Color::primary->opacity($hovered ? 0.82 : 0.56))
                : Image(systemName: 'archivebox')->font(Font::system(self::ICON))->foregroundStyle(Color::primary),
        )->controlSize(\ControlSize::regular);
        // Arc's hint beside the button: where it leads.
        $button->overlay(
            ZStack(alignment: Alignment::leading)(
                $hovered
                    ? Text('View Library')
                        ->font(Font::system(13, Weight::semibold))
                        ->foregroundStyle(Color::white)
                        ->padding(Edge::horizontal, 8)
                        ->frame(height: 28)
                        ->background(Color::black->opacity(0.85))
                        ->cornerRadius(8)
                        ->fixedSize()
                        ->offset(x: self::BUTTON + self::HINT_GAP)
                        ->allowsHitTesting(false)
                        ->transition(AnyTransition::opacity())
                        ->id('sidebar-library-hint')
                    : null,
            )
                ->frame(width: self::BUTTON, height: self::BUTTON, alignment: Alignment::leading),
            Alignment::leading,
        )->animation(Animation::easeOut(0.12), value: $hovered);
        $progress = self::downloadProgress($s->downloads);
        if ($progress !== null) {
            $button->overlay(
                self::ring($progress)
                    ->offset(x: self::RING_OFFSET, y: -self::RING_OFFSET)
                    ->allowsHitTesting(false)
                    ->id('sidebar-download-ring'),
            );
        }
        return $button;
    }

    /** The newest active download's progress, 0 to 1 (0 while its size is unknown); null when none is active. */
    public static function downloadProgress(DownloadStore $downloads): ?float
    {
        $newest = null;
        foreach ($downloads->items as $row) {
            if ($row['status']->active() && ($newest === null || $row['started'] > $newest['started'])) {
                $newest = $row;
            }
        }
        if ($newest === null) {
            return null;
        }
        return $newest['total'] > 0 ? max(0.0, min(1.0, $newest['received'] / $newest['total'])) : 0.0;
    }

    /** NookDesign.Motion.standard for the ring: a smooth 0.22 s. Nook's CircularProgressView: a 20 pt arrow in a faint 4 pt ring, the part done drawn over it 3 pt wide from the top. */
    private static function ring(float $progress): View
    {
        return ZStack()(
            Image(systemName: 'arrow.down')
                ->font(Font::system(11, Weight::medium))
                ->foregroundStyle(Color::primary)
                ->frame(width: 20, height: 20),
            Circle()->stroke(Color::secondary->opacity(0.4), lineWidth: 4)->frame(width: 20, height: 20),
            Canvas(static function (GraphicsContext $c, CGSize $size) use ($progress): void {
                $r = min($size->width, $size->height) / 2;
                $c->stroke(
                    new Path()
                        ->circle($r, $r, $r)
                        ->trim(0, $progress),
                    Color::primary,
                    lineWidth: 3,
                );
            })
                ->rotationEffect(-90)
                ->frame(width: 20, height: 20)
                ->animation(Animation::spring(duration: 0.22), value: $progress),
        );
    }
}
