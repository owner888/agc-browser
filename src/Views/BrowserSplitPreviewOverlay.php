<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Color;
use Font;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\AnyTransition;
use MyPHP\UI\Declarative\ColorValue;
use MyPHP\UI\Declarative\StrokeStyle;
use MyPHP\UI\Declarative\View;
use Weight;

/**
 * The two cards over the page while a tab is dragged there from the sidebar: dropped on one, the tab takes that half of
 * a split (or replaces that pane of the split). The card under the pointer turns the accent and is drawn toward it.
 *
 * Follows Nook's SplitPreviewOverlay and MagneticCardView (WebsiteView.swift), SplitCardView.swift and
 * SplitDropCaptureView.swift.
 */
final class BrowserSplitPreviewOverlay
{
    /** Each card 20pt in from its side of the page, centered up and down. */
    private const PADDING = 20.0;
    /** The card as drawn: 237 × 394, with 8pt round it. */
    private const CARD_W = 237.0, CARD_H = 394.0, CARD_INSET = 8.0;
    /** The frame the magnet measures from (MagneticCardView's cardFrame), and how far past it the pull reaches. */
    private const MAGNET_W = 315.0, MAGNET_H = 522.0, MAGNET_MARGIN = 50.0, MAGNET_PULL = 0.45;
    private const RADIUS = 12.0; // NookDesign.Radius.lg

    /**
     * Where the pointer at ($px, $py) is for the cards over the page $area (x, y, width, height): the side whose card a
     * drop there takes (SplitDropCaptureView.sideForDragInCard: inside the 237 × 394 card), the side whose magnet holds
     * it, and each card's pull toward it (45% of its way from the magnet's middle).
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $area
     * @return array{drop: ?string, magnet: ?string, pull: array{left: array{0: float, 1: float}, right: array{0: float, 1: float}}}
     */
    public static function locate(array $area, float $px, float $py): array
    {
        [$ax, $ay, $aw, $ah] = $area;
        $drop = null;
        $magnet = null;
        $pull = ['left' => [0.0, 0.0], 'right' => [0.0, 0.0]];
        foreach (['left', 'right'] as $side) {
            $cx = $side === 'left' ? $ax + self::PADDING : $ax + $aw - self::PADDING - self::CARD_W;
            $cy = $ay + (($ah - self::CARD_H) / 2);
            if ($px >= $cx && $px <= ($cx + self::CARD_W) && $py >= $cy && $py <= ($cy + self::CARD_H)) {
                $drop = $side;
            }
            $mx = $side === 'left' ? $ax + self::PADDING : $ax + $aw - self::PADDING - self::MAGNET_W;
            $my = $ay + (($ah - self::MAGNET_H) / 2);
            if (
                $px >= ($mx - self::MAGNET_MARGIN)
                && $px <= ($mx + self::MAGNET_W + self::MAGNET_MARGIN)
                && $py >= ($my - self::MAGNET_MARGIN)
                && $py <= ($my + self::MAGNET_H + self::MAGNET_MARGIN)
            ) {
                $magnet = $side;
                $pull[$side] = [
                    ($px - ($mx + (self::MAGNET_W / 2))) * self::MAGNET_PULL,
                    ($py - ($my + (self::MAGNET_H / 2))) * self::MAGNET_PULL,
                ];
            }
        }
        return ['drop' => $drop, 'magnet' => $magnet, 'pull' => $pull];
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $area the page, in the window */
    public static function view(BrowserState $s, array $area, Color|ColorValue $accent): View
    {
        [$ax, $ay, $aw, $ah] = $area;
        $outerW = self::CARD_W + (2 * self::CARD_INSET);
        $outerH = self::CARD_H + (2 * self::CARD_INSET);
        $card = function (string $side, float $x, float $y) use ($s, $accent): View {
            $hovered = $s->splitPreviewSide === $side;
            $color = $hovered ? $accent : Color::white;
            $text = $s->isSplit()
                ? (
                    $side === 'left'
                        ? String(localized: 'Replace left split')
                        : String(localized: 'Replace right split')
                )
                : ($side === 'left' ? String(localized: 'Add left split') : String(localized: 'Add right split'));
            [$dx, $dy] = $s->splitMagnet[$side];
            $shape = RoundedRectangle(cornerRadius: self::RADIUS);
            return ZStack()(
                VStack(spacing: 12)(
                    Image(systemName: $side === 'left' ? 'rectangle.lefthalf.filled' : 'rectangle.righthalf.filled')
                        ->font(Font::system(17, Weight::semibold))
                        ->foregroundStyle($color),
                    Text(verbatim: $text)
                        ->font(Font::system(12, Weight::medium))
                        ->lineLimit(1)
                        ->multilineTextAlignment(\TextAlignment::center)
                        ->foregroundStyle($color)
                        ->frame(maxWidth: INF),
                )->opacity(0.6),
                RoundedRectangle(cornerRadius: self::RADIUS)
                    ->stroke($color, style: new StrokeStyle(lineWidth: 2, dash: [7, 10]))
                    ->opacity(0.3),
            )
                ->frame(width: self::CARD_W, height: self::CARD_H)
                ->padding(self::CARD_INSET)
                ->background($color->opacity(0.1))
                // NookDesign's nookFloatingSurface: a raised card, its hairline, the floating shadow.
                ->clipShape($shape)
                ->background(RoundedRectangle(cornerRadius: self::RADIUS)->fill(Color::controlBackgroundColor))
                ->overlay(RoundedRectangle(cornerRadius: self::RADIUS)->stroke(Color::primary->opacity(0.08), 1))
                ->shadow(Color::black->opacity(0.16), radius: 32, y: 12)
                ->animation(Animation::spring(0.22), value: $hovered) // NookDesign.Motion.standard
                ->offset(x: $x + $dx, y: $y + $dy)
                ->animation(Animation::spring(0.3, 0.15), value: [$dx, $dy]) // drawn toward the pointer: NookDesign.Motion.spring
                ->transition(AnyTransition::asymmetric(
                    AnyTransition::scale(0.7),
                    AnyTransition::scale(0.5)->combined(AnyTransition::opacity()),
                ))
                ->id('split-preview-' . $side);
        };
        return ZStack(alignment: Alignment::topLeading)(
            $card('left', $ax + self::PADDING, $ay + (($ah - $outerH) / 2)),
            $card('right', $ax + $aw - self::PADDING - $outerW, $ay + (($ah - $outerH) / 2)),
        )->allowsHitTesting(false)->id('split-preview');
    }
}
