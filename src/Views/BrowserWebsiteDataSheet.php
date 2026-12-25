<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Edge;
use Font;
use MyPHP\App;
use MyPHP\UI\Declarative\View;

final class BrowserWebsiteDataSheet
{
    public static function view(BrowserState $state): View
    {
        $data = $state->websiteData;
        $name = $data->selected;
        return VStack(spacing: 12)(
            HStack()(
                Button('Refresh', systemImage: 'arrow.clockwise', action: fn() => App::go(
                    fn() => $data->refresh($state),
                ))
                    ->labelStyle(\LabelStyle::iconOnly)
                    ->accessibilityLabel('Refresh')
                    ->disabled($data->busy),
                Spacer(),
                Text('Website Data')->font(Font::headline),
                Spacer(),
                Button('Done', action: $data->dismiss(...))->disabled($data->busy),
            ),
            TextField('Search', text: $data->query)
                ->labelsHidden()
                ->autocorrectionDisabled()
                ->textInputAutocapitalization(\TextInputAutocapitalization::never),
            $data->error === '' ? null : Text(verbatim: String(localized: $data->error))->foregroundStyle(Color::red),
            static function () use ($data): View {
                if ($data->busy) {
                    return ProgressView();
                }
                $rows = $data->filtered();
                if (!$rows) {
                    return Text('No results found')->foregroundStyle(Color::secondary);
                }
                return ListView($rows, id: 'displayName')(static function (array $row) use ($data): View {
                    $site = $row['displayName'];
                    return HStack(spacing: 10)(
                        Image(systemName: 'globe')->foregroundStyle(Color::secondary),
                        Text(verbatim: $site)->lineLimit(1)->truncationMode(\TruncationMode::middle),
                        Spacer(),
                        $row['hasCookies']
                            ? Text('Cookies')->lineLimit(1)->font(Font::caption)->foregroundStyle(Color::secondary)
                            : null,
                        Button('Remove', systemImage: 'trash', action: fn() => $data->select($site))
                            ->buttonStyle(\ButtonStyle::plain)
                            ->labelStyle(\LabelStyle::iconOnly)
                            ->foregroundStyle(Color::red)
                            ->frame(width: 44, height: 44)
                            ->accessibilityLabel(String(localized: 'Remove stored data for {origin}?', origin: $site)),
                    );
                })->listStyle(\ListStyle::plain);
            },
            Text('Open pages may create new data. Close and reopen the site to start a new visit.')
                ->font(Font::footnote)
                ->foregroundStyle(Color::secondary),
        )
            ->padding(16)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->alert(
                String(localized: 'Remove stored data for {origin}?', origin: $name),
                isPresented: $data->confirm,
                actions: [
                    Button('Cancel', role: \ButtonRole::cancel, action: fn() => $data->selected = ''),
                    Button('Clear Site Data', role: \ButtonRole::destructive, action: fn() => App::go(
                        fn() => $data->refresh($state, $name),
                    )),
                ],
                message: String(
                    localized: 'Cookies and website storage may be removed, including sign-in state. Cookies shared with related sites may also be affected. This is not a full browsing-data or HTTP cache reset. Open pages can create new data again; close other tabs for this site first.',
                ),
            )
            ->interactiveDismissDisabled($data->busy);
    }
}
