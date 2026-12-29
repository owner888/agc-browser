<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use LabelStyle;
use MyPHP\{App, DownloadStatus};
use MyPHP\UI\Declarative\View;
use TruncationMode;
use Weight;

/**
 * Downloads page of the Library: a search field above the downloads, grouped by day.
 *
 * Follows Nook v1.7.0 (d4cc502) SidebarMenuDownloadsTab.swift. Downloads of this session that are still active and
 * the stored download history make one list, the one started last first. The search matches the file name, the
 * address it came from and, which Nook does not, the path, ignoring case.
 */
final class BrowserSidebarMenuDownloadsTab
{
    private const ICON_SIZE = 36.0;

    public static function body(BrowserState $s): View
    {
        $rows = self::rows($s);
        $searching = trim($s->libraryQuery) !== '' || $s->libraryDownloadsProfile !== '';
        $insets = new \EdgeInsets(1, 8, 1, 8);
        return VStack(spacing: 0)(
            HStack(spacing: 6)(
                BrowserSidebarMenu::searchField($s, 'Search downloads...'),
                self::filterMenu($s),
                $s->profiles->webKitWorkspace && $s->profiles->downloadHistory()->items !== []
                    ? Button('Clear Download History', systemImage: 'trash', action: $s->clearDownloadHistory(...))
                        ->labelStyle(LabelStyle::iconOnly)
                        ->accessibilityLabel('Clear Download History')
                        ->frame(width: 44, height: 44)
                    : null,
            )->padding(8),
            $rows === []
                ? VStack(spacing: 8)(
                    Image(systemName: $searching ? 'magnifyingglass' : 'arrow.down.circle')
                        ->font(Font::system(20, Weight::semibold))
                        ->foregroundStyle(Color::secondary->opacity(0.5)),
                    Text($searching ? 'No downloads found' : 'No downloads yet')
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle(Color::secondary),
                )
                    ->frame(maxWidth: INF)
                    ->padding(Edge::vertical, 24)
                    ->id('library-downloads-empty')
                : ListView($rows, id: 'id')(static function (array $row) use ($s, $insets): View {
                    $view = isset($row['title'])
                        ? Text(verbatim: $row['title'])
                            ->font(Font::system(13, Weight::semibold))
                            ->foregroundStyle(Color::secondary)
                            ->frame(maxWidth: INF, alignment: Alignment::leading)
                            ->padding(Edge::horizontal, 8)
                            ->padding(Edge::top, 12)
                            ->padding(Edge::bottom, 4)
                            ->id('library-downloads-day-' . $row['title'])
                        : self::item($s, $row);
                    return $view
                        ->listRowInsets($insets)
                        ->listRowSeparator(\Visibility::hidden)
                        ->listRowBackground(Color(Color::clear));
                })
                    ->listStyle(\ListStyle::plain)
                    ->scrollContentBackground(\Visibility::hidden)
                    ->frame(maxWidth: INF, maxHeight: INF),
            $rows === [] ? Spacer(minLength: 0) : null,
        );
    }

    /** Only WebKit has no live progress rows. Cache data, never view closures or the workspace. */
    private static function rows(BrowserState $s): array
    {
        static $cache;
        $now = time();
        if ($s->profiles->webKitWorkspace) {
            $cache ??= new \WeakMap();
            $key = [
                $s->profiles->downloadHistory()->revision,
                $s->libraryQuery,
                $s->libraryDownloadsProfile,
                App::locale(),
                date('Y-m-d', $now),
            ];
            if (($cache[$s][0] ?? null) === $key) {
                return $cache[$s][1];
            }
        }
        $rows = [];
        foreach (self::days(self::downloads($s), $now) as $day) {
            $rows[] = ['id' => 'day-' . $day['title'], 'title' => $day['title']];
            foreach ($day['downloads'] as $download) {
                $rows[] = $download;
            }
        }
        if (isset($key)) {
            $cache[$s] = [$key, $rows];
        }
        return $rows;
    }

