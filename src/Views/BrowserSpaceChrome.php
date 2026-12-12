<?php
declare(strict_types=1);

namespace AgcBrowser;

use Color;
use MyPHP\UI\Declarative\View;
use UnitPoint;

/**
 * Background of a Space: the gradient of its theme with the theme's grain texture on top, or a neutral gradient
 * when the Space has no theme. Used for the window background and for the Space columns of the Library, the two
 * places where Nook v1.7.0 uses SpaceChromeBackground.
 */
final class BrowserSpaceChrome
{
    /** $dark selects the dark or light variant. $active false gives the muted colours of a window that is not the key window. */
    public static function background(?BrowserTheme $theme, bool $dark, bool $active = true): View
    {
        $neutral = $dark ? [Color::rgb(0x28292c), Color::rgb(0x1f2023)] : [Color::rgb(0xeeeff2), Color::rgb(0xe5e7eb)];
        $several = $theme !== null && $theme->colors > 1;
        return ZStack()(
            LinearGradient(
                colors: $theme !== null ? array_map(static fn(int $rgb) => Color::rgb($rgb), $theme->stops($dark, $active)) : $neutral,
                startPoint: $several ? UnitPoint::topLeading : UnitPoint::top,
                endPoint: $several ? UnitPoint::bottomTrailing : UnitPoint::bottom,
            ),
            $theme !== null && $theme->grain > 0.001 ? NoiseTexture($theme->texture, opacity: 0.4 * $theme->grain)->id('chrome-grain') : null,
        );
    }
}
