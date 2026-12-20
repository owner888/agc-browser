<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Color;
use Edge;
use Font;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use TruncationMode;
use Weight;

/**
 * A download opened in place: the file in a Quick Look card over the window, arrows to step through the downloads that
 * are still on disk, and Open one click away. Shown by a click on a row of the Library's Downloads page.
 *
 * Follows Nook v1.7.0 (d4cc502) DownloadPreviewOverlay.swift.
 */
final class BrowserDownloadPreviewOverlay
{
    /** The card: no wider than this, and these shares of the window. */
    private const MAX_WIDTH = 1100.0, WIDTH_SHARE = 0.8, HEIGHT_SHARE = 0.78;
    private const HEADER_HEIGHT = 52.0, RADIUS = 16.0;
    /** How dark the window gets behind the card, and how far below its place the card starts, in points. */
    private const DIM = 0.45, RISE = 12.0;
    /** The pale gray the file lies on and the gray of the bar over it, the same in a light and a dark window. */
    private const FIELD = 0xe6e6e6, BAR = 0x8c8c8c, BAR_OPACITY = 0.92;

    /** The overlay for the download the state is previewing, null when its file is no longer there. $w and $h are the window's size. */
    public static function view(BrowserState $s, float $w, float $h): ?View
    {
        $list = $s->previewableDownloads();
        $index = array_find_key($list, static fn(array $d): bool => $d['key'] === $s->previewingDownload);
        if ($index === null) {
            return null;
        }
        $download = $list[$index];
        $appeared = $s->downloadPreviewAppeared;
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black)
                ->opacity($appeared ? self::DIM : 0.0)
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->closeDownloadPreview())
                ->id('download-preview-dismiss'),
            VStack(spacing: 0)(
                self::header($s, $download, $index, count($list))->background(Color::rgb(self::BAR, self::BAR_OPACITY)),
                // Quick Look reads the file in a process of the system's, not in the browser's.
                QuickLookView($download['path'])
                    ->background(Color::rgb(self::FIELD))
                    ->padding(Edge::vertical, 12)
                    ->id('download-preview-file'),
            )
                ->background(Color::rgb(self::FIELD))
                ->frame(width: min(self::MAX_WIDTH, $w * self::WIDTH_SHARE), height: $h * self::HEIGHT_SHARE)
                ->clipShape(RoundedRectangle(cornerRadius: self::RADIUS))
                ->shadow(Color::black->opacity(0.16), radius: 32, y: 12)
                // Opacity and a short rise only: the system's view under the card follows a move, not a scale or a blur.
                ->offset(y: $appeared ? 0.0 : self::RISE)
                ->opacity($appeared ? 1.0 : 0.0)
                ->id('download-preview'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onAppear(fn() => $s->downloadPreviewDidAppear())
            ->onKeyPress(KeyEquivalent::escape, function () use ($s): KeyPressResult {
                $s->closeDownloadPreview();
                return KeyPressResult::handled;
            })
            ->onKeyPress(KeyEquivalent::leftArrow, function () use ($s): KeyPressResult {
                $s->stepDownloadPreview(-1);
                return KeyPressResult::handled;
            })
            ->onKeyPress(KeyEquivalent::rightArrow, function () use ($s): KeyPressResult {
                $s->stepDownloadPreview(1);
                return KeyPressResult::handled;
            });
    }

    /**
     * The bar over the file: close, previous and next, the file's name and how long ago it started, a menu of what
     * to do with the file, and Open, which names the application the file opens in (openTitle). White on the gray bar
     * whatever the window's appearance.
     * @param array{key: int|string, name: string, path: string, started: int} $download
     */
    private static function header(BrowserState $s, array $download, int $index, int $count): View
    {
        $key = $download['key'];
        $symbol = static fn(string $name): View => Image(systemName: $name)->foregroundStyle(Color::white);
        return HStack(spacing: 6)(
            BrowserSidebarMenu::iconButton(
                $s,
                'download-preview-close',
                'Close',
                'xmark',
                fn() => $s->closeDownloadPreview(),
                symbol: $symbol('xmark'),
            ),
            BrowserSidebarMenu::iconButton(
                $s,
                'download-preview-previous',
                'Previous',
                'chevron.left',
                fn() => $s->stepDownloadPreview(-1),
                symbol: $symbol('chevron.left'),
            )->disabled($index <= 0),
            BrowserSidebarMenu::iconButton(
                $s,
                'download-preview-next',
                'Next',
                'chevron.right',
                fn() => $s->stepDownloadPreview(1),
                symbol: $symbol('chevron.right'),
            )->disabled($index >= ($count - 1)),
            Text(verbatim: $download['name'])
                ->font(Font::system(15, Weight::semibold))
                ->foregroundStyle(Color::white)
                ->lineLimit(1)
                ->truncationMode(TruncationMode::middle)
                ->padding(Edge::leading, 4)
                ->id('download-preview-name'),
            Text(verbatim: self::ago(intdiv($download['started'], 1000), time()))
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::white->opacity(0.6))
                ->lineLimit(1),
            Spacer(minLength: 12),
            Menu('More', systemImage: 'ellipsis')(
                Button('Show in Finder', systemImage: 'folder', action: fn() => App::later(
                    fn() => $s->revealDownloadedFile($key),
                )),
                Button('Copy', systemImage: 'doc.on.doc', action: fn() => App::later(
                    fn() => $s->copyDownloadedFile($key),
                )),
                Divider(),
                Button('Move to Trash', systemImage: 'trash', action: fn() => App::later(
                    fn() => $s->trashPreviewedDownload(),
                )),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->foregroundStyle(Color::white)
                ->id('download-preview-more'),
            Button(
                action: fn() => App::later(fn() => $s->openPreviewedDownload()),
                label: HStack(spacing: 4)(
                    Text(verbatim: $s->downloadOpenTitle($download['path'])),
                    Image(systemName: 'arrow.up.forward'),
                )
                    ->font(Font::system(13, Weight::semibold))
                    ->foregroundStyle(Color::white)
                    ->padding(Edge::horizontal, 8)
                    ->frame(height: 28)
                    ->background(Color::white->opacity(0.18))
                    ->cornerRadius(8),
            )
                ->buttonStyle(ButtonStyle::plain)->id('download-preview-open'),
        )
            ->padding(Edge::horizontal, 8)
            ->frame(height: self::HEADER_HEIGHT);
    }

    /**
     * How long ago $then was, seen from $now (both Unix seconds), in the largest whole unit and by name where one unit
     * has a name: "now", "5 minutes ago", "yesterday", "last week", "3 months ago".
     */
    public static function ago(int $then, int $now): string
    {
        $seconds = max(0, $now - $then);
        if ($seconds < 1) {
            return 'now';
        }
        foreach ([
            [31536000, 'year',   'last year'],
            [2592000,  'month',  'last month'],
            [604800,   'week',   'last week'],
            [86400,    'day',    'yesterday'],
            [3600,     'hour',   null],
            [60,       'minute', null],
        ] as [$length, $unit, $named]) {
            $count = intdiv($seconds, $length);
            if ($count >= 1) {
                return $count === 1 ? $named ?? "1 $unit ago" : "$count {$unit}s ago";
            }
        }
        return $seconds === 1 ? '1 second ago' : "$seconds seconds ago";
    }
}