    /**
     * SidebarMenuDownloadsTab.filterMenu: which profile's downloads to list, all of them by default. Absent while
     * there is only the original profile to filter by, and in a private window, which has no profiles.
     */
    private static function filterMenu(BrowserState $s): ?View
    {
        if ($s->isPrivate() || $s->profiles->items === []) {
            return null;
        }
        $names = ['default' => String(localized: 'Default')];
        foreach ($s->profiles->items as $id => $profile) {
            $names[$id] = $profile->name;
        }
        $lit = $s->libraryHover === 'library-downloads-filter';
        return Menu(
            'Filter',
            label: HStack(spacing: 4)(
                Image(systemName: 'line.3.horizontal.decrease.circle')->font(Font::system(15, Weight::semibold)),
                Text(verbatim: $names[$s->libraryDownloadsProfile] ?? String(localized: 'Filter'))
                    ->font(Font::system(13, Weight::medium))
                    ->lineLimit(1),
            )
                ->foregroundStyle($lit ? Color::primary : Color::secondary)
                ->padding(Edge::horizontal, 12)
                ->frame(height: 36)
                ->background(BrowserSidebarMenu::fill($lit, 8, \MyPHP\UI\Animation::easeOut(0.12))),
        )(
            Picker('Show', selection: $s->libraryDownloadsProfile)(Text('All Downloads')->tag('')),
            Divider(),
            Picker('Show', selection: $s->libraryDownloadsProfile)(...array_map(
                static fn(string $id, string $name): View => Text(verbatim: $name)->tag($id),
                array_keys($names),
                $names,
            )),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->fixedSize()
            ->onHover(BrowserSidebarMenu::hovers($s, 'library-downloads-filter'))
            ->id('library-downloads-filter');
    }

    /**
     * The rows to list. Session downloads are included only while active, because a finished one is written to the
     * history and would otherwise appear twice. A private window writes no history, so there all session downloads
     * are listed. 'key' is the id the state's download actions take: an int for a session download, a string for a
     * history record. 'started' is when the download started, in milliseconds since the epoch; a record made before
     * that was kept has only the time it finished, which stands in for it.
     * With $filtered false neither the Library's search nor the profile chosen is applied. 'profile' is the profile
     * the download belongs to (BrowserState::downloadProfile), '' when a record does not say.
     * @return list<array{id: string, key: int|string, name: string, path: string, url: string, profile: string, started: int, state: string, detail: string}>
     */
    public static function downloads(BrowserState $s, bool $filtered = true): array
    {
        $query = $filtered ? mb_strtolower(trim($s->libraryQuery)) : '';
        $profile = $filtered ? $s->libraryDownloadsProfile : '';
        $shows = static fn(string $name, string $path, string $url, string $of): bool => (
            ($profile === '' || $of === $profile)
            && (
                $query === ''
                || str_contains(mb_strtolower($name), $query)
                || str_contains(mb_strtolower($url), $query)
                || str_contains(mb_strtolower($path), $query)
            )
        );
        $downloads = [];
        foreach (array_reverse($s->downloads->items, true) as $row) {
            if (
                !$row['status']->active() && !$s->isPrivate()
                || !$shows($row['name'], $row['path'], $row['url'], $row['profile'])
            ) {
                continue;
            }
            $state = match ($row['status']) {
                DownloadStatus::AwaitingDestination => 'waiting',
                DownloadStatus::Downloading => 'downloading',
                DownloadStatus::Paused => 'paused',
                DownloadStatus::Completed => 'completed',
                DownloadStatus::Canceled => 'canceled',
                DownloadStatus::Interrupted => 'interrupted',
            };
            $downloads[] = [
                'id' => 'live-' . $row['id'],
                'key' => $row['id'],
                'name' => $row['name'],
                'path' => $row['path'],
                'url' => $row['url'],
                'profile' => $row['profile'],
                'started' => $row['started'],
                'state' => $state,
                'detail' => match ($state) {
                    'waiting' => String(localized: 'Choose destination'),
                    'downloading', 'paused' => String(localized: ucfirst($state))
                        . ' · '
                        . DownloadStore::bytes($row['received'])
                        . ($row['total'] > 0 ? ' / ' . DownloadStore::bytes($row['total']) : ''),
                    'completed' => self::subtitle($row['name'], $row['url']),
                    default => String(localized: ucfirst($state)),
                },
            ];
        }
        foreach ($s->pastDownloads() as $record) {
            if (!$shows($record->name, $record->path, $record->url, $record->profileId)) {
                continue;
            }
            $downloads[] = [
                'id' => $record->recordId,
                'key' => $record->recordId,
                'name' => $record->name,
                'path' => $record->path,
                'url' => $record->url,
                'profile' => $record->profileId,
                'started' => $record->startedAt > 0 ? $record->startedAt : $record->finishedAt,
                'state' => $record->status,
                'detail' => $record->status === 'completed'
                    ? self::subtitle($record->name, $record->url)
                    . ($s->profiles->webKitWorkspace ? ' · ' . DownloadStore::bytes($record->size) : '')
                    : String(localized: ucfirst($record->status)),
            ];
        }
        usort($downloads, static fn(array $a, array $b): int => $b['started'] <=> $a['started']); // DownloadManager.allDownloads: the one started last first
        return $downloads;
    }

    /** DownloadItem.subtitle: what the file is and the host it came from, "Disk Image from github.com"; what it is alone when no host is known. */
    public static function subtitle(string $name, string $url): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        return $host === ''
            ? String(localized: self::kind($name))
            : String(localized: '{kind} from {host}', kind: String(localized: self::kind($name)), host: $host);
    }

