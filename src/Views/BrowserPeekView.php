<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Color;
use Edge;
use Font;
use GeometryProxy;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\{App, Point};
use MyPHP\UI\Declarative\View;
use TimelineViewContext;
use Weight;

/** A second webpage over the detail column, not a dialog over the window. */
final class BrowserPeekView
{
    private const float BUTTON_SIZE = 32.0;
    private const float BUTTON_GAP = 12.0;
    private const float VERTICAL_INSET = 12.0;
    private const float WIDTH_DURATION = 0.205;
    private const float HEIGHT_DELAY = 0.012;
    private const float HEIGHT_DURATION = 0.210;
    private const float OPEN_DURATION = self::HEIGHT_DELAY + self::HEIGHT_DURATION;

    public static function view(BrowserState $s, float $pageInset): View
    {
        return GeometryReader(static function (GeometryProxy $g) use ($s, $pageInset): View {
            [$width, $height] = $g->size;
            $opening = $s->peek['opening'] ?? null;
            if ($opening === null || App::reduceMotion()) {
                return self::content($s, $width, $height, $pageInset);
            }
            // Only the plate moves. The CEF document loads in parallel but
            // attaches at the resting frame, not at a new viewport per tick.
            $generation = $s->peek['generation'];
            return TimelineView()(static fn(TimelineViewContext $frame): View => self::content(
                $s,
                $width,
                $height,
                $pageInset,
                $opening === 0 ? 0.0 : max(0.0, ($frame->nanoseconds - $opening) / 1e9),
            ))
                ->id('peek-opening-' . $generation)
                ->onAppear(fn() => $s->beginPeekOpening($generation, self::OPEN_DURATION));
        });
    }

    /** @return array{float,float,float,float,float,float,float} left, top, width, height, scrim, rail alpha, rail scale */
    private static function pose(float $width, float $height, float $pageInset, ?Point $origin, ?float $elapsed): array
    {
        $pageWidth = max(0.0, $width - (2 * $pageInset));
        $railWidth = self::BUTTON_GAP + self::BUTTON_SIZE;
        // Keep the page centered independently of the controls. The narrow
        // detail still leaves room for the trailing rail.
        $cardWidth = max(0.0, min(0.82 * $pageWidth, $pageWidth - (2 * ($railWidth + 4))));
        $cardHeight = max(0.0, $height - (2 * self::VERTICAL_INSET));
        if ($elapsed === null || $elapsed >= self::OPEN_DURATION) {
            return [($width - $cardWidth) / 2, self::VERTICAL_INSET, $cardWidth, $cardHeight, 0.52, 1.0, 1.0];
        }
        $ease = static fn(float $t): float => 1 - pow(1 - min(1.0, max(0.0, $t)), 3);
        $progress = $ease($elapsed / self::WIDTH_DURATION);
        $vertical = $ease(($elapsed - self::HEIGHT_DELAY) / self::HEIGHT_DURATION);
        $startWidth = min($cardWidth, 56.0);
        $startHeight = min($cardHeight, 28.0);
        $w = $startWidth + (($cardWidth - $startWidth) * $progress);
        $h = $startHeight + (($cardHeight - $startHeight) * $vertical);
        $startX = $origin === null ? $width / 2 : $width - $origin->x;
        $startY = $origin?->y ?? ($height / 2);
        $x = $startX + ((($width / 2) - $startX) * $progress);
        $y = $startY + ((($height / 2) - $startY) * $progress);
        return [
            max(0.0, min($width - $w, $x - ($w / 2))),
            max(0.0, min($height - $h, $y - ($h / 2))),
            $w,
            $h,
            0.52 * $progress,
            $ease(($elapsed - 0.065) / 0.065),
            $cardWidth > 0 ? $w / $cardWidth : 1.0,
        ];
    }

    private static function content(
        BrowserState $s,
        float $width,
        float $height,
        float $pageInset,
        ?float $elapsed = null,
    ): View {
        [$x, $y, $w, $h, $scrim, $railAlpha, $railScale] = self::pose(
            $width,
            $height,
            $pageInset,
            $s->peek['origin'] ?? null,
            $elapsed,
        );
        $web = $elapsed === null ? $s->peek['view'] ?? null : null;
        $body = match (true) {
            $web !== null => WebView($web)->id('peek-web'),
            $elapsed === null => ZStack()(ProgressView()),
            default => Rectangle()->fill(Color::systemBackground),
        };
        $railSize = self::BUTTON_SIZE * $railScale;
        $railX = max(0.0, min($width - $railSize, $x + $w + (self::BUTTON_GAP * $railScale)));
        return ZStack(alignment: Alignment::topLeading)(
            Rectangle()
                ->fill(Color::black->opacity($scrim))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->cornerRadius(14)
                ->padding($pageInset)
                ->onTapGesture(fn() => $s->dismissPeek())
                ->id('peek-dismiss'),
            VStack(spacing: 0)(
                $body
                    ->frame(width: $w, height: $h)
                    ->background(Color::systemBackground)
                    ->cornerRadius(8)
                    ->shadow(Color::black->opacity(0.45), radius: 14, y: 3)
                    ->id('peek-overlay'),
            )
                ->padding(Edge::top, $y)
                ->padding(Edge::leading, $x),
            $railAlpha === 0.0
                ? null
                : VStack(spacing: 8 * $railScale)(
                    self::button('Close Peek', 'xmark', $s->dismissPeek(...), $railScale),
                    self::button(
                        'Expand to Tab',
                        'arrow.up.left.and.arrow.down.right',
                        $s->expandPeekToTab(...),
                        $railScale,
                    ),
                    !$s->isSplit() && $s->tabs->selection !== ''
                        ? self::button('Open in Split', 'rectangle.split.2x1', $s->expandPeekToSplit(...), $railScale)
                        : null,
                )
                    ->opacity($railAlpha)
                    ->allowsHitTesting($railAlpha >= 0.9)
                    ->padding(Edge::top, $y + (8 * $railScale))
                    ->padding(Edge::leading, $railX)
                    ->id('peek-controls'),
        )
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->dismissPeek();
                return KeyPressResult::handled;
            });
    }

    private static function button(string $title, string $icon, \Closure $action, float $scale): View
    {
        $size = self::BUTTON_SIZE * $scale;
        return Button(action: fn() => App::later($action), label: Label($title, systemImage: $icon))
            ->labelStyle(LabelStyle::iconOnly)
            ->buttonStyle(ButtonStyle::plain)
            ->font(Font::system(14 * $scale, Weight::medium))
            ->foregroundStyle(Color::white)
            ->frame(width: $size, height: $size)
            ->background(Circle()->fill(Color::rgb(0x0c1025)))
            ->help($title)
            ->accessibilityLabel($title);
    }
}
