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
 * Follows Nook v1.7.0 (d4cc502) SidebarMenuDownloadsTab.swift. Active downloads of this session come first, then
 * the stored download history. The search matches the file name and the path, ignoring case.
 */
final class BrowserSidebarMenuDownloadsTab
{
    private const ICON_SIZE = 36.0;

    public static function body(BrowserState $s): View
    {
        $downloads = self::downloads($s);
        $searching = trim($s->libraryQuery) !== '';
        $rows = $downloads === [] ? [VStack(spacing: 8)(
            Image(systemName: $searching ? 'magnifyingglass' : 'arrow.down.circle')->font(Font::system(20, Weight::semibold))->foregroundStyle(Color::secondary->opacity(0.5)),
            Text($searching ? 'No downloads found' : 'No downloads yet')->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary),
        )->frame(maxWidth: INF)->padding(Edge::vertical, 24)->id('library-downloads-empty')] : [];
        foreach (self::days($downloads, time()) as $day) {
            $rows[] = Text(verbatim: $day['title'])->font(Font::system(13, Weight::semibold))->foregroundStyle(Color::secondary)
                ->frame(maxWidth: INF, alignment: Alignment::leading)
                ->padding(Edge::horizontal, 8)->padding(Edge::top, 12)->padding(Edge::bottom, 4)->id('library-downloads-day-' . $day['title']);
            foreach ($day['downloads'] as $download) { $rows[] = self::item($s, $download); }
        }
        return VStack(spacing: 0)(
            HStack(spacing: 6)(BrowserSidebarMenu::searchField($s, 'Search downloads...'))->padding(8),
            ScrollView()(LazyVStack(alignment: HorizontalAlignment::leading, spacing: 2)(BrowserSidebarMenu::inset($rows))),
        );
    }

    /**
     * The rows to list. Session downloads are included only while active, because a finished one is written to the
     * history and would otherwise appear twice. A private window writes no history, so there all session downloads
     * are listed. 'key' is the id the state's download actions take: an int for a session download, a string for a
     * history record.
     * @return list<array{id: string, key: int|string, name: string, path: string, started: int, state: string, detail: string}>
     */
    public static function downloads(BrowserState $s): array
    {
        $query = mb_strtolower(trim($s->libraryQuery));
        $shows = static fn(string $name, string $path): bool => $query === '' || str_contains(mb_strtolower($name), $query) || str_contains(mb_strtolower($path), $query);
        $downloads = [];
        foreach (array_reverse($s->downloads->items, true) as $row) {
            if ((!$row['status']->active() && !$s->isPrivate()) || !$shows($row['name'], $row['path'])) { continue; }
            $state = match ($row['status']) {
                DownloadStatus::AwaitingDestination => 'waiting', DownloadStatus::Downloading => 'downloading', DownloadStatus::Paused => 'paused',
                DownloadStatus::Completed => 'completed', DownloadStatus::Canceled => 'canceled', DownloadStatus::Interrupted => 'interrupted',
            };
            $downloads[] = ['id' => 'live-' . $row['id'], 'key' => $row['id'], 'name' => $row['name'], 'path' => $row['path'], 'started' => time(), 'state' => $state,
                'detail' => match ($state) {
                    'waiting' => 'Choose destination',
                    'downloading', 'paused' => ucfirst($state) . ' · ' . DownloadStore::bytes($row['received']) . ($row['total'] > 0 ? ' / ' . DownloadStore::bytes($row['total']) : ''),
                    'completed' => self::kind($row['name']),
                    default => ucfirst($state),
                }];
        }
        foreach ($s->pastDownloads() as $record) {
            if (!$shows($record->name, $record->path)) { continue; }
            $downloads[] = ['id' => $record->recordId, 'key' => $record->recordId, 'name' => $record->name, 'path' => $record->path, 'started' => intdiv($record->finishedAt, 1000),
                'state' => $record->status, 'detail' => $record->status === 'completed' ? self::kind($record->name) : ucfirst($record->status)];
        }
        return $downloads;
    }

    /**
     * DownloadItem. A 36-point file icon, the name above a description, and on hover a menu of actions. The Finder
     * icon is requested when the row first appears (BrowserState::loadDownloadIcon); a symbol for the file's kind
     * is shown until it arrives, and permanently if the file no longer exists.
     * @param array{id: string, key: int|string, name: string, path: string, started: int, state: string, detail: string} $download
     */
    private static function item(BrowserState $s, array $download): View
    {
        $id = 'library-download-' . $download['id'];
        $key = $download['key'];
        $isHovering = $s->libraryHover === $id || str_starts_with($s->libraryHover, $id . '-');
        $icon = $s->downloadIcons[$download['path']] ?? null;
        $under = in_array($download['state'], ['waiting', 'downloading', 'paused'], true);
        return HStack(spacing: 8)(
            ($icon !== null ? Image($icon)->resizable()->scaledToFit() : Image(systemName: self::symbol(self::kind($download['name'])))->font(Font::system(24))->foregroundStyle(Color::secondary))
                ->frame(width: self::ICON_SIZE, height: self::ICON_SIZE),
            VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                Text(verbatim: $download['name'])->font(Font::system(15, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1)->truncationMode(TruncationMode::middle),
                Text(verbatim: $download['detail'])->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1),
            ),
            Spacer(minLength: 0),
            $isHovering ? Menu('More', systemImage: 'ellipsis')(...($under ? [
                // Not in Nook: an active download offers pause, resume and cancel instead of the file actions.
                $download['state'] === 'downloading' ? Button('Pause', systemImage: 'pause', action: fn() => App::later(fn() => $s->downloadControl($key, 'pause'))) : null,
                $download['state'] === 'paused' ? Button('Resume', systemImage: 'play', action: fn() => App::later(fn() => $s->downloadControl($key, 'resume'))) : null,
                Button('Cancel', systemImage: 'xmark', action: fn() => App::later(fn() => $s->downloadControl($key, 'cancel'))),
            ] : [
                Button('Open', systemImage: 'doc', action: fn() => App::later(fn() => $s->openDownloadedFile($key))),
                Button('Copy', systemImage: 'doc.on.doc', action: fn() => App::later(fn() => $s->copyDownloadedFile($key))),
                Button('Show in Finder', systemImage: 'folder', action: fn() => App::later(fn() => $s->revealDownloadedFile($key))),
                Divider(),
                Button('Move to Trash', systemImage: 'trash', action: fn() => App::later(fn() => $s->trashDownload($key))),
            ]))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->id($id . '-more') : null,
        )->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)
            ->background(BrowserSidebarMenu::hoverFill($isHovering, 8))
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->onAppear(fn() => $s->loadDownloadIcon($download['path']))
            ->id($id);
    }

    /**
     * Groups downloads by calendar day, keeping the input order of days and of downloads. Headings: Today,
     * Yesterday, "N days ago" up to 6 days, after that the full date.
     * @param list<array{started: int}> $downloads
     * @return list<array{title: string, downloads: list<array>}>
     */
    public static function days(array $downloads, int $now): array
    {
        $byDay = [];
        foreach ($downloads as $download) { $byDay[date('Y-m-d', $download['started'])][] = $download; }
        $today = new \DateTimeImmutable(date('Y-m-d', $now));
        $days = [];
        foreach ($byDay as $day => $list) {
            $ago = (int)(new \DateTimeImmutable($day))->diff($today)->format('%r%a');
            $days[] = ['title' => match (true) {
                $ago === 0 => 'Today',
                $ago === 1 => 'Yesterday',
                $ago >= 2 && $ago < 7 => $ago . ' days ago',
                default => date('F j, Y', strtotime($day)),
            }, 'downloads' => $list];
        }
        return $days;
    }

    /** DownloadKind. A general name for the file's type, judged by its extension. */
    public static function kind(string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return match (true) {
            in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'svg', 'ico', 'avif'], true) => 'Image',
            in_array($extension, ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', 'mpg', 'mpeg'], true) => 'Video',
            in_array($extension, ['mp3', 'm4a', 'aac', 'wav', 'aiff', 'aif', 'flac', 'ogg', 'opus'], true) => 'Audio',
            $extension === 'pdf' => 'PDF',
            in_array($extension, ['dmg', 'iso', 'img', 'sparseimage', 'sparsebundle'], true) => 'Disk Image',
            in_array($extension, ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst'], true) => 'Archive',
            in_array($extension, ['txt', 'md', 'rtf', 'html', 'htm', 'csv', 'json', 'xml', 'doc', 'docx', 'pages', 'xls', 'xlsx', 'numbers', 'ppt', 'pptx', 'key'], true) => 'Document',
            default => 'Download',
        };
    }

    private static function symbol(string $kind): string
    {
        return match ($kind) {
            'Image' => 'photo', 'Video' => 'film', 'Audio' => 'waveform', 'PDF' => 'doc.richtext', 'Disk Image' => 'externaldrive',
            'Archive' => 'doc.zipper', 'Document' => 'doc.text', default => 'doc',
        };
    }
}
