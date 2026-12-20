<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Closure;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use KeyEquivalent;
use KeyPressResult;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\AnyTransition;
use MyPHP\UI\Declarative\ColorValue;
use MyPHP\UI\Declarative\View;
use Weight;

/** Nook v1.7's DialogView (the scrim and the dialog over the window), with Arc's Quit dialog in it, as the developer chose. */
final class BrowserDialogView
{
    /** Arc's Quit dialog, measured from the developer's screenshot: 449pt wide, 20pt corners, 8pt button corners. */
    private const WIDTH = 449.0, CARD_RADIUS = 20.0, BUTTON_RADIUS = 8.0;

    /** DialogView: the scrim (NookDesign.Surface.scrim), closing the dialog unless it says not to, and the dialog centred. */
    public static function host(BrowserState $s, Color|ColorValue $accent): ?View
    {
        $d = $s->dialog;
        if (!$d->isVisible || $d->activeDialog === null) {
            return null;
        }
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black->opacity(0.4))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(function () use ($d): void {
                    if ($d->closesOnBackdropClick) {
                        $d->closeDialog();
                    }
                })
                ->transition(AnyTransition::opacity())
                ->id('dialog-scrim'),
            HStack()(Spacer(), ($d->activeDialog)($accent)->focused($s->dialogFocused), Spacer())
                ->transition(AnyTransition::asymmetric(AnyTransition::offset(y: 30), AnyTransition::offset(y: -30)))
                ->zIndex(1)
                ->id('dialog'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->animation(Animation::spring(0.3, 0.15), $d->isVisible) // NookDesign.Motion.spring, snappy(duration: 0.3)
            // DialogManager's tab key monitor: Tab only beeps while a dialog is up.
            ->onKeyPress(KeyEquivalent::tab, function (): KeyPressResult {
                \MyPHP\Shell::beep();
                return KeyPressResult::handled;
            });
    }

    /** Arc's Quit dialog, as the developer's screenshot of Arc shows it (the developer's choice over Nook's): the app's
     * icon, "Quit AGC Browser?", and "Quit, and don’t ask again", Cancel with ESC, Quit with a Return keycap. */
    public static function quitDialog(BrowserState $s, Closure $onAlwaysQuit, Closure $onQuit): Closure
    {
        return static function (Color|ColorValue $accent) use ($s, $onAlwaysQuit, $onQuit): View {
            $logo = BrowserAppIcons::previewImage($s->profiles->appIcon());
            return VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                VStack(alignment: HorizontalAlignment::leading, spacing: 22)(
                    ($logo !== null
                        ? Image($logo)->resizable()->scaledToFit()
                        : Image(systemName: 'globe')->font(Font::system(40)))
                        ->frame(width: 50, height: 50),
                    Text('Quit AGC Browser?')->font(Font::system(18, Weight::semibold))->foregroundStyle(Color::white),
                ),
                HStack(spacing: 8)(
                    self::button('Quit, and don’t ask again', null, false, $accent, $onAlwaysQuit),
                    Spacer(minLength: 16),
                    self::button(
                        'Cancel',
                        self::keycap(Text(verbatim: 'ESC')->font(Font::system(12, Weight::bold)), false),
                        false,
                        $accent,
                        fn() => $s->dialog->closeDialog(),
                    ),
                    self::button(
                        'Quit',
                        self::keycap(Image(systemName: 'return')->font(Font::system(13, Weight::semibold)), true),
                        true,
                        $accent,
                        $onQuit,
                    ),
                )->padding(Edge::top, 44),
            )
                ->padding(27)
                ->frame(width: self::WIDTH, alignment: Alignment::leading)
                ->background(self::cardColor($accent))
                ->cornerRadius(self::CARD_RADIUS)
                ->overlay(
                    RoundedRectangle(cornerRadius: self::CARD_RADIUS)
                        ->stroke(Color::white->opacity(0.12), lineWidth: 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.35), radius: 40, y: 16)
                // Cancel takes Escape and Quit Return, window-wide while the dialog shows.
                ->onKeyPress(KeyEquivalent::escape, function () use ($s): KeyPressResult {
                    $s->dialog->closeDialog();
                    return KeyPressResult::handled;
                })
                ->onKeyPress(KeyEquivalent::return, function () use ($onQuit): KeyPressResult {
                    $onQuit();
                    return KeyPressResult::handled;
                });
        };
    }

    /** Arc's dialog buttons: 36pt tall, 8pt corners, the label in 15pt; the others tinted with the Space's accent and edged
     * with it, Quit filled with it, white text on all. */
    private static function button(
        string $text,
        ?View $keycap,
        bool $primary,
        Color|ColorValue $accent,
        Closure $action,
    ): View {
        return Button(
            action: $action,
            label: HStack(spacing: 10)(
                Text($text)->font(Font::system(15, Weight::regular)),
                $keycap,
            )
                ->padding(Edge::horizontal, 12)
                ->frame(height: 36)
                ->background($primary ? $accent : $accent->opacity(0.3))
                ->foregroundStyle(Color::white)
                ->cornerRadius(self::BUTTON_RADIUS)
                ->overlay(
                    RoundedRectangle(cornerRadius: self::BUTTON_RADIUS)
                        ->stroke($primary ? Color::white->opacity(0.15) : $accent->opacity(0.65), lineWidth: 1)
                        ->allowsHitTesting(false),
                ),
        )
            // Nook's DialogButtonStyle: pressed, 0.95 of its size and 0.8 opaque, NookDesign.Motion.quick.
            ->buttonStyle(static fn(\ButtonStyleConfiguration $c): View => $c
                ->label
                ->scaleEffect($c->isPressed ? 0.95 : 1.0)
                ->opacity($c->isPressed ? 0.8 : 1.0)
                ->animation(Animation::easeOut(0.12), value: $c->isPressed));
    }

    /** Arc's keycap in a button: ESC on a light fill; Return's arrow in an outline. */
    private static function keycap(View $face, bool $outlined): View
    {
        $cap = $face
            ->foregroundStyle(Color::white->opacity($outlined ? 1.0 : 0.75))
            ->frame(minWidth: 28, minHeight: 20)
            ->padding(Edge::horizontal, 4);
        return $outlined
            ? $cap->cornerRadius(5)->overlay(
                RoundedRectangle(cornerRadius: 5)
                    ->stroke(Color::white->opacity(0.55), lineWidth: 1.5)
                    ->allowsHitTesting(false),
            )
            : $cap->background(Color::white->opacity(0.15))->cornerRadius(5);
    }

    /** Arc's card: near black, a little of the Space's accent in it. */
    private static function cardColor(Color|ColorValue $accent): ColorValue
    {
        $base = 0x12141F;
        if (!$accent instanceof ColorValue || $accent->system !== null) {
            return Color::rgb(0x161A2E);
        }
        $mix = static fn(int $shift): int => (int) round(
            ((($base >> $shift) & 0xFF) * 0.88) + ((($accent->value >> $shift) & 0xFF) * 0.12),
        );
        return Color::rgb(($mix(16) << 16) | ($mix(8) << 8) | $mix(0));
    }
}
