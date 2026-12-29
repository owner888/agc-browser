<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonRole;
use ButtonStyle;
use CGSize;
use Closure;
use Color;
use Edge;
use Font;
use GraphicsContext;
use HorizontalAlignment;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\{App, DownloadStatus};
use MyPHP\UI\Declarative\View;
use TextAlignment;
use UnitPoint;
use Weight;

final class BrowserThemeEditorView
{
    public static function panel(BrowserState $s, bool $dark, Closure $textureView, float $height): ?View
    {
        $draft = $s->themeDraft;
        if ($draft === null) {
            return null;
        }
        $w = 276;
        $h = 300;
        $strength = new \MyPHP\UI\Declarative\Binding(fn() => $draft->intensity, function (float $v) use ($s, $draft) {
            $draft->intensity = $v;
            $s->themePreview = true;
        });
        $controls = [
            ZStack(alignment: Alignment::topLeading)(
                RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.045))->frame(width: $w, height: $h),
                Canvas(static function (GraphicsContext $g, CGSize $s): void {
                    static $dots = null;
                    if ($dots === null) {
                        $dots = new \MyPHP\UI\Path();
                        for ($y = 3.5; $y < 300; $y += 7) {
                            for ($x = 3.5; $x < 276; $x += 7) {
                                $dots->circle($x, $y, 0.75);
                            }
                        }
                    }
                    $g->fill($dots, with: Color::primary->opacity(0.14));
                })
                    ->frame(width: $w, height: $h)
                    ->drawingGroup()
                    ->allowsHitTesting(false),
                ...array_map(
                    function (array $point, int $i) use ($s, $draft, $dark, $w, $h) {
                        $s = $i === 0 ? 40 : 28;
                        return Circle()
                            ->fill(Color::rgb($draft->puck($draft->hues()[$i], $dark)))
                            ->overlay(Circle()->stroke(Color::white, lineWidth: 4))
                            ->frame(width: $s, height: $s)
                            ->shadow(Color::black->opacity(0.25), radius: 4, y: 1)
                            ->padding(Edge::leading, 20 + ($point[0] * ($w - 40)) - ($s / 2))
                            ->padding(Edge::top, 20 + ($point[1] * ($h - 40)) - ($s / 2))
                            ->allowsHitTesting(false)
                            ->id('puck-' . $i);
                    },
                    $draft->points(),
                    array_keys($draft->points()),
                ),
            )
                ->frame(width: $w, height: $h)
                ->cornerRadius(12)
                ->gesture(DragGesture(minimumDistance: 0)
                    ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $s->dragThemePoint($v, $w, $h))
                    ->onEnded(fn() => $s->commitTheme()))
                ->accessibilityLabel('Theme color canvas')
                ->overlay(
                    HStack(spacing: 16)(
                        Button(
                            action: function () use ($s, $draft) {
                                --$draft->colors;
                                $s->commitTheme();
                            },
                            label: Label('Remove Color', systemImage: 'minus'),
                        )
                            ->disabled($draft->colors <= 1)
                            ->labelStyle(LabelStyle::iconOnly)
                            ->help('Remove color'),
                        Button(
                            action: function () use ($s, $draft) {
                                $draft->complementary = !$draft->complementary;
                                $s->commitTheme();
                            },
                            label: Label(
                                $draft->complementary ? 'Complementary colors' : 'Analogous colors',
                                systemImage: $draft->complementary
                                    ? 'circle.righthalf.filled'
                                    : 'circle.lefthalf.filled',
                            ),
                        )
                            ->labelStyle(LabelStyle::iconOnly)
                            ->disabled($draft->colors === 1)
                            ->help($draft->complementary ? 'Complementary colors' : 'Analogous colors'),
                        Button(
                            action: function () use ($s, $draft) {
                                ++$draft->colors;
                                $s->commitTheme();
                            },
                            label: Label('Add Color', systemImage: 'plus'),
                        )
                            ->disabled($draft->colors >= 3)
                            ->labelStyle(LabelStyle::iconOnly)
                            ->help('Add color'),
                    )
                        ->font(Font::system(14, Weight::medium))
                        ->foregroundStyle(Color::secondary)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->padding(Edge::bottom, 8),
                    Alignment::bottom,
                ),
            HStack(spacing: 2)(
                Button(
                    action: fn() => $s->changeThemePresetPage(-1),
                    label: Image(systemName: 'chevron.left')
                        ->font(Font::system(13, Weight::semibold))
                        ->frame(width: 20, height: 20),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->foregroundStyle(Color::secondary)
                    ->disabled($s->themePresetPage === 0)
                    ->accessibilityLabel('Previous presets'),
                HStack(spacing: 4)(Each(range(0, 8))(fn(int $i) => Button(
                    action: fn() => $s->chooseThemePreset($i),
                    label: Circle()
                        ->fill(Color::rgb(\AgcBrowser\BrowserTheme::presets($s->themePresetPage)[$i]))
                        ->overlay(Circle()->stroke(Color::primary->opacity(0.08), lineWidth: 1))
                        ->frame(width: 22, height: 22),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->accessibilityLabel(String(
                        localized: 'Theme preset {n}',
                        n: (string) ($i + 1),
                    ))))->id('presets-' . $s->themePresetPage),
                Button(
                    action: fn() => $s->changeThemePresetPage(1),
                    label: Image(systemName: 'chevron.right')
                        ->font(Font::system(13, Weight::semibold))
                        ->frame(width: 20, height: 20),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->foregroundStyle(Color::secondary)
                    ->disabled($s->themePresetPage === 2)
                    ->accessibilityLabel('Next presets'),
            ),
            HStack(spacing: 12)(
                Slider($strength, title: 'Intensity', onEditingChanged: fn(bool $editing) => !$editing
                    ? $s->commitTheme()
                    : null)->labelsHidden(),
                ZStack()(
                    Circle()->fill(Color::primary->opacity(0.08)),
                    $textureView($draft->texture, 1)->clipShape(Circle()),
                    VStack(spacing: 0)(Capsule()->fill(Color::primary)->frame(width: 3, height: 8), Spacer())
                        ->padding(Edge::top, 8)
                        ->frame(width: 56, height: 56)
                        ->rotationEffect(-135 + (270 * $draft->grain))
                        ->allowsHitTesting(false),
                )
                    ->frame(width: 56, height: 56)
                    ->clipShape(Circle())
                    ->overlay(Circle()->stroke(Color::primary->opacity(0.08), lineWidth: 1)->allowsHitTesting(false))
                    ->onTapGesture(fn() => $s->cycleThemeTexture())
                    ->gesture(DragGesture(minimumDistance: 4)
                        ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $s->dragThemeGrain($v))
                        ->onEnded(fn() => $s->commitTheme()))
                    ->accessibilityLabel('Theme texture')
                    ->accessibilityValue(ucfirst($draft->texture) . ', ' . round($draft->grain * 100) . ' percent')
                    ->help('Click to cycle texture; drag to adjust grain'),
            ),
            HStack(spacing: 6)(
                Text('Appearance')->font(Font::caption)->foregroundStyle(Color::secondary),
                Spacer(),
                ...array_map(
                    fn(string $k, string $lbl) => Button($lbl, action: fn() => $s->setThemeAppearance($k))
                        ->buttonStyle(
                            $draft->appearance === $k ? ButtonStyle::borderedProminent : ButtonStyle::bordered,
                        )
                        ->font(Font::system(11, Weight::medium)),
                    array_keys(\AgcBrowser\BrowserTheme::APPEARANCES),
                    \AgcBrowser\BrowserTheme::APPEARANCES,
                ),
            ),
        ];
        $footer = HStack()(
            Button('Reset', action: fn() => $s->resetTheme()),
            Spacer(),
            Button('Done', action: fn() => $s->closeThemeEditor()),
        );
        // Reuse the same controls and draft. Only the body scrolls in a short window.
        $card = static fn(array $body) => VStack(spacing: 12)(...$body)
            ->padding(12)
            ->frame(width: 300)
            ->background(Color::secondarySystemBackground)
            ->cornerRadius(16)
            ->overlay(
                RoundedRectangle(cornerRadius: 16)
                    ->stroke(Color::primary->opacity(0.08), lineWidth: 1)
                    ->allowsHitTesting(false),
            )
            ->shadow(Color::black->opacity(0.16), radius: 32, y: 12);
        // Canvas, swatches, intensity, appearance and footer, plus spacing and margins.
        $ideal = $h + 22 + 56 + (2 * 44) + (4 * 12) + 24;
        return ViewThatFits(in: \Axis::vertical)(
            VStack(spacing: 0)(
                $card([...$controls, $footer])->padding(Edge::top, 70),
                Spacer(minLength: 0),
            )->frame(idealHeight: $ideal + 80),
            $card([ScrollView()(VStack(spacing: 12)(...$controls)), $footer])->padding(Edge::vertical, 10),
        )->frame(width: 300, height: $height, alignment: Alignment::topLeading);
    }
}