    /**
     * DownloadItem. A 36-point file icon, the name above a description, and on hover a menu of actions; a click opens
     * a finished download in the in-window preview (BrowserDownloadPreviewOverlay), and the row drags out as the file
     * itself (Download.dragItemProvider). The file's picture, its Finder icon and then Quick Look's thumbnail where
     * it has one, is requested when the row first appears (BrowserState::loadDownloadIcon); a symbol for the file's
     * kind is shown until it arrives, and permanently if the file no longer exists.
     * @param array{id: string, key: int|string, name: string, path: string, url: string, started: int, state: string, detail: string} $download
     */
    private static function item(BrowserState $s, array $download): View
    {
        $id = 'library-download-' . $download['id'];
        $key = $download['key'];
        $receipt = $s->profiles->webKitWorkspace && is_string($key);
        $isHovering = !$receipt && ($s->libraryHover === $id || str_starts_with($s->libraryHover, $id . '-'));
        $icon = $s->downloadIcons[$download['path']] ?? null;
        $under = in_array($download['state'], ['waiting', 'downloading', 'paused'], true);
        $file = !$receipt && $download['state'] === 'completed' ? $s->downloadDragData($key) : null;
        $row = HStack(spacing: 8)(
            ($icon !== null
                ? Image($icon)->resizable()->scaledToFit()
                : Image(systemName: self::symbol(self::kind($download['name'])))
                    ->font(Font::system(24))
                    ->foregroundStyle(Color::secondary))
                ->frame(width: self::ICON_SIZE, height: self::ICON_SIZE),
            VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                Text(verbatim: $download['name'])
                    ->font(Font::system(15, Weight::medium))
                    ->foregroundStyle(Color::primary)
                    ->lineLimit(1)
                    ->truncationMode(TruncationMode::middle),
                Text(verbatim: $download['detail'])
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::secondary)
                    ->lineLimit(1),
            ),
            Spacer(minLength: 0),
            $receipt
                ? Button('Remove from History', systemImage: 'xmark.circle', action: fn() => $s->removeExportReceipt(
                    $key,
                ))
                    ->labelStyle(LabelStyle::iconOnly)
                    ->accessibilityLabel('Remove from History')
                    ->frame(width: 44, height: 44)
                : null,
            $isHovering
                ? Menu('More', systemImage: 'ellipsis')(
                    ...$under
                        ? [
                            // Not in Nook: an active download offers pause, resume and cancel instead of the file actions.
                            $download['state'] === 'downloading'
                                ? Button('Pause', systemImage: 'pause', action: fn() => App::later(
                                    fn() => $s->downloadControl($key, 'pause'),
                                ))
                                : null,
                            $download['state'] === 'paused'
                                ? Button('Resume', systemImage: 'play', action: fn() => App::later(
                                    fn() => $s->downloadControl($key, 'resume'),
                                ))
                                : null,
                            Button('Cancel', systemImage: 'xmark', action: fn() => App::later(
                                fn() => $s->downloadControl($key, 'cancel'),
                            )),
                        ] : [
                            Button('Open', systemImage: 'doc', action: fn() => App::later(
                                fn() => $s->openDownloadedFile($key),
                            )),
                            Button('Copy', systemImage: 'doc.on.doc', action: fn() => App::later(
                                fn() => $s->copyDownloadedFile($key),
                            )),
                            Button('Show in Finder', systemImage: 'folder', action: fn() => App::later(
                                fn() => $s->revealDownloadedFile($key),
                            )),
                            Divider(),
                            Button('Move to Trash', systemImage: 'trash', action: fn() => App::later(
                                fn() => $s->trashDownload($key),
                            )),
                        ],
                )
                    ->labelStyle(LabelStyle::iconOnly)
                    ->buttonStyle(ButtonStyle::borderless)
                    ->id($id . '-more')
                : null,
        )
            ->padding(Edge::horizontal, 8)
            ->padding(Edge::vertical, 6);
        if ($receipt) {
            return $row->id($id);
        }
        $row = $row
            ->background(BrowserSidebarMenu::hoverFill($isHovering, 8))
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->onTapGesture(fn() => $s->previewDownload($key)) // a finished download whose file is there opens in place
            ->onAppear(fn() => $s->loadDownloadIcon($download['path']))
            ->id($id);
        return $file === null ? $row : $row->draggable($file);
    }

    /**
     * Groups downloads by the calendar day they started on ('started', in milliseconds), keeping the input order of
     * days and of downloads. Headings: Today, Yesterday, "N days ago" up to 6 days, after that the full date. $now
     * is in seconds.
     * @param list<array{started: int}> $downloads
     * @return list<array{title: string, downloads: list<array>}>
     */
    public static function days(array $downloads, int $now): array
    {
        $byDay = [];
        foreach ($downloads as $download) {
            $byDay[date('Y-m-d', intdiv($download['started'], 1000))][] = $download;
        }
        $today = new \DateTimeImmutable(date('Y-m-d', $now));
        $days = [];
        foreach ($byDay as $day => $list) {
            $ago = (int) new \DateTimeImmutable($day)
                ->diff($today)
                ->format('%r%a');
            $days[] = [
                'title' => match (true) {
                    $ago === 0 => String(localized: 'Today'),
                    $ago === 1 => String(localized: 'Yesterday'),
                    $ago >= 2 && $ago < 7 => String(
                        localized: '{n, plural, one {# day ago} other {# days ago}}',
                        n: $ago,
                    ),
                    default => \MyPHP\I18n::formatDate(
                        App::locale(),
                        new \DateTimeImmutable($day),
                        new \MyPHP\DateOptions(date: \MyPHP\Style::Long),
                    ), // December 4, 2026; 2026年12月4日
                },
                'downloads' => $list,
            ];
        }
        return $days;
    }

    /** DownloadKind. A general name for the file's type, judged by its extension. */
    public static function kind(string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return match (true) {
            in_array(
                $extension,
                ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'svg', 'ico', 'avif'],
                true,
            )
                => 'Image',
            in_array($extension, ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', 'mpg', 'mpeg'], true) => 'Video',
            in_array($extension, ['mp3', 'm4a', 'aac', 'wav', 'aiff', 'aif', 'flac', 'ogg', 'opus'], true) => 'Audio',
            $extension === 'pdf' => 'PDF',
            in_array($extension, ['dmg', 'iso', 'img', 'sparseimage', 'sparsebundle'], true) => 'Disk Image',
            in_array($extension, ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst'], true) => 'Archive',
            in_array(
                $extension,
                [
                    'txt',
                    'md',
                    'rtf',
                    'html',
                    'htm',
                    'csv',
                    'json',
                    'xml',
                    'doc',
                    'docx',
                    'pages',
                    'xls',
                    'xlsx',
                    'numbers',
                    'ppt',
                    'pptx',
                    'key',
                ],
                true,
            )
                => 'Document',
            default => 'Download',
        };
    }

    private static function symbol(string $kind): string
    {
        return match ($kind) {
            'Image' => 'photo',
            'Video' => 'film',
            'Audio' => 'waveform',
            'PDF' => 'doc.richtext',
            'Disk Image' => 'externaldrive',
            'Archive' => 'doc.zipper',
            'Document' => 'doc.text',
            default => 'doc',
        };
    }
}
