<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;
use UnitPoint;

/**
 * Background of a Space: the gradient of its theme with the theme's grain texture on top, or, when the Space has no
 * theme, a gradient from its accent mixed into the window's background colour down to that colour. Used for the
 * window background and for the Space columns of the Library, the two places where Nook v1.7.0 uses
 * SpaceChromeBackground.
 */
final class BrowserSpaceChrome
{
    /** Accent of a private window, the system gray: SpaceGradient.incognito. */
    private const INCOGNITO_ACCENT = 0x8e8e93;
    /** Tint laid over the chrome of a private window, and how much of it shows: NookDesign.Surface.privateTint. */
    private const PRIVATE_TINT = 0x5c389e, PRIVATE_TINT_OPACITY = 0.38;
    /** NookDesign.Motion.standard: a spring without bounce, in seconds. */
    private const STANDARD_DURATION = 0.22;

    /**
     * WindowBackground. The chrome of the Space a window shows, muted while the window is not the key window. A
     * private window shows no Space's colour: gray stands in for the accent and a violet tint covers the chrome,
     * which sets it apart from an ordinary window. Its colours go over to the new ones as the window shows another
     * Space, becomes or stops being the key window, and as editing of the Space's theme starts or ends; while the
     * theme is edited they follow the edit at once.
     */
    public static function windowBackground(BrowserState $s, ?BrowserTheme $theme, bool $dark): View
    {
        $private = $s->isPrivate();
        $active = $s->window?->isFocused() ?? true;
        return ZStack()(
            self::background(
                $theme,
                $private ? self::INCOGNITO_ACCENT : $theme?->accent() ?? App::theme()->accent,
                $dark,
                $active,
            )
                ->animation(Animation::spring(duration: self::STANDARD_DURATION), value: [
                    $s->spaces->selection,
                    $s->themeDraft === null,
                    $active,
                ]),
            $private
                ? Rectangle()->fill(Color::rgb(self::PRIVATE_TINT, self::PRIVATE_TINT_OPACITY))->id('private-tint')
                : null,
        );
    }

    /**
     * SpaceChromeBackground. $accent, 0xRRGGBB, colours a Space that has no theme. $dark selects the dark or light
     * variant. $active false gives the muted colours of a window that is not the key window.
     */
    public static function background(?BrowserTheme $theme, int $accent, bool $dark, bool $active = true): View
    {
        $several = $theme !== null && $theme->colors > 1;
        return ZStack()(
            LinearGradient(
                colors: array_map(
                    static fn(int $rgb) => Color::rgb($rgb),
                    $theme !== null ? $theme->stops($dark, $active) : self::containerGradient($accent, $dark, $active),
                ),
                startPoint: $several ? UnitPoint::topLeading : UnitPoint::top,
                endPoint: $several ? UnitPoint::bottomTrailing : UnitPoint::bottom,
            ),
            $theme !== null && $theme->grain > 0.001
                ? NoiseTexture($theme->texture, opacity: 0.4 * $theme->grain)->id('chrome-grain')
                : null,
        );
    }

    /**
     * containerGradient: the two stops of a Space without a theme, top then bottom. The bottom is the window's
     * background colour, the same two values the chrome has always ended in. The top is the accent mixed into that
     * colour, which makes up 55% of the mix in the key window and 80% in any other, so an inactive window is paler.
     * @return array{0: int, 1: int}
     */
    public static function containerGradient(int $accent, bool $dark, bool $active = true): array
    {
        $window = $dark ? 0x1f2023 : 0xe5e7eb;
        return [\MyPHP\UI\Theme::mix($accent, $window, $active ? 0.55 : 0.8), $window];
    }
}
