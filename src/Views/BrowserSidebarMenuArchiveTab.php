<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Closure;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use TextAlignment;
use Weight;

/**
 * Archive page of the Library: the active profile's archived tabs (closed by the user or auto-archived when idle),
 * grouped by day with the latest day first. Clicking an entry reopens the tab.
 *
 * Follows Nook v1.7.0 (d4cc502) SidebarMenuArchiveTab.swift. The search field filters through
 * BrowserState::archiveEntries(), which requires every word to match.
 */
final class BrowserSidebarMenuArchiveTab
{
    public static function body(BrowserState $s, Closure $onRestore): View
    {
        $entries = self::entries($s);
        $rows = $entries === [] ? [self::empty()] : [];
        foreach (self::sections($entries, time()) as $section) {
            $rows[] = BrowserSidebarMenu::sectionTitle($section['title'])->id('library-archive-day-' . $section['day']);
            foreach ($section['entries'] as $entry) {
                $rows[] = self::row($s, $entry, $onRestore);
            }
        }
        return VStack(spacing: 0)(
            BrowserSidebarMenu::searchField($s, 'Search Archive')->padding(8),
            ScrollView()(LazyVStack(spacing: 2)(BrowserSidebarMenu::inset($rows))),
        );
    }

    /** @return list<array{id: string, title: string, host: string, archived: int, icon: mixed}> newest first */
    public static function entries(BrowserState $s): array
    {
        $entries = [];
        foreach ($s->archiveEntries() as $record) {
            $entries[] = [
                'id' => $record->archiveId,
                'title' => $record->title,
                'host' => $record->host(),
                'archived' => $record->archivedAt,
                'icon' => $s->libraryFavicon($record->url),
            ];
        }
        return $entries;
    }

    private static function empty(): View
    {
        return VStack(spacing: 8)(
            Image(systemName: 'archivebox')
                ->font(Font::system(20, Weight::semibold))
                ->foregroundStyle(Color::secondary->opacity(0.5)),
            Text('Tabs you close show up here for 30 days.')
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::secondary)
                ->multilineTextAlignment(TextAlignment::center),
        )
            ->frame(maxWidth: INF)
            ->padding();
    }

    /**
     * ArchiveRowView. Favicon, title above host, and the time of archiving at the trailing edge.
     * @param array{id: string, title: string, host: string, archived: int, icon: mixed} $entry
     */
    private static function row(BrowserState $s, array $entry, Closure $onRestore): View
    {
        $id = 'library-archive-' . $entry['id'];
        $restore = fn() => App::later(function () use ($s, $entry, $onRestore): void {
            $s->restoreArchivedTab($entry['id']);
            $onRestore();
        });
        return HStack(spacing: 8)(
            BrowserSidebarMenu::favicon($entry['icon']),
            VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                Text(verbatim: $entry['title'] === '' ? $entry['host'] : $entry['title'])
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::primary)
                    ->lineLimit(1),
                Text(verbatim: $entry['host'])
                    ->font(Font::system(12, Weight::medium))
                    ->foregroundStyle(Color::secondary)
                    ->lineLimit(1),
            )->frame(maxWidth: INF, alignment: Alignment::leading),
            Text(verbatim: BrowserSidebarMenu::time($entry['archived']))
                ->font(Font::system(12, Weight::medium))
                ->foregroundStyle(Color::secondary->opacity(0.5)),
        )
            ->padding(Edge::horizontal, 8)
            ->padding(Edge::vertical, 6)
            ->background(BrowserSidebarMenu::hoverFill($s->libraryHover === $id, 8))
            ->onTapGesture($restore)
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->contextMenu(
                Button('Restore', action: $restore),
                Button('Remove from Archive', action: fn() => App::later(fn() => $s->removeArchivedTab($entry['id']))),
            )
            ->id($id);
    }

    /**
     * Groups entries by calendar day of archiving, latest day first. The order inside a day is the input order.
     * @param list<array{archived: int}> $entries
     * @return list<array{day: string, title: string, entries: list<array>}>
     */
    public static function sections(array $entries, int $now): array
    {
        $byDay = [];
        foreach ($entries as $entry) {
            $byDay[date('Y-m-d', $entry['archived'])][] = $entry;
        }
        krsort($byDay);
        $sections = [];
        foreach ($byDay as $day => $list) {
            $sections[] = ['day' => $day, 'title' => self::title($day, $now), 'entries' => $list];
        }
        return $sections;
    }

    /** Heading for a day ('Y-m-d'): Today, Yesterday, or weekday with month and day, such as "Sunday, June 14". */
    public static function title(string $day, int $now): string
    {
        if ($day === date('Y-m-d', $now)) {
            return String(localized: 'Today');
        }
        if ($day === date('Y-m-d', strtotime('-1 day', $now))) {
            return String(localized: 'Yesterday');
        }
        return \MyPHP\I18n::formatDate(
            App::locale(),
            new \DateTimeImmutable($day),
            new \MyPHP\DateOptions(skeleton: 'MMMMEEEEd'),
        ); // Friday, December 4; 12月4日星期五
    }
}
