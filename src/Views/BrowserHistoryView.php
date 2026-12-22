<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonRole;
use ButtonStyle;
use Color;
use DateTimeImmutable;
use DateTimeZone;
use Edge;
use EdgeInsets;
use Font;
use HorizontalAlignment;
use IntlDateFormatter;
use KeyEquivalent;
use KeyPressResult;
use ListStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use TextAlignment;
use TextFieldStyle;
use VerticalAlignment;
use Visibility;
use Weight;

/**
 * Full-pane Chromium-style History view (`agc://history`) matching the Arc/Chrome
 * Material 3 dark and light history page: left navigation rail, top search pill
 * (swapping to a selection toolbar when rows are checked), and day-grouped cards
 * with checkboxes, 24-hour timestamps, 30-minute timeline gap connectors,
 * favicons, title/host links, and vertical 3-dot action menus.
 *
 * Uses a truly virtualized ListView($rows, id: 'key') over memoized flat row
 * descriptors (keyed on BrowserHistory::$revision), closure children to isolate
 * reactive invalidation, cached ICU date formatters, precomputed localized
 * labels, zero Canvas/shadow passes, and no per-row observed onHover mutations
 * so trackpad scrolling stays O(1) and 120fps-smooth even across thousands of
 * entries.
 */
final class BrowserHistoryView
{
    /** Seconds between consecutive entries in the same day card that shows a vertical timeline gap line. */
    public const GAP_SECONDS = 1800;
    public const RAIL_WIDTH = 256.0;
    public const CARD_MAX_WIDTH = 960.0;

    private static ?DateTimeZone $tz = null;
    /** @var array<string,IntlDateFormatter|false> */
    private static array $dateFormatters = [];
    /** @var array{key:string,rows:list<array<string,mixed>>,hasMore:bool,count:int}|null */
    private static ?array $pageCache = null;

