<?php
declare(strict_types=1);

use AgcBrowser\{BrowserSettings, BrowserSettingsPages};
use MyPHP\UI\Declarative\Binding;

// System Settings' window, as SwiftUI's NavigationSplitView draws it on the Mac: the sidebar of glass the full height,
// the window's buttons over it, a search field atop its rows; the tab's page beside it, Back and Forward at the start of
// its toolbar (Nook's history buttons), disabled with nowhere to go.
return function () {
    /** @var BrowserSettings $this */
    $s = $this->target();
    $chosen = new Binding(fn() => $this->tab, function (mixed $tab): void { if (is_string($tab)) { $this->select($tab); } });
    $page = $s !== null ? BrowserSettingsPages::page($this->tab, $s)
        : ContentUnavailableView('No Browser Window', systemImage: 'macwindow', description: 'Open a browser window to change settings.');
    return NavigationSplitView(
        sidebar: ListView($this->shown(), id: 'id', selection: $chosen)(fn(array $row) => BrowserSettingsPages::row($row['id'], $row['gap']))
            ->searchable(text: $this->query)->navigationSplitViewColumnWidth(BrowserSettings::SIDEBAR),
        // No title in the bar: the page's card names it, as System Settings' panes.
        detail: $page->toolbar(ToolbarItem('navigation', fn() => ControlGroup()(
            Button('Back', action: fn() => $this->goBack(), systemImage: 'chevron.backward')->disabled($this->back === []),
            Button('Forward', action: fn() => $this->goForward(), systemImage: 'chevron.forward')->disabled($this->forward === []),
        ))),
    );
};
