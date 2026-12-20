<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Color;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;

/**
 * The page's loading indicator: a small capsule centred in the inset above the page, which widens as the load of the
 * selected tab goes on and is gone when the load ends. The only loading indication besides the Reload button turning
 * into Stop. Follows Nook v1.7.0's WebsiteLoadingIndicator.
 */
final class BrowserPageLoadingIndicator
{
    /** Widths of the capsule, in points: a load requested and not yet committed, and a committed one. */
    public const STARTED_WIDTH = 150.0, COMMITTED_WIDTH = 300.0;
    private const HEIGHT = 3.0;
    /** How much of the white shows. */
    private const OPACITY = 0.3;
    /** NookDesign.Motion.spring: a snappy spring of 0.3 s. */
    private const SPRING_DURATION = 0.3, SPRING_BOUNCE = 0.15;

    /** @param ?array{loading:bool,loadCommitted:bool} $tab the selected tab; $inset is the height of the inset above the page */
    public static function view(?array $tab, float $inset): View
    {
        $width = self::width($tab);
        return HStack(spacing: 0)(
            Spacer(),
            Capsule()
                ->fill(Color::white->opacity(self::OPACITY))
                ->frame(width: $width, height: self::HEIGHT)
                ->matchedGeometryEffect(id: 'capsule', in: 'page-loading-indicator') // its width is animated as that of a matched view
                ->animation(
                    Animation::spring(duration: self::SPRING_DURATION, bounce: self::SPRING_BOUNCE),
                    value: $width,
                )
                ->id('page-loading-capsule'),
            Spacer(),
        )
            ->frame(maxWidth: INF)
            ->frame(height: $inset)
            ->allowsHitTesting(false)
            ->id('page-loading-indicator');
    }

    /** @param ?array{loading:bool,loadCommitted:bool} $tab */
    public static function width(?array $tab): float
    {
        if ($tab === null || !$tab['loading']) {
            return 0.0;
        }
        return $tab['loadCommitted'] ? self::COMMITTED_WIDTH : self::STARTED_WIDTH;
    }
}
