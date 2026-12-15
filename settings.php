<?php
declare(strict_types=1);

use AgcBrowser\{BrowserSettings, BrowserSettingsPages};

// Nook's SettingsWindow: a fixed sidebar beside the page, not a NavigationSplitView, whose sidebar is glass; the page's
// title in the title bar with Back and Forward before it, both always shown, disabled with nowhere to go.
return function () {
    /** @var BrowserSettings $this */
    $s = $this->target();
    $page = $s !== null ? BrowserSettingsPages::page($this->tab, $s)
        : ContentUnavailableView('No Browser Window', systemImage: 'macwindow', description: 'Open a browser window to change settings.');
    return HStack(spacing: 0)(
        BrowserSettingsPages::sidebar($this),
        Divider(),
        NavigationStack()(
            $page->navigationTitle(BrowserSettings::TABS[$this->tab][0])->toolbar(ToolbarItem('leading', fn() => HStack(spacing: 2)(
                Button('Back', action: fn() => $this->goBack(), systemImage: 'chevron.backward')->disabled($this->back === []),
                Button('Forward', action: fn() => $this->goForward(), systemImage: 'chevron.forward')->disabled($this->forward === []),
            ))),
        )->frame(maxWidth: INF, maxHeight: INF),
    )->frame(minWidth: BrowserSettings::WIDTH, minHeight: BrowserSettings::HEIGHT);
};
