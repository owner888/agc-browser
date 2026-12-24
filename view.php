<?php

declare(strict_types=1);

use AgcBrowser\BrowserState;
use MyPHP\App;

// Load the full workspace's menus, Spaces and overlays only for a session that owns them.
$workspace = $this instanceof BrowserState ? (require __DIR__ . '/src/Views/BrowserWorkspace.php') : null;
$tabRow = fn(array $row) => Label(
    Text(verbatim: $this->tabLabel($row)),
    systemImage: $row['favicon'] === null ? 'globe' : null,
    image: $row['favicon'],
)->id('ord-row-' . $row['id'])->tag($row['id']);
$openTab = fn() => App::later(fn() => $this->openTab());
// Compact Back clears selection with null. BrowserTabs uses '' for no active tab.
$selection = new Binding(
    get: fn() => $this->tabs->selection !== '' ? $this->tabs->selection : null,
    set: fn(?string $id) => $this->tabs->selection = $id ?? '',
);

return function () use ($workspace, $tabRow, $openTab, $selection) {
    $tab = $this->tabs->active();
    $web = $this->activeView();
    $page = $web === null ? null : WebView($web);
    $closeTab = fn() => Button(
        action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null,
        label: Label('Close Tab', systemImage: 'xmark'),
    )
        ->disabled($tab === null)
        ->help('Close Tab');

    // A workspace supplies a mixed outline of folders, pinned items and tagged tab rows.
    // A session without Spaces has just the data-backed tab rows.
    $sidebar = ListView($workspace === null ? $this->tabs->items : null, id: 'id', selection: $selection);
    if ($workspace !== null) {
        [$sidebar, $detail, $decorate] = $workspace($sidebar, $tab, $page, $tabRow, $openTab, $closeTab);
    } else {
        $sidebar($tabRow)
            ->navigationTitle(Text(verbatim: App::name()))
            ->toolbar(
                Button(action: $openTab, label: Label('New Tab', systemImage: 'plus'))
                    ->accessibilityLabel('New Tab')
                    ->disabled(!$this->canOpenTab()),
            );
        $detail = ($page ?? ContentUnavailableView('New Tab', systemImage: 'doc'))
            ->navigationTitle(Text(verbatim: $tab['title'] ?? App::name()))
            ->toolbar($closeTab()->accessibilityLabel('Close Tab'));
    }
    $shell = NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail);
    return isset($decorate) ? $decorate($shell) : $shell;
};
