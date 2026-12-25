<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\UI\Declarative\View;

/** A bottom inset, not an overlay intercepting WebKit touches. Files owns the final save. */
final class BrowserDownloadProgress
{
    public static function view(BrowserState $state, string $tab): ?View
    {
        $transfer = $state->webKitTransfers[$tab] ?? null;
        if ($transfer === null || !$transfer->status->active()) {
            return null;
        }
        $total = $transfer->total;
        return HStack(spacing: 12)(
            ($total > 0 ? Image(systemName: 'arrow.down.circle')->font(Font::system(24)) : ProgressView())
                ->frame(width: 24, height: 24),
            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                Text($total > 0 && $transfer->received === $total ? 'Choose destination' : 'Downloading')
                    ->font(Font::subheadline)
                    ->lineLimit(1),
                $total > 0
                    ? Text(verbatim: DownloadStore::bytes($transfer->received) . ' / ' . DownloadStore::bytes($total))
                        ->font(Font::caption)
                        ->foregroundStyle(Color::secondary)
                        ->lineLimit(1)
                    : null,
                $total > 0 ? ProgressView(value: $transfer->received, total: $total) : null,
            )->frame(maxWidth: INF, alignment: \Alignment::leading),
            Button(
                action: fn() => $state->cancelWebKitDownload($tab, $transfer->id),
                label: Image(systemName: 'xmark.circle.fill')->font(Font::system(30))->frame(width: 44, height: 44),
            )
                ->buttonStyle(\ButtonStyle::plain)
                ->accessibilityLabel('Cancel'),
        )
            ->padding(Edge::horizontal, 12)
            ->padding(Edge::vertical, 6)
            ->background(Color::secondarySystemBackground)
            ->id('web-download-' . $transfer->id);
    }
}