    public static function render(BrowserState $s, bool $dark = true): View
    {
        $pal = self::palette($dark);

        return VStack(spacing: 0)(
            fn() => self::topBar($s, $pal, count($s->historySelectedIds)),
            HStack(alignment: VerticalAlignment::top, spacing: 0)(
                fn() => self::navRail($s, $pal),
                fn() => self::mainPane($s, $pal),
            )->frame(maxWidth: INF, maxHeight: INF),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background($pal['bg'])
            ->cornerRadius(14)
            ->padding(8)
            ->onChange(of: $s->historyQuery, action: function () use ($s): void {
                $s->historyShown = 100;
                $s->historySelectedIds = [];
            })
            ->onKeyPress(KeyEquivalent::escape, function () use ($s): KeyPressResult {
                if ($s->historySelectedIds !== []) {
                    $s->clearHistorySelection();
                } elseif ($s->historyQuery !== '') {
                    $s->historyQuery = '';
                } else {
                    $s->closeHistory();
                }
                return KeyPressResult::handled;
            })
            ->id('history-page');
    }

    /** @return array<string,mixed> */
    private static function palette(bool $dark): array
    {
        return (
            $dark
                ? [
                    'bg' => Color::rgb(0x202124),
                    'searchBg' => Color::rgb(0x282828),
                    'cardBg' => Color::rgb(0x292a2d),
                    'navActiveBg' => Color::rgb(0x8ab4f7),
                    'navActiveInk' => Color::rgb(0x202124),
                    'textPrimary' => Color::rgb(0xe8eaed),
                    'textSecondary' => Color::rgb(0x9aa0a6),
                    'checkboxStroke' => Color::rgb(0x9aa0a6),
                    'hairline' => Color::white->opacity(0.08),
                    'hover' => Color::white->opacity(0.06),
                    'timeline' => Color::white->opacity(0.32),
                    'selectedRow' => Color::rgb(0x8ab4f7)->opacity(0.12),
                ]
                : [
                    'bg' => Color::rgb(0xf8f9fa),
                    'searchBg' => Color::rgb(0xf1f3f4),
                    'cardBg' => Color::rgb(0xffffff),
                    'navActiveBg' => Color::rgb(0xc2e7ff),
                    'navActiveInk' => Color::rgb(0x001d35),
                    'textPrimary' => Color::rgb(0x202124),
                    'textSecondary' => Color::rgb(0x5f6368),
                    'checkboxStroke' => Color::rgb(0x5f6368),
                    'hairline' => Color::black->opacity(0.08),
                    'hover' => Color::black->opacity(0.05),
                    'timeline' => Color::black->opacity(0.24),
                    'selectedRow' => Color::rgb(0xc2e7ff)->opacity(0.45),
                ]
        );
    }

    /** @param array<string,mixed> $pal */
    private static function topBar(BrowserState $s, array $pal, int $selectedCount): View
    {
        return HStack(spacing: 0)(
            HStack(spacing: 12)(
                Image(systemName: 'clock.arrow.circlepath')
                    ->font(Font::system(20, Weight::semibold))
                    ->foregroundStyle($pal['textPrimary']),
                Text('History')
                    ->font(Font::system(21, Weight::bold))
                    ->foregroundStyle($pal['textPrimary'])
                    ->lineLimit(1),
                Spacer(minLength: 0),
            )
                ->padding(Edge::leading, 24)
                ->padding(Edge::trailing, 12)
                ->frame(width: self::RAIL_WIDTH, height: 56),
            HStack(spacing: 0)(
                $selectedCount > 0
                    ? self::selectionToolbar($s, $pal, $selectedCount)
                    : self::searchBar($s, $pal),
                Spacer(minLength: 0),
            )
                ->padding(Edge::leading, 12)
                ->padding(Edge::trailing, 24)
                ->frame(maxWidth: INF, height: 56, alignment: Alignment::leading),
        )->frame(maxWidth: INF, height: 56);
    }

    /** @param array<string,mixed> $pal */
    private static function searchBar(BrowserState $s, array $pal): View
    {
        return HStack(spacing: 10)(
            Image(systemName: 'magnifyingglass')
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle($pal['textSecondary']),
            TextField('Search history', text: $s->historyQuery, prompt: 'Search history')
                ->labelsHidden()
                ->textFieldStyle(TextFieldStyle::plain)
                ->font(Font::system(13, Weight::regular))
                ->foregroundStyle($pal['textPrimary'])
                ->focused($s->historySearchFocused)
                ->onKeyPress(KeyEquivalent::escape, function () use ($s): KeyPressResult {
                    if ($s->historyQuery !== '') {
                        $s->historyQuery = '';
                    } else {
                        $s->closeHistory();
                    }
                    return KeyPressResult::handled;
                })
                ->frame(maxWidth: INF)
                ->id('history-search'),
            $s->historyQuery !== ''
                ? Button(
                    action: fn() => $s->historyQuery = '',
                    label: Image(systemName: 'xmark.circle.fill')
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle($pal['textSecondary']),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->accessibilityLabel('Clear')
                    ->id('history-search-clear')
                : null,
        )
            ->padding(Edge::horizontal, 14)
            ->frame(maxWidth: 680, height: 36)
            ->background($pal['searchBg'])
            ->cornerRadius(18)
            ->onTapGesture(fn() => $s->historySearchFocused = true);
    }

    /** @param array<string,mixed> $pal */
    private static function selectionToolbar(BrowserState $s, array $pal, int $count): View
    {
        return HStack(spacing: 12)(
            Text('{n} selected', n: $count)
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle($pal['textPrimary']),
            Spacer(minLength: 0),
            Button('Cancel', action: fn() => $s->clearHistorySelection())
                ->buttonStyle(ButtonStyle::bordered)
                ->id('history-selection-cancel'),
            Button('Delete', role: ButtonRole::destructive, action: fn() => App::later(
                fn() => $s->deleteSelectedHistory(),
            ))
                ->buttonStyle(ButtonStyle::borderedProminent)
                ->id('history-selection-delete'),
        )
            ->padding(Edge::horizontal, 14)
            ->frame(maxWidth: 680, height: 36)
            ->background($pal['cardBg'])
            ->cornerRadius(18)
            ->id('history-selection-bar');
    }

    /** @param array<string,mixed> $pal */
    private static function navRail(BrowserState $s, array $pal): View
    {
        return VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            self::navItem(
                $s,
                $pal,
                id: 'history-nav-history',
                title: 'History',
                systemImage: 'clock.arrow.circlepath',
                active: $s->historySection === 'history',
                trailingExternal: false,
                action: fn() => $s->selectHistorySection('history'),
            ),
            self::navItem(
                $s,
                $pal,
                id: 'history-nav-synced',
                title: 'Tabs from other devices',
                systemImage: 'laptopcomputer.and.iphone',
                active: $s->historySection === 'synced',
                trailingExternal: false,
                action: fn() => $s->selectHistorySection('synced'),
            ),
            self::navItem(
                $s,
                $pal,
                id: 'history-nav-clear',
                title: 'Delete browsing data',
                systemImage: 'trash',
                active: false,
                trailingExternal: true,
                action: fn() => App::later(fn() => $s->openPrivacyCleanup()),
            ),
            Spacer(minLength: 0),
        )
            ->padding(Edge::top, 10)
            ->frame(width: self::RAIL_WIDTH)
            ->frame(maxHeight: INF);
    }

    /** @param array<string,mixed> $pal */
    private static function navItem(
        BrowserState $s,
        array $pal,
        string $id,
        string $title,
        string $systemImage,
        bool $active,
        bool $trailingExternal,
        \Closure $action,
    ): View {
        $hovered = $s->historyNavHover === $id;
        $ink = $active ? $pal['navActiveInk'] : $pal['textPrimary'];
        $fill = $active ? $pal['navActiveBg'] : ($hovered ? $pal['hover'] : Color::clear);
        $pillBg = ZStack(alignment: Alignment::leading)(
            Rectangle()->fill($fill)->frame(width: 24, height: 42),
            RoundedRectangle(cornerRadius: 21)->fill($fill)->frame(maxWidth: INF, height: 42),
        );
        return Button(
            action: $action,
            label: HStack(spacing: 14)(
                Image(systemName: $systemImage)
                    ->font(Font::system(15, Weight::medium))
                    ->foregroundStyle($ink)
                    ->frame(width: 20, height: 20),
                Text($title)
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle($ink)
                    ->lineLimit(1),
                $trailingExternal
                    ? Image(systemName: 'arrow.up.forward.square')
                        ->font(Font::system(13, Weight::regular))
                        ->foregroundStyle($pal['textSecondary'])
                    : null,
                Spacer(minLength: 0),
            )
                ->padding(Edge::leading, 24)
                ->padding(Edge::trailing, 16)
                ->frame(maxWidth: INF, height: 42, alignment: Alignment::leading)
                ->background($pillBg),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->padding(Edge::trailing, 12)
            ->onHover(static function (bool $inside) use ($s, $id): void {
                if ($inside) {
                    $s->historyNavHover = $id;
                } elseif ($s->historyNavHover === $id) {
                    $s->historyNavHover = '';
                }
            })
            ->id($id);
    }

    /** @param array<string,mixed> $pal */
    private static function mainPane(BrowserState $s, array $pal): View
    {
        if ($s->historySection === 'synced') {
            return self::centeredCard(
                $pal,
                'laptopcomputer.and.iphone',
                'Tabs from other devices',
                'Cross-device tab sync is not available yet.',
                'history-synced-empty',
            );
        }
        if ($s->isPrivate()) {
            return self::centeredCard(
                $pal,
                'eye.slash',
                'Private Browsing',
                'Browsing history is not recorded in private windows.',
                'history-private-empty',
            );
        }
        $page = self::cachedPage($s);
        if ($page['count'] === 0) {
            $searching = trim($s->historyQuery) !== '';
            return self::centeredCard(
                $pal,
                'clock',
                $searching ? 'No results found' : 'No history yet',
                $searching ? null : 'Visit some websites to see your history here',
                'history-empty',
            );
        }

        $selectedMap = $s->historySelectedIds === [] ? [] : array_fill_keys($s->historySelectedIds, true);
        $zeroInsets = new EdgeInsets(0, 0, 0, 0);
        // Only visible viewport rows invoke this closure — O(1) cost regardless of total history size.
        // No per-row observed onHover writes: scrolling rows past a stationary cursor never triggers full rebuilds.
        $list = ListView($page['rows'], id: 'key')(
            static function (array $item) use ($s, $pal, $selectedMap, $zeroInsets): View {
                $view = match ($item['kind']) {
                    'space' => Rectangle()->fill(Color::clear)->frame(height: (float) $item['h']),
                    'top' => ZStack(alignment: Alignment::bottom)(
                        RoundedRectangle(cornerRadius: 8)->fill($pal['cardBg'])->frame(maxWidth: INF, height: 16),
                        Rectangle()->fill($pal['cardBg'])->frame(maxWidth: INF, height: 8),
                    )->frame(maxWidth: INF, height: 8),
                    'header' => VStack(spacing: 0)(
                        HStack(spacing: 0)(
                            Text(verbatim: (string) $item['title'])
                                ->font(Font::system(15, Weight::semibold))
                                ->foregroundStyle($pal['textPrimary'])
                                ->lineLimit(1),
                            Spacer(minLength: 0),
                        )
                            ->padding(Edge::horizontal, 24)
                            ->frame(maxWidth: INF, height: 42, alignment: Alignment::leading),
                        Rectangle()->fill($pal['hairline'])->frame(maxWidth: INF, height: 1),
                    )
                        ->frame(maxWidth: INF)
                        ->background($pal['cardBg']),
                    'gap' => HStack(spacing: 0)(
                        Rectangle()->fill($pal['timeline'])->frame(width: 1, height: 14),
                        Spacer(minLength: 0),
                    )
                        ->padding(Edge::leading, 77)
                        ->frame(maxWidth: INF, height: 18, alignment: Alignment::leading)
                        ->background($pal['cardBg'])
                        ->allowsHitTesting(false),
                    'bottom' => ZStack(alignment: Alignment::top)(
                        RoundedRectangle(cornerRadius: 8)->fill($pal['cardBg'])->frame(maxWidth: INF, height: 16),
                        Rectangle()->fill($pal['cardBg'])->frame(maxWidth: INF, height: 8),
                    )->frame(maxWidth: INF, height: 8),
                    'more' => HStack(spacing: 8)(
                        ProgressView(),
                        Text('Loading more...')
                            ->font(Font::system(12, Weight::medium))
                            ->foregroundStyle($pal['textSecondary']),
                    )
                        ->frame(maxWidth: INF)
                        ->padding(Edge::vertical, 16)
                        ->onAppear(fn() => $s->loadMoreHistory()),
                    default => self::row($s, $pal, $item, isset($selectedMap[$item['id']])),
                };
                return $view
                    ->listRowInsets($zeroInsets)
                    ->listRowSeparator(Visibility::hidden)
                    ->listRowBackground(Color(Color::clear));
            },
        )
            ->listStyle(ListStyle::plain)
            ->scrollContentBackground(Visibility::hidden)
            ->frame(maxWidth: self::CARD_MAX_WIDTH, maxHeight: INF);

        return HStack(spacing: 0)(
            $list,
            Spacer(minLength: 0),
        )
            ->padding(Edge::horizontal, 24)
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
    }

    /** @param array<string,mixed> $pal */
    private static function centeredCard(array $pal, string $symbol, string $title, ?string $detail, string $id): View
    {
        return VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
            VStack(spacing: 10)(
                Image(systemName: $symbol)
                    ->font(Font::system(26, Weight::medium))
                    ->foregroundStyle($pal['textSecondary']->opacity(0.65)),
                Text($title)
                    ->font(Font::system(15, Weight::semibold))
                    ->foregroundStyle($pal['textPrimary']),
                $detail === null
                    ? null
                    : Text($detail)
                        ->font(Font::system(13, Weight::regular))
                        ->foregroundStyle($pal['textSecondary'])
                        ->multilineTextAlignment(TextAlignment::center),
            )
                ->padding(36)
                ->frame(maxWidth: INF)
                ->background($pal['cardBg'])
                ->cornerRadius(8)
                ->frame(maxWidth: self::CARD_MAX_WIDTH)
                ->id($id),
            Spacer(minLength: 0),
        )
            ->padding(Edge::leading, 24)
            ->padding(Edge::trailing, 24)
            ->padding(Edge::top, 12)
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
    }

    /**
     * Minimal-node flat row (no nested HStacks, no Canvas, no shadow, no observed onHover writes).
     * @param array<string,mixed> $pal
     * @param array<string,mixed> $entry
     */
    private static function row(BrowserState $s, array $pal, array $entry, bool $checked): View
    {
        $entryId = (string) $entry['id'];
        $id = 'history-row-' . $entryId;
        $host = (string) $entry['host'];
        $title = (string) $entry['title'];
        $icon = $s->libraryFavicon((string) $entry['url']);
        $open = fn() => App::later(fn() => $s->openHistoryEntry($entryId, inCurrentTab: true));
        $openNewTab = fn() => App::later(fn() => $s->openHistoryEntry($entryId));
        $remove = fn() => App::later(fn() => $s->deleteHistoryEntry($entryId));
        $toggleCheck = fn() => $s->toggleHistorySelection($entryId);
        $moreFromSite = $host !== '' ? fn() => $s->filterHistoryByHost($host) : null;

        $menuItems = [
            Button('Open', action: $open),
            Button('Open in New Tab', action: $openNewTab),
            $moreFromSite !== null ? Button('More from this site', action: $moreFromSite) : null,
            Divider(),
            Button('Remove from history', role: ButtonRole::destructive, action: $remove),
        ];

        return HStack(spacing: 0)(
            Button(
                action: $toggleCheck,
                label: Image(systemName: $checked ? 'checkmark.square.fill' : 'square')
                    ->font(Font::system(15, Weight::regular))
                    ->foregroundStyle($checked ? $pal['navActiveBg'] : $pal['checkboxStroke'])
                    ->frame(width: 18, height: 18),
            )
                ->buttonStyle(ButtonStyle::plain)
                ->accessibilityLabel((string) $entry['selectLabel'])
                ->id($id . '-check'),
            Text(verbatim: (string) $entry['time'])
                ->font(Font::system(12, Weight::regular))
                ->foregroundStyle($pal['textSecondary'])
                ->padding(Edge::leading, 16)
                ->frame(width: 102, alignment: Alignment::leading),
            Button(
                action: $open,
                label: HStack(spacing: 10)(
                    BrowserSidebarMenu::favicon($icon),
                    Text(verbatim: $title)
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle($pal['textPrimary'])
                        ->lineLimit(1),
                    $host !== ''
                        ? Text(verbatim: $host)
                            ->font(Font::system(12, Weight::regular))
                            ->foregroundStyle($pal['textSecondary'])
                            ->lineLimit(1)
                        : null,
                    Spacer(minLength: 0),
                )->frame(maxWidth: INF, height: 36, alignment: Alignment::leading),
            )
                ->buttonStyle(ButtonStyle::plain)
                ->frame(maxWidth: INF),
            Button(
                action: $remove,
                label: Image(systemName: 'xmark')
                    ->font(Font::system(10, Weight::medium))
                    ->foregroundStyle($pal['textSecondary']->opacity(0.45)),
            )
                ->buttonStyle(ButtonStyle::plain)
                ->frame(width: 24, height: 24)
                ->accessibilityLabel((string) $entry['deleteLabel'])
                ->help('Remove from history')
                ->id($id . '-remove'),
            Menu('More', label: Text(verbatim: '⋮')
                ->font(Font::system(15, Weight::semibold))
                ->foregroundStyle($pal['textSecondary'])
                ->frame(width: 24, height: 24))(...$menuItems)
                ->frame(width: 26, height: 26)
                ->id($id . '-menu'),
        )
            ->padding(Edge::horizontal, 24)
            ->frame(maxWidth: INF, height: 36, alignment: Alignment::leading)
            ->background($checked ? $pal['selectedRow'] : $pal['cardBg'])
            ->contextMenu(...$menuItems);
    }

    /**
     * Memoizes SQLite search + day grouping + flat row descriptors (including localized labels)
     * until history data, profile, search query, pagination limit, locale, or calendar day changes.
     * @return array{key:string,rows:list<array<string,mixed>>,hasMore:bool,count:int}
     */
    private static function cachedPage(BrowserState $s): array
    {
        $tz = self::timezone();
        $now = time();
        $todayKey = new DateTimeImmutable('@' . $now)
            ->setTimezone($tz)
            ->format('Y-m-d');
        $locale = App::locale();
        $cacheKey = implode("\0", [
            (string) spl_object_id($s->history),
            (string) $s->history->revision,
            $s->activeProfile() ?? '',
            $s->historyQuery,
            (string) $s->historyShown,
            $locale,
            $todayKey,
        ]);
        if (self::$pageCache !== null && self::$pageCache['key'] === $cacheKey) {
            return self::$pageCache;
        }
        [$records, $hasMore] = $s->historyEntriesPage();
        $grouped = self::groupByDay($records, $now, $locale);
        $rows = [['kind' => 'space', 'key' => 'pad-top', 'h' => 12.0]];
        $dayCount = count($grouped);
        foreach ($grouped as $dayIndex => $day) {
            $dayKey = $day['key'];
            $rows[] = ['kind' => 'top', 'key' => 'top:' . $dayKey];
            $rows[] = ['kind' => 'header', 'key' => 'hdr:' . $dayKey, 'title' => $day['title']];
            $prevSec = null;
            foreach ($day['entries'] as $record) {
                $sec = intdiv($record->lastVisited, 1000);
                if ($prevSec !== null && ($prevSec - $sec) >= self::GAP_SECONDS) {
                    $rows[] = ['kind' => 'gap', 'key' => 'gap:' . $record->entryId];
                }
                $title = $record->title !== '' ? $record->title : $record->url;
                $rows[] = [
                    'kind' => 'entry',
                    'key' => 'row:' . $record->entryId,
                    'id' => $record->entryId,
                    'title' => $title,
                    'host' => (string) (parse_url($record->url, PHP_URL_HOST) ?? ''),
                    'url' => $record->url,
                    'time' => self::formatTime($sec),
                    'selectLabel' => String(localized: 'Select history: {title}', title: $title),
                    'deleteLabel' => String(localized: 'Delete history: {title}', title: $title),
                ];
                $prevSec = $sec;
            }
            $rows[] = ['kind' => 'bottom', 'key' => 'bot:' . $dayKey];
            if ($dayIndex < ($dayCount - 1)) {
                $rows[] = ['kind' => 'space', 'key' => 'sp:' . $dayKey, 'h' => 16.0];
            }
        }
        $count = count($records);
        if ($hasMore) {
            $rows[] = ['kind' => 'more', 'key' => 'more:' . $count];
        } else {
            $rows[] = ['kind' => 'space', 'key' => 'pad-bot', 'h' => 28.0];
        }
        return self::$pageCache = [
            'key' => $cacheKey,
            'rows' => $rows,
            'hasMore' => $hasMore,
            'count' => $count,
        ];
    }

    /**
     * Groups records by local calendar day, newest day first and newest record first within each day.
     * @param list<BrowserHistoryRecord> $records
     * @return list<array{key: string, title: string, entries: list<BrowserHistoryRecord>}>
     */
    public static function groupByDay(array $records, int $now, string $locale): array
    {
        $tz = self::timezone();
        $today = new DateTimeImmutable('@' . $now)->setTimezone($tz);
        $todayKey = $today->format('Y-m-d');
        $yesterdayKey = $today->modify('-1 day')->format('Y-m-d');

        $grouped = [];
        foreach ($records as $record) {
            $sec = intdiv($record->lastVisited, 1000);
            $key = new DateTimeImmutable('@' . $sec)
                ->setTimezone($tz)
                ->format('Y-m-d');
            $grouped[$key][] = $record;
        }
        krsort($grouped);

        $days = [];
        foreach ($grouped as $key => $list) {
            usort(
                $list,
                static fn(BrowserHistoryRecord $a, BrowserHistoryRecord $b): int => $b->lastVisited <=> $a->lastVisited,
            );
            $dateText = self::formatFullDate($key, $tz, $locale);
            $title = match ($key) {
                $todayKey => String(localized: 'Today') . ' - ' . $dateText,
                $yesterdayKey => String(localized: 'Yesterday') . ' - ' . $dateText,
                default => $dateText,
            };
            $days[] = ['key' => $key, 'title' => $title, 'entries' => $list];
        }
        return $days;
    }

    private static function timezone(): DateTimeZone
    {
        $name = date_default_timezone_get();
        if (self::$tz === null || self::$tz->getName() !== $name) {
            self::$tz = new DateTimeZone($name);
            self::$dateFormatters = [];
        }
        return self::$tz;
    }

    private static function formatFullDate(string $ymd, DateTimeZone $tz, string $locale): string
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $ymd . ' 12:00:00', $tz);
        if ($dt === false) {
            return $ymd;
        }
        $key = $locale !== '' ? $locale : 'en';
        if (!array_key_exists($key, self::$dateFormatters)) {
            self::$dateFormatters[$key] = class_exists(IntlDateFormatter::class)
                ? new IntlDateFormatter($key, IntlDateFormatter::FULL, IntlDateFormatter::NONE, $tz)
                : false;
        }
        $fmt = self::$dateFormatters[$key];
        if ($fmt instanceof IntlDateFormatter) {
            $formatted = $fmt->format($dt);
            if (is_string($formatted) && $formatted !== '') {
                return $formatted;
            }
        }
        return $dt->format('l, F j, Y');
    }

    private static function formatTime(int $unixSec): string
    {
        return new DateTimeImmutable('@' . $unixSec)
            ->setTimezone(self::timezone())
            ->format('H:i');
    }
}
