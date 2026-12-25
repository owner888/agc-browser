<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\UI\Declarative\View;

/** A top inset, not an overlay intercepting WebKit touches. Files owns the final save. */
final class BrowserDownloadProgress
{
    public static function view(BrowserState $state, string $tab): ?View
    {
        $transfer = $state->webKitTransfers[$tab] ?? null;
        if ($transfer === null || !$transfer->status->active()) {
            return null;
        }
        $total = $transfer->total;
        $paused = $transfer->status === \MyPHP\DownloadStatus::Paused;
        $canDefer = $paused && $state->keepsWebsiteData() && $state->tabs->selection === $tab;
        $bar = HStack(spacing: 12)(
            ($total > 0 ? Image(systemName: 'arrow.down.circle')->font(Font::system(24)) : ProgressView())
                ->frame(width: 24, height: 24),
            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                Text(
                    $paused
                        ? 'Paused'
                        : ($total > 0 && $transfer->received === $total ? 'Choose destination' : 'Downloading'),
                )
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
            $canDefer
                ? Button(
                    action: static function () use ($state, $transfer): void {
                        $state->deferDownloadToken = $transfer->id;
                        $state->confirmDeferDownload = true;
                    },
                    label: Image(systemName: 'clock.arrow.circlepath')
                        ->font(Font::system(26))
                        ->frame(width: 44, height: 44),
                )
                    ->buttonStyle(\ButtonStyle::plain)
                    ->accessibilityLabel('Resume later')
                : null,
            $paused || $transfer->canPause
                ? Button(
                    action: fn() => $state->controlWebKitDownload($tab, $transfer->id, $paused ? 'resume' : 'pause'),
                    label: Image(systemName: $paused ? 'play.circle.fill' : 'pause.circle.fill')
                        ->font(Font::system(30))
                        ->frame(width: 44, height: 44),
                )
                    ->buttonStyle(\ButtonStyle::plain)
                    ->accessibilityLabel($paused ? 'Resume' : 'Pause')
                : null,
            Button(
                action: fn() => $state->controlWebKitDownload($tab, $transfer->id, 'cancel'),
                label: Image(systemName: 'xmark.circle.fill')->font(Font::system(30))->frame(width: 44, height: 44),
            )
                ->buttonStyle(\ButtonStyle::plain)
                ->accessibilityLabel('Cancel'),
        )
            ->padding(Edge::horizontal, 12)
            ->padding(Edge::vertical, 6)
            ->background(Color::secondarySystemBackground)
            ->id('web-download-' . $transfer->id);
        if (!$canDefer || $state->deferDownloadToken !== $transfer->id) {
            return $bar;
        }
        return $bar->alert(
            'Resume later',
            isPresented: $state->confirmDeferDownload,
            actions: [
                Button('Cancel', role: \ButtonRole::cancel),
                Button('Save', action: static function () use ($state, $tab, $transfer): void {
                    if (!$state->controlWebKitDownload($tab, $transfer->id, 'defer')) {
                        $state->showToast(
                            'exclamationmark.circle',
                            String(localized: 'The operation couldn’t be completed.'),
                            tabId: $tab,
                        );
                    }
                }),
            ],
            message: String(
                localized: 'Replaces the previous checkpoint. Save the same link again within 24 hours to resume.',
            ),
        );
    }
}
