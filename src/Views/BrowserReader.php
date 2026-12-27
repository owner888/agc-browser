<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Declarative\View;

/** A temporary reading copy. No web content is interpreted as a command or markup. */
final class BrowserReader
{
    public static function view(BrowserState $s): View
    {
        $font = $s->readerFont;
        $size = static fn(int $step, string $label, string $icon) => Button(
            $label,
            action: fn() => $s->readerFont = max(16, min(32, $font + $step)),
            systemImage: $icon,
        )
            ->labelStyle(\LabelStyle::iconOnly)
            ->frame(width: 44, height: 44)
            ->accessibilityLabel($label);
        return VStack(spacing: 8)(
            HStack(spacing: 4)(
                Text(verbatim: $s->readerHost)->font(\Font::headline)->lineLimit(1),
                Spacer(),
                $size(-2, 'Zoom Out', 'textformat.size.smaller'),
                $size(2, 'Zoom In', 'textformat.size.larger'),
                Button('Done', action: $s->closeReader(...))->frame(height: 44),
            ),
            Divider(),
            ListView($s->readerText, id: static fn(string $text, int $index) => $index)(
                static fn(string $text) => Text(verbatim: $text)
                    ->font(\Font::system($font))
                    ->textSelection(\TextSelectability::enabled)
                    ->padding(\Edge::vertical, 8)
                    ->listRowSeparator(\Visibility::hidden),
            )
                ->listStyle(\ListStyle::plain)
                ->frame(maxWidth: 692, maxHeight: INF),
        )
            ->padding(18)
            ->presentationDetents([\PresentationDetent::large()]);
    }
}
