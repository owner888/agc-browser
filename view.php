<?php
declare(strict_types=1);

use MyPHP\App;

return function () {
    $tab = $this->tabs->active();
    $web = $this->activeView();
    return NavigationSplitView(
        columnVisibility: $this->visibility,
        sidebar: ListView(selection: $this->tabs->selection)(
            Each(array_values($this->tabs->items), id: 'id')(fn(array $row) => Label($row['title'], systemImage: 'globe')->tag($row['id'])),
        )->navigationSplitViewColumnWidth(220),
        detail: ($web === null || !($tab['showWeb'] ?? false)
            ? ContentUnavailableView('New Tab', systemImage: 'globe', description: 'Enter a website address or search.')
            : WebView($web)->cornerRadius(8)->padding(Edge::bottom, 8))
            ->id($tab['id'] ?? 'empty')
            ->navigationTitle($tab['title'] ?? 'AGC Browser')
            ->toolbar(
                Button(action: fn() => App::later(fn() => $this->back()), label: Label('Back', systemImage: 'chevron.left'))
                    ->disabled(!($tab['back'] ?? false))->help('Back'),
                Button(action: fn() => App::later(fn() => $this->forward()), label: Label('Forward', systemImage: 'chevron.right'))
                    ->disabled(!($tab['forward'] ?? false))->help('Forward'),
                Button(action: fn() => $tab !== null ? App::later(fn() => ($tab['loading'] ?? false) ? $this->stop($tab['id']) : $this->reload($tab['id'])) : null,
                    label: ($tab['loading'] ?? false) ? Label('Stop', systemImage: 'xmark') : Label('Reload', systemImage: 'arrow.clockwise'))
                    ->disabled($web === null)->help(($tab['loading'] ?? false) ? 'Stop Loading' : 'Reload'),
                TextField('Address', text: $this->address, prompt: 'Search or enter address')
                    ->labelsHidden()->frame(width: 300)->focused($this->addressFocused)->onSubmit(fn() => App::later(fn() => $this->navigate())),
                ($tab['loading'] ?? false) ? ProgressView()->frame(width: 20, height: 20)->id('loading') : null,
                abs(($tab['zoom'] ?? 1.0) - 1.0) > 0.001 ? Text(verbatim: round($tab['zoom'] * 100) . '%')->foregroundStyle(Color::secondary)->id('zoom') : null,
                Button(action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null, label: Label('Close Tab', systemImage: 'xmark'))
                    ->disabled($web === null)->help('Close Tab'),
            )
            ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error),
    )->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged())
        ->bottomAccessory(fn() => Button(action: fn() => App::later(fn() => $this->openTab()), label: Label('New Tab', systemImage: 'plus'))
            ->buttonStyle(ButtonStyle::borderless)->help('New Tab'));
};
