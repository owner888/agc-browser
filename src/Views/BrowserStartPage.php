<?php

declare(strict_types=1);

use MyPHP\UI\Declarative\View;

// A launch affordance, not another editor. The workspace owns the field,
// suggestions, prefill, keyboard and the navigation policy.
return function (?array $tab): ?View {
    if (
        !$this->preview?->browsing()
        || ($tab['url'] ?? '') !== 'about:blank'
        || !$tab['showWeb']
        || $tab['loadError'] !== null
        || $tab['blockedUrl'] !== null
    ) {
        return null;
    }
    $id = $tab['id'];
    if ($tab['pendingUrl'] !== null || $this->tabs->selection === $id && $this->addressPanelVisible()) {
        // Never put a second search surface or the policy fixture behind
        // the editor. Keep its native page alive until navigation commits.
        return Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF);
    }
    $private = $this->isPrivate();
    $hint = Color::primary->opacity(0.78);
    return VStack(spacing: 16)(
        Button(
            action: function () use ($id): void {
                if (!isset($this->tabs->items[$id])) {
                    return;
                }
                if ($this->tabs->selection !== $id) {
                    $this->tabs->selection = $id;
                    $this->selectionChanged();
                }
                $this->openCommandBar();
            },
            label: HStack(spacing: 12)(
                Image(systemName: $private ? 'eye.slash' : 'magnifyingglass')
                    ->font(Font::system(17, Weight::medium)),
                Text('Search or Enter URL…')->font(Font::system(17, Weight::medium))->lineLimit(1),
                Spacer(minLength: 0),
            )
                ->foregroundStyle($hint)
                ->padding(Edge::horizontal, 18)
                ->frame(maxWidth: INF, height: 56)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(16)
                ->shadow(Color::black->opacity(0.13), radius: 16, y: 6),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->accessibilityLabel('Search or enter address')
            ->id('start-search-' . $id),
        VStack(spacing: 6)(
            $private
                ? Text('Private Browsing')
                : HStack(spacing: 6)(
                    Text('Keep website data'),
                    $this->keepsWebsiteData() ? Text('On') : Text('Off'),
                ),
            $this->preview->scriptless()
                ? HStack(spacing: 6)(Text(verbatim: 'JavaScript'), Text('Off'))
                : null,
        )
            ->font(Font::system(13, Weight::medium))
            ->foregroundStyle($hint)
            ->multilineTextAlignment(TextAlignment::center),
    )
        ->frame(maxWidth: 540)
        ->padding(Edge::horizontal, 22)
        ->frame(maxWidth: INF, maxHeight: INF);
};
