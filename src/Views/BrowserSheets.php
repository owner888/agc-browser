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
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use PickerStyle;
use TextAlignment;
use UnitPoint;
use Weight;

final class BrowserSheets
{
    public static function history(BrowserState $s): View
    {
        $entries = $s->historyEntries();
        return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            HStack()(
                Text('History')->font(Font::title2)->bold(),
                Spacer(),
                $s->isPrivate()
                    ? null
                    : Button('Clear History', action: fn() => App::later(fn() => App::go(
                        $s->confirmClearHistory(...),
                    )))->disabled($entries === []),
            ),
            $s->isPrivate()
                ? ContentUnavailableView(
                    'Private Browsing',
                    systemImage: 'eye.slash',
                    description: 'Browsing history is not recorded in private windows.',
                )
                : VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    TextField('Search history', text: $s->historyQuery, prompt: 'Search history…')->labelsHidden(),
                    $entries === []
                        ? ContentUnavailableView(
                            'No History',
                            systemImage: 'clock',
                            description: 'Visited pages in this profile appear here.',
                        )
                        : ListView($entries, id: 'entryId')(
                            fn(\AgcBrowser\BrowserHistoryRecord $entry) => HStack(spacing: 10)(
                                Button(
                                    action: fn() => App::later(fn() => $s->openHistoryEntry($entry->entryId)),
                                    label: VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                        Text(verbatim: $entry->title)
                                            ->font(Font::system(13, Weight::medium))
                                            ->lineLimit(1),
                                        Text(verbatim: $entry->url)
                                            ->font(Font::system(11, Weight::medium))
                                            ->foregroundStyle(Color::secondary)
                                            ->lineLimit(1),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                                )
                                    ->buttonStyle(ButtonStyle::plain)
                                    ->frame(maxWidth: INF, alignment: Alignment::leading),
                                Button(
                                    action: fn() => App::later(fn() => $s->deleteHistoryEntry($entry->entryId)),
                                    label: Image(systemName: 'xmark')->font(Font::system(12, Weight::medium)),
                                )
                                    ->buttonStyle(ButtonStyle::borderless)
                                    ->accessibilityLabel(String(
                                        localized: 'Delete history: {title}',
                                        title: $entry->title,
                                    ))
                                    ->help('Remove from History'),
                            )->padding(Edge::vertical, 4),
                        ),
                )->frame(maxWidth: INF, maxHeight: INF),
            HStack()(Spacer(), Button('Done', action: fn() => $s->historyVisible = false)),
        )
            ->padding(16)
            ->frame(width: 600, height: 420);
    }
}
