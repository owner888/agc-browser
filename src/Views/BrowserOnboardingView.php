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

final class BrowserOnboardingView
{
    private static function engines(Closure $button): View
    {
        $ids = array_keys(BrowserPreferences::SEARCH_ENGINES);
        $row = HStack(spacing: 10)(Each($ids)($button));
        if (!\MyPHP\Device::isTouch()) {
            return $row;
        }
        return ViewThatFits(in: \Axis::horizontal)(
            $row,
            VStack(spacing: 8)(Each($ids)($button)),
        );
    }

    public static function render(BrowserState $s, Closure $textureView): View
    {
        $stage = $s->onboardingStage;
        $stages = $s->onboardingStages();
        $primaryText = match ($stage) {
            0 => 'Get Started',
            1 => 'Move your data',
            2 => 'Continue',
            default => 'Start browsing',
        };
        $secondaryText = match ($stage) {
            0 => '',
            1 => 'Skip',
            default => 'Back',
        };
        $browserTile = fn(string $key, string $name, string $symbol) => Button(
            action: fn() => $s->importSource = $key,
            label: VStack(spacing: 6)(
                Image(systemName: $symbol)
                    ->font(Font::system(20, Weight::medium))
                    ->foregroundStyle($s->importSource === $key ? Color::black : Color::white)
                    ->frame(width: 44, height: 44)
                    ->background($s->importSource === $key ? Color::white : Color::white->opacity(0.2))
                    ->cornerRadius(12),
                Text($name)->font(Font::system(11, Weight::medium))->foregroundStyle(Color::white->opacity(0.8)),
            ),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->accessibilityLabel(String(localized: 'Import from {name}', name: $name));
        $stageBody = match ($stage) {
            0 => VStack(spacing: 24)(
                Text('Say Hi to AGC Browser')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                ZStack()(
                    RoundedRectangle(cornerRadius: 28)
                        ->fill(Color::white->opacity(0.95))
                        ->frame(width: 128, height: 128)
                        ->shadow(Color::black->opacity(0.25), radius: 16, y: 6),
                    Image(systemName: 'safari')
                        ->font(Font::system(62, Weight::regular))
                        ->foregroundStyle(Color::rgb(0x13261e)),
                )->frame(width: 128, height: 128),
                (in_array(1, $stages, true)
                    ? Text('Your native PHP & Chromium browser.')
                    : Text(verbatim: 'PHP & WebKit'))
                    ->font(Font::system(14, Weight::semibold))
                    ->foregroundStyle(Color::white),
            ),
            1 => VStack(spacing: 24)(
                Text('Transition to AGC Browser')
                    ->font(Font::system(22, Weight::semibold))
                    ->foregroundStyle(Color::white),
                HStack(spacing: 24)(
                    $browserTile('arc', 'Arc', 'globe'),
                    $browserTile('safari', 'Safari', 'safari'),
                    $browserTile('dia', 'Dia', 'globe'),
                    $browserTile('chrome', 'Chrome', 'globe'),
                ),
            ),
            2 => VStack(spacing: 20)(
                Text('Choose your search engine')
                    ->font(Font::system(22, Weight::semibold))
                    ->foregroundStyle(Color::white),
                $s->importSummary !== ''
                    ? Text(verbatim: $s->importSummary)
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle(Color::white->opacity(0.8))
                    : null,
                self::engines(
                    fn(string $id) => Button(
                        action: fn() => $s->setSearchEngine($id),
                        label: Text(\AgcBrowser\BrowserPreferences::SEARCH_ENGINES[$id]['label'])
                            ->font(Font::system(13, Weight::semibold))
                            ->foregroundStyle($s->searchEngine === $id ? Color::black : Color::white)
                            ->padding(Edge::vertical, 10)
                            ->padding(Edge::horizontal, 16)
                            ->background($s->searchEngine === $id ? Color::white : Color::white->opacity(0.16))
                            ->cornerRadius(10),
                    )->buttonStyle(ButtonStyle::plain),
                ),
            ),
            default => VStack(spacing: 12)(
                Text('All done')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                Text('Welcome onboard')
                    ->font(Font::system(14, Weight::semibold))
                    ->foregroundStyle(Color::white->opacity(0.75)),
                $s->importSummary !== ''
                    ? Text(verbatim: $s->importSummary)
                        ->font(Font::system(12, Weight::medium))
                        ->foregroundStyle(Color::white->opacity(0.65))
                    : null,
            ),
        };
        return ZStack()(
            LinearGradient(
                colors: [Color::rgb(0x6b8f72), Color::rgb(0x23463a), Color::rgb(0x0a1612)],
                startPoint: UnitPoint::topLeading,
                endPoint: UnitPoint::bottomTrailing,
            )->frame(maxWidth: INF, maxHeight: INF),
            $textureView('grain', 0.08),
            VStack(spacing: 0)(
                HStack(spacing: 8)(Each($stages)(fn(int $i) => Circle()
                    ->fill($i === $stage ? Color::white : Color::white->opacity(0.4))
                    ->frame(width: 10, height: 10)))->padding(Edge::top, 6),
                Spacer(),
                $stageBody,
                Spacer(),
                HStack(spacing: 12)(
                    Button(
                        action: fn() => App::later(fn() => App::go($s->advanceOnboarding(...))),
                        label: HStack(spacing: 8)(
                            Text($primaryText)->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::black),
                            Image(systemName: 'return')
                                ->font(Font::system(12, Weight::semibold))
                                ->foregroundStyle(Color::black->opacity(0.8)),
                        )
                            ->padding(Edge::vertical, 12)
                            ->padding(Edge::horizontal, 24)
                            ->background(Color::white)
                            ->cornerRadius(12),
                    )->buttonStyle(ButtonStyle::plain),
                    $secondaryText === '' ? null : Button(action: fn() => App::later(fn() => $stage === 1
                            ? $s->skipOnboardingImport()
                            : $s->backOnboarding()), label: Text($secondaryText)->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::white->opacity(0.8))->padding(12))->buttonStyle(ButtonStyle::plain),
                ),
            )
                ->padding(24)
                ->frame(maxWidth: INF, maxHeight: INF),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onKeyPress(KeyEquivalent::return, function () use ($s) {
                App::later(fn() => App::go($s->advanceOnboarding(...)));
                return KeyPressResult::handled;
            })
            ->alert($s->error, isPresented: $s->showError);
    }
}
