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
        if (($policy['certificates'] ?? false) && !empty($policy['chain'])) {
            return self::certificates($s, $policy);
        }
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
            !empty($policy['chain'])
                ? Button(
                    'Certificate Chain',
                    action: fn() => $s->webKitMedia['certificates'] = true,
                    systemImage: 'checkmark.seal',
                )->frame(height: 44)
                : null,
            Divider(),
            Text('Current Tab')->font(Font::caption)->foregroundStyle(Color::secondary),
            Toggle('Block ads and trackers', isOn: $privacy)
                ->accessibilityLabel('Block ads and trackers')
                ->frame(height: 44),
            Divider(),
            $row('camera', 'Camera', 'video'),
            $row('microphone', 'Microphone', 'mic'),
            HStack()(
                Label('Location', systemImage: 'location'),
                Spacer(),
                (!empty($policy['systemLocation']) ? Text('System') : Text('Block'))->foregroundStyle(Color::secondary),
            )
                ->frame(height: 44),
            !empty($policy['camera']) || !empty($policy['microphone'])
                ? Button('Reset Permissions', action: fn() => $s->resetWebKitMedia($policy))->frame(height: 44)
                : null,
            Text('Ask lets this page request access. Leaving the page resets these choices.')
                ->font(Font::footnote)
                ->foregroundStyle(Color::secondary),
        )
            ->padding(18)
            ->presentationDetents([\PresentationDetent::medium()]);
    }

    private static function certificates(BrowserState $s, array $policy): View
    {
        $rows = [];
        foreach ($policy['chain'] as $i => $entry) {
            $rows[] = [
                'id' => $i,
                'name' => ($i + 1) . ' · ' . preg_replace('/[\p{Cc}\p{Cf}]/u', '', $entry['subject']),
                'start' => gmdate('Y-m-d H:i:s', $entry['notBefore']) . ' UTC',
                'end' => '→ ' . gmdate('Y-m-d H:i:s', $entry['notAfter']) . ' UTC',
                'hash' => str_split($entry['sha256'], 32),
            ];
        }
        return VStack(spacing: 12)(
            HStack()(
                Button(
                    'Back',
                    action: fn() => $s->webKitMedia['certificates'] = false,
                    systemImage: 'chevron.left',
                )->frame(height: 44),
                Spacer(),
                Text('Certificate Chain')->font(Font::headline),
                Spacer(),
                Button('Done', action: fn() => $s->webKitMediaVisible = false)->frame(height: 44),
            ),
            Text(verbatim: $policy['host'])->lineLimit(1),
            Divider(),
            ListView($rows, id: 'id')(static fn(array $row) => VStack(
                alignment: \HorizontalAlignment::leading,
                spacing: 6,
            )(
                Text(verbatim: $row['name'])->font(Font::headline)->lineLimit(2),
                Text(verbatim: $row['start'])->font(Font::caption)->foregroundStyle(Color::secondary),
                Text(verbatim: $row['end'])->font(Font::caption)->foregroundStyle(Color::secondary),
                Text(verbatim: 'SHA-256')->font(Font::caption),
                Text(verbatim: $row['hash'][0])->font(Font::system(12))->monospaced(),
                Text(verbatim: $row['hash'][1])->font(Font::system(12))->monospaced(),
            )->frame(maxWidth: INF, height: 168, alignment: \Alignment::leading))
                ->listStyle(\ListStyle::plain)
                ->frame(maxHeight: INF),
        )
            ->padding(18)
            ->presentationDetents([\PresentationDetent::medium()]);
    }
}
