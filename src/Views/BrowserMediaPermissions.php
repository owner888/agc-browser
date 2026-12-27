<?php

declare(strict_types=1);

namespace AgcBrowser;

use Color;
use Font;
use MyPHP\UI\Declarative\View;

final class BrowserMediaPermissions
{
    public static function view(BrowserState $s): View
    {
        $policy = $s->webKitMedia;
        $row = static function (string $key, string $label, string $icon) use ($s, $policy): View {
            $selection = new \Binding(
                fn() => $s->webKitMedia[$key] ?? false ? 'ask' : 'block',
                fn(string $choice) => $s->chooseWebKitMedia($policy, $key, $choice),
            );
            return HStack(spacing: 10)(
                Label($label, systemImage: $icon),
                Spacer(),
                Picker($label, selection: $selection)(Text('Block')->tag('block'), Text('Ask')->tag('ask'))
                    ->labelsHidden()
                    ->pickerStyle(\PickerStyle::segmented)
                    ->frame(width: 166)
                    ->disabled(!($policy['context'] ?? 0)),
            )->frame(height: 44);
        };
        $privacy = new \Binding(
            fn() => $s->webKitMedia['privacy'] ?? false,
            fn(bool $on) => $s->toggleWebKitPrivacy($policy, $on),
        );
        return VStack(spacing: 12)(
            HStack()(
                Text('Site Permissions')->font(Font::headline),
                Spacer(),
                Button('Done', action: fn() => $s->webKitMediaVisible = false),
            ),
            Text(verbatim: $policy['host'] ?? '')->font(Font::subheadline)->lineLimit(1),
            Divider(),
            Toggle('Block ads and trackers', isOn: $privacy)
                ->accessibilityLabel('Block ads and trackers')
                ->frame(height: 44),
            $row('camera', 'Camera', 'video'),
            $row('microphone', 'Microphone', 'mic'),
            HStack()(
                Label('Location', systemImage: 'location'),
                Spacer(),
                Text('Block')->foregroundStyle(Color::secondary),
            )
                ->frame(height: 44),
            Text('Ask lets this page request access. Leaving the page resets these choices.')
                ->font(Font::footnote)
                ->foregroundStyle(Color::secondary),
        )
            ->padding(18)
            ->presentationDetents([\PresentationDetent::medium()]);
    }
}
