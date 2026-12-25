<?php

declare(strict_types=1);

use MyPHP\App;

$workspace = require __DIR__ . '/src/Views/BrowserWorkspace.php';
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
    if ($this->privateWorkspace !== null) {
        return ($this->privateBody)()->id('private-workspace');
    }
    $tab = $this->tabs->active();
    $web = $this->activeView();
    $closeTab = fn() => Button(
        action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null,
        label: Label('Close Tab', systemImage: 'xmark'),
    )
        ->disabled($tab === null)
        ->help('Close Tab');

    [$sidebar, $detail, $decorate] = $workspace(
        ListView(selection: $selection),
        $tab,
        $web === null ? null : WebView($web),
        $tabRow,
        $openTab,
        $closeTab,
    );
    return $decorate(NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail));
};
