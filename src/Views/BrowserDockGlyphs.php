<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Font;
use MyPHP\UI\Declarative\{ColorValue, GraphicsContext, View};
use MyPHP\UI\Path;
use Weight;

/** Small, independent product glyphs. Their drawing sizes do not set the hit targets. */
final class BrowserDockGlyphs
{
    public static function library(ColorValue $ink): View
    {
        return Canvas(static function (GraphicsContext $c) use ($ink): void {
            static $box, $star, $dot, $chip;
            // An open box with a transparent slot, so it works over every Space theme.
            $box ??= new Path()
                ->moveTo(3.55, 8.3)
                ->quadTo(3.05, 8.3, 3.05, 8.9)
                ->lineTo(3.05, 14.4)
                ->quadTo(3.05, 16.65, 5.35, 16.65)
                ->lineTo(12, 16.65)
                ->quadTo(14.5, 16.65, 14.5, 14.4)
                ->lineTo(14.5, 8.9)
                ->quadTo(14.5, 8.3, 14, 8.3)
                ->close()
                ->moveTo(7.3, 9.5)
                ->lineTo(9.7, 9.5)
                ->quadTo(10.5, 9.5, 10.5, 10.45)
                ->quadTo(10.5, 11.4, 9.7, 11.4)
                ->lineTo(7.3, 11.4)
                ->quadTo(6.5, 11.4, 6.5, 10.45)
                ->quadTo(6.5, 9.5, 7.3, 9.5)
                ->close();
            $star ??= new Path()
                ->moveTo(2.8, 6.8)
                ->quadTo(2.0, 6.8, 2.8, 5.7)
                ->lineTo(3.9, 5.25)
                ->lineTo(4.65, 2.65)
                ->quadTo(5.2, 1.5, 5.9, 2.65)
                ->lineTo(7, 4.4)
                ->lineTo(9.15, 4.6)
                ->quadTo(10, 4.7, 9.45, 5.45)
                ->lineTo(8.4, 6.8)
                ->close();
            $dot ??= new Path()->circle(10.35, 1.85, 0.95);
            $chip ??= new Path()
                ->moveTo(11.2, 5.9)
                ->lineTo(12.2, 3.7)
                ->quadTo(12.6, 2.8, 13.2, 3.5)
                ->lineTo(14.7, 5.3)
                ->quadTo(15.25, 6.1, 14.4, 6.35)
                ->lineTo(11.8, 6.8)
                ->quadTo(10.8, 6.9, 11.2, 5.9)
                ->close();
            $c->fill($box, $ink);
            $c->fill($star, $ink);
            $c->fill($dot, $ink);
            $c->fill($chip, $ink);
        })->frame(width: 17, height: 18);
    }

    public static function plus(ColorValue $ink): View
    {
        return ZStack()(
            Capsule()->fill($ink)->frame(width: 13, height: 1.55),
            Capsule()->fill($ink)->frame(width: 1.55, height: 13),
        )->frame(width: 13, height: 13);
    }

    public static function space(
        string $symbol,
        float $size,
        Color|ColorValue $ink,
        Weight $weight = Weight::regular,
    ): View {
        if ($symbol !== BrowserSpaces::SATURN_ICON) {
            return Image(systemName: $symbol)->font(Font::system($size, $weight))->foregroundStyle($ink);
        }
        $planet = Canvas(static function (GraphicsContext $c) use ($ink): void {
            static $disk, $arc;
            // Break the lower limb where the front of the ring crosses it.
            $disk ??= new Path()
                ->moveTo(3.5, 8.9)
                ->quadTo(2.45, 3.3, 8, 3.3)
                ->quadTo(13.55, 3.3, 12.5, 8.9)
                ->quadTo(8, 10.0, 3.5, 8.9)
                ->close()
                ->moveTo(5.1, 11.3)
                ->quadTo(8, 12.2, 10.9, 11.3)
                ->quadTo(8, 14.8, 5.1, 11.3)
                ->close();
            $arc ??= new Path()
                ->cap(Path::CAP_ROUND)
                ->moveTo(2.65, 6.7)
                ->cubeTo(-1.6, 8.8, 2.8, 11, 8, 10.9)
                ->cubeTo(13.2, 11, 17.6, 8.8, 13.35, 6.7);
            $c->fill($disk, $ink);
            $c->stroke($arc, $ink, lineWidth: 1.25);
        })
            ->frame(width: 16, height: 16)
            ->rotationEffect(26)
            ->scaleEffect($size / 16);
        return ZStack()($planet)->frame(width: $size, height: $size);
    }
}
