<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Color;
use DateTimeImmutable;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;
use TextAlignment;
use Weight;

/**
 * History page of the Library: a search field and a Filters button above the visited pages, grouped under
 * relative-date headings with the most recent first.
 *
 * Follows Nook v1.7.0 (d4cc502) SidebarMenuHistoryTab.swift. A non-empty search covers the active profile's whole
 * history. An empty one lists the time range chosen in the filters. Entries load 50 at a time; reaching the last
 * row of the list loads the next 50.
 */
final class BrowserSidebarMenuHistoryTab
{
    /** TimeRange: the number of days each filter covers. Null means no limit. */
    public const RANGES = ['today' => 1, 'week' => 7, 'month' => 30, 'all' => null];
    /** pageSize: entries added per load. */
    public const PAGE = 50;

    public static function body(BrowserState $s): View
    {
        // Nook's nookScrollHeader below macOS 26: a plain VStack with the header fixed above the scroll view.
        return VStack(spacing: 0)(
            self::header($s)->padding(8),
            ScrollView()(LazyVStack(spacing: 2)(BrowserSidebarMenu::inset(self::list($s)))),
        )->onChange(of: $s->libraryQuery, action: fn() => $s->libraryHistoryShown = self::PAGE);
    }

    private static function header(BrowserState $s): View
    {
        $recent = $s->recentWebKitTabs();
        $shown = $s->libraryFiltersShown;
        $lit = $shown || $s->libraryHover === 'library-filters';
        return VStack(spacing: 8)(
            HStack(spacing: 4)(
                BrowserSidebarMenu::searchField($s, 'Search history...'),
                Button(
                    action: fn() => $s->libraryFiltersShown = !$shown,
                    label: HStack(spacing: 4)(
                        Image(
                            systemName: $shown
                                ? 'line.horizontal.3.decrease.circle.fill'
                                : 'line.horizontal.3.decrease.circle',
                        )
                            ->font(Font::system(15, Weight::semibold)),
                        Text('Filters')->font(Font::system(13, Weight::medium)),
                    )
                        ->foregroundStyle($lit ? Color::primary : Color::secondary)
                        ->padding(Edge::horizontal, 12)
                        ->frame(height: 36)
                        ->background(BrowserSidebarMenu::fill($lit, 8, Animation::easeOut(0.12))),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->onHover(BrowserSidebarMenu::hovers($s, 'library-filters'))
                    ->id('library-filters'),
            ),
            $shown ? self::filters($s) : null,
            $recent === []
                ? null
                : Menu('Reopen Closed Tab', systemImage: 'arrow.uturn.backward')(
                    ...array_map(static fn(array $tab) => Button(
                        $tab['title'] . ' — ' . parse_url($tab['url'], PHP_URL_HOST),
                        action: fn() => App::later(fn() => $s->reopenWebKitTab($tab['key'])),
                    ), $recent),
                )
                    ->accessibilityLabel('Reopen Closed Tab')
                    ->disabled(!$s->canOpenTab()),
            $s->profiles->webKitWorkspace && !$s->isPrivate()
                ? Button(
                    $s->profiles->savesVisits() ? 'Stop saving and clear all history' : 'Save new visits on this iPad',
                    systemImage: $s->profiles->savesVisits() ? 'clock.badge.xmark' : 'clock',
                    action: fn() => App::later(fn() => App::go(fn() => $s->confirmVisitStorage(
                        !$s->profiles->savesVisits(),
                    ))),
                )
                : null,
            $s->profiles->webKitWorkspace && !$s->isPrivate()
                ? Button('Clear History', systemImage: 'trash', action: fn() => App::later(fn() => App::go(
                    $s->confirmClearHistory(...),
                )))->disabled($s->history->items === [] && $recent === [])
                : null,
        );
    }

    /** FiltersSelectView and FiltersSelectButton: a caption and four range chips, three on the first line and one on the second. The picked chip has the selection background. */
    private static function filters(BrowserState $s): View
    {
        $chip = fn(string $range, string $text) => self::chip($s, $range, $text);
        return VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
            Text('When was the tab closed?')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary),
            VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                HStack(spacing: 6)($chip('all', 'All time'), $chip('today', 'Today'), $chip('week', 'This week')),
                $chip('month', 'This month'),
            ),
        )->frame(maxWidth: INF, alignment: Alignment::leading);
    }

    private static function chip(BrowserState $s, string $range, string $text): View
    {
        $isActive = $s->libraryRange === $range;
        $id = 'library-range-' . $range;
        $isHovering = $s->libraryHover === $id;
        return Button(
            action: function () use ($s, $range): void {
                $s->libraryRange = $range;
                $s->libraryHistoryShown = self::PAGE;
            },
            label: Text($text)
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle($isActive || $isHovering ? Color::primary : Color::secondary)
                ->lineLimit(1)
                ->padding(Edge::horizontal, 12)
                ->frame(height: 28)
                ->background(BrowserSidebarMenu::hoverFill(!$isActive && $isHovering, 8))
                ->background(BrowserSidebarMenu::rowSelection($isActive)),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->id($id);
    }

    /**
     * Loads the entries to list and reports whether the store has more beyond them.
     * @return array{0: list<array{id: string, title: string, host: string, visited: int, icon: mixed}>, 1: bool}
     */
    public static function entries(BrowserState $s): array
    {
        if ($s->isPrivate()) {
            return [[], false];
        }
        $query = trim($s->libraryQuery);
        $days = self::RANGES[$s->libraryRange];
        $since = $query !== '' || $days === null ? 0 : (time() - ($days * 86400)) * 1000;
        // Ask for one extra record: getting it back means another page exists.
        $records = $s->history->search($s->activeProfile(), $query, $s->libraryHistoryShown + 1, $since);
        $entries = [];
        foreach (array_slice($records, 0, $s->libraryHistoryShown) as $record) {
            $entries[] = [
                'id' => $record->entryId,
                'title' => $record->title,
                'host' => (string) (parse_url($record->url, PHP_URL_HOST) ?? ''),
                'visited' => intdiv($record->lastVisited, 1000),
                'icon' => $s->libraryFavicon($record->url),
            ];
        }
        return [$entries, count($records) > $s->libraryHistoryShown];
    }

    /** Builds the list: the empty state, or headings with their entries, then the loading row when more can be fetched. @return list<View> */
    private static function list(BrowserState $s): array
    {
        // Keep the last page of derived data, never row views or closures.
        // The time-range cutoff advances even if no new visit arrives.
        static $pages;
        $pages ??= new \WeakMap();
        $now = time();
        $week = App::region()->firstWeekday;
        $key = [
            $s->history->revision,
            $s->activeProfile(),
            $s->libraryQuery,
            $s->libraryRange,
            $s->libraryHistoryShown,
            $now,
            $week,
            App::locale(),
            date_default_timezone_get(),
        ];
        if ($s->profiles->webKitWorkspace && ($pages[$s][0] ?? null) === $key) {
            [, $sections, $more] = $pages[$s];
        } else {
            [$entries, $more] = self::entries($s);
            $sections = self::sections($entries, $now, $week);
            if ($s->profiles->webKitWorkspace) {
                $pages[$s] = [$key, $sections, $more];
            }
        }
        if ($sections === []) {
            $searching = trim($s->libraryQuery) !== '';
            // Not in Nook: a private window keeps no history and says so here.
            [$title, $detail] = match (true) {
                $s->isPrivate() => ['History Off in Private', 'Private windows do not record browsing history.'],
                $searching => ['No results found', null],
                default => ['No history yet', 'Visit some websites to see your history here'],
            };
            return [VStack(spacing: 8)(
                Image(systemName: 'clock')
                    ->font(Font::system(20, Weight::semibold))
                    ->foregroundStyle(Color::secondary->opacity(0.5)),
                Text($title)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary),
                $detail === null
                    ? null
                    : Text($detail)
                        ->font(Font::system(12, Weight::medium))
                        ->foregroundStyle(Color::secondary->opacity(0.5))
                        ->multilineTextAlignment(TextAlignment::center),
            )
                ->frame(maxWidth: INF)
                ->padding()
                ->id('library-history-empty')];
        }
        $rows = [];
        foreach ($sections as $section) {
            $rows[] = BrowserSidebarMenu::sectionTitle($section['title'])->id(
                'library-history-section-' . $section['title'],
            );
            foreach ($section['entries'] as $entry) {
                $rows[] = self::row($s, $entry);
            }
        }
        // onAppear on this row triggers the next load. Its id contains the entry count, so after each load it is a
        // new row and fires again if it is still visible.
        if ($more) {
            $rows[] = HStack(spacing: 8)(
                ProgressView(),
                Text('Loading more...')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary),
            )
                ->frame(maxWidth: INF)
                ->padding(Edge::vertical, 8)
                ->onAppear(fn() => $s->libraryHistoryShown += self::PAGE)
                ->id('library-history-more-' . $s->libraryHistoryShown);
        }
        return $rows;
    }

    /**
     * HistoryRowView. Favicon, title above host, and on hover a delete button and an open-in-new-tab button.
     * Clicking the row loads the page in the current tab; the Library stays open, as in Nook.
     * @param array{id: string, title: string, host: string, visited: int, icon: mixed} $entry
     */
    private static function row(BrowserState $s, array $entry): View
    {
        $id = 'library-history-' . $entry['id'];
        $isHovered = $s->libraryHover === $id || str_starts_with($s->libraryHover, $id . '-');
        $open = fn() => App::later(fn() => $s->openHistoryEntry($entry['id'], inCurrentTab: true));
        $openInNewTab = fn() => App::later(fn() => $s->openHistoryEntry($entry['id']));
        $remove = fn() => App::later(fn() => $s->deleteHistoryEntry($entry['id']));
        $label = HStack(spacing: 8)(
            BrowserSidebarMenu::favicon($entry['icon']),
            VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                Text(verbatim: $entry['title'])
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::primary)
                    ->lineLimit(1),
                Text(verbatim: $entry['host'])
                    ->font(Font::system(12, Weight::medium))
                    ->foregroundStyle(Color::secondary)
                    ->lineLimit(1),
            )->frame(maxWidth: INF, alignment: Alignment::leading),
        );
        $commands = [
            Button('Open', action: $open),
            Button('Open in New Tab', action: $openInNewTab),
            Divider(),
            Button('Remove from History', action: $remove),
        ];
        if ($s->profiles->webKitWorkspace) {
            // Keep navigation and secondary actions on independent touch targets.
            return HStack(spacing: 0)(
                Button(action: $open, label: $label)
                    ->buttonStyle(ButtonStyle::plain)
                    ->frame(maxWidth: INF, minHeight: 44)
                    ->accessibilityLabel(Text(verbatim: $entry['title'])),
                Menu('Actions', systemImage: 'ellipsis')(...$commands)
                    ->labelStyle(\LabelStyle::iconOnly)
                    ->accessibilityLabel('Actions')
                    ->frame(width: 44, height: 44),
            )->padding(Edge::horizontal, 8)->id($id);
        }
        return HStack(spacing: 8)(
            $label,
            $isHovered
                ? HStack(spacing: 0)(
                    BrowserSidebarMenu::iconButton(
                        $s,
                        $id . '-remove',
                        'Remove from history',
                        'trash',
                        $remove,
                        symbol: Image(systemName: 'trash')
                            ->font(Font::system(11, Weight::medium))
                            ->foregroundStyle(Color::primary),
                    ),
                    BrowserSidebarMenu::iconButton(
                        $s,
                        $id . '-new-tab',
                        'Open in a new tab',
                        'arrow.uturn.backward',
                        $openInNewTab,
                        symbol: Image(systemName: 'arrow.uturn.backward')
                            ->font(Font::system(11, Weight::medium))
                            ->foregroundStyle(Color::primary),
                    ),
                ) : null,
        )
            ->padding(Edge::horizontal, 8)
            ->padding(Edge::vertical, 6)
            ->background(BrowserSidebarMenu::hoverFill($isHovered, 8))
            ->onTapGesture($open)
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->contextMenu(...$commands)
            ->id($id);
    }

    /**
     * Groups entries by their sectionTitle(). Entries are sorted newest first within a section, and sections by
     * their newest entry, so the headings read from recent to old.
     * @param list<array{visited: int}> $entries
     * @return list<array{title: string, entries: list<array>}>
     */
    public static function sections(array $entries, int $now, int $firstWeekday): array
    {
        $grouped = [];
        foreach ($entries as $entry) {
            $grouped[self::sectionTitle($entry['visited'], $now, $firstWeekday)][] = $entry;
        }
        $sections = [];
        foreach ($grouped as $title => $list) {
            usort($list, static fn(array $a, array $b): int => $b['visited'] <=> $a['visited']);
            $sections[] = ['title' => $title, 'entries' => $list];
        }
        usort(
            $sections,
            static fn(array $a, array $b): int => $b['entries'][0]['visited'] <=> $a['entries'][0]['visited'],
        );
        return $sections;
    }

    /**
     * The heading for a visit at $visited, seen from $now (both Unix seconds): Today, Yesterday, This Week, then
     * counts of whole weeks, months and years. $firstWeekday is the day a week starts on, 0 for Sunday.
     */
    public static function sectionTitle(int $visited, int $now, int $firstWeekday): string
    {
        $at = new DateTimeImmutable('@' . $visited)->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $today = new DateTimeImmutable('@' . $now)->setTimezone($at->getTimezone());
        if ($at->format('Y-m-d') === $today->format('Y-m-d')) {
            return String(localized: 'Today');
        }
        if ($at->format('Y-m-d') === $today->modify('-1 day')->format('Y-m-d')) {
            return String(localized: 'Yesterday');
        }
        $weekOf = static fn(DateTimeImmutable $d): string => $d->modify(
            '-' . (((int) $d->format('w') - $firstWeekday + 7) % 7) . ' days',
        )->format('Y-m-d');
        if ($at->format('Y') === $today->format('Y') && $weekOf($at) === $weekOf($today)) {
            return String(localized: 'This Week');
        }
        $gone = $at->diff($today);
        // 0 or 1 whole weeks both give "Last Week": 0 happens for a day in the previous calendar week less than 7 days back.
        $weeks = intdiv((int) $gone->days, 7);
        if ($weeks <= 1) {
            return String(localized: 'Last Week');
        }
        if ($weeks <= 4) {
            return String(localized: '{n, plural, one {# week ago} other {# weeks ago}}', n: $weeks);
        }
        if ($at->format('Y-m') === $today->format('Y-m')) {
            return String(localized: 'This Month');
        }
        $months = ($gone->y * 12) + $gone->m;
        if ($months === 1) {
            return String(localized: 'Last Month');
        }
        if ($months <= 12) {
            return String(localized: '{n, plural, one {# month ago} other {# months ago}}', n: $months);
        }
        return $gone->y === 1
            ? String(localized: 'Last Year')
            : String(localized: '{n, plural, one {# year ago} other {# years ago}}', n: $gone->y);
    }
}
