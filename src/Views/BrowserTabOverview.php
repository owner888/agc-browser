<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Declarative\View;

final class BrowserTabOverview
{
    public static function view(BrowserState $s): View
    {
        $rows = $s->visibleTabs();
        return VStack(spacing: 8)(
            HStack()(
                Text('Switch Tab')->font(\Font::headline),
                Text(verbatim: (string) count($rows))->foregroundStyle(\Color::secondary),
                Spacer(),
                Button('Done', action: fn() => $s->overviewVisible = false)->frame(height: 44),
            ),
            Divider(),
            ListView($rows, id: 'id')(static function (array $row) use ($s): View {
                $id = $row['id'];
                $title = $s->tabLabel($row);
                $selected = $s->tabs->selection === $id;
                $image = $s->tabPreview($row);
                $host = (string) parse_url($row['url'], PHP_URL_HOST);
                return HStack(spacing: 4)(
                    Button(
                        action: fn() => $s->chooseOverviewTab($id),
                        label: HStack(spacing: 12)(
                            ($image
                                ? Image($image)->resizable()->scaledToFit()
                                : Image(systemName: $host === '' ? 'doc' : 'globe')->foregroundStyle(\Color::secondary))
                                ->frame(width: 112, height: 76)
                                ->background(\Color::secondary->opacity(0.09))
                                ->cornerRadius(8),
                            VStack(alignment: \HorizontalAlignment::leading, spacing: 5)(
                                Text(verbatim: $title)->lineLimit(2),
                                Text(verbatim: $host)
                                    ->lineLimit(1)
                                    ->foregroundStyle(\Color::secondary)
                                    ->font(\Font::caption),
                            ),
                            Spacer(),
                            $selected
                                ? Image(systemName: 'checkmark.circle.fill')->foregroundStyle(\Color::accentColor)
                                : null,
                        )->frame(maxWidth: INF, height: 92),
                    )
                        ->buttonStyle(\ButtonStyle::plain)
                        ->accessibilityLabel(String(localized: 'Switch Tab') . ' · ' . $title),
                    Button('Close Tab', action: fn() => $s->chooseOverviewTab($id, true), systemImage: 'xmark')
                        ->labelStyle(\LabelStyle::iconOnly)
                        ->frame(width: 44, height: 44)
                        ->accessibilityLabel(String(localized: 'Close Tab') . ' · ' . $title),
                );
            })
                ->listStyle(\ListStyle::plain)
                ->frame(maxHeight: INF),
        )
            ->padding(16)
            ->presentationDetents([\PresentationDetent::large()]);
    }
}
