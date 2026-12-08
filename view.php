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
            : VStack(spacing: 0)(
                $this->find->visible ? HStack(spacing: 8)(
                    Spacer(),
                    TextField('Find in page', text: $this->find->query, prompt: 'Find in page')->labelsHidden()->frame(width: 180)
                        ->focused($this->find->focused)
                        ->onSubmit(fn() => App::later(fn() => $this->searchFind(true)))
                        ->onKeyPress(KeyEquivalent::escape, function () { App::later(fn() => $this->closeFind()); return KeyPressResult::handled; })
                        ->onChange(of: $this->find->query, action: fn() => App::later(fn() => $this->searchFind())),
                    Text(verbatim: $this->find->searching ? '…' : ($this->find->query === '' ? '' : $this->find->active . ' / ' . $this->find->matches))
                        ->foregroundStyle(Color::secondary)->frame(width: 70),
                    Toggle('Match Case', isOn: $this->find->matchCase)->toggleStyle(ToggleStyle::checkbox)
                        ->onChange(of: $this->find->matchCase, action: fn() => App::later(fn() => $this->searchFind())),
                    Button(action: fn() => App::later(fn() => $this->searchFind(true, true)), label: Label('Previous Match', systemImage: 'chevron.up'))
                        ->disabled(!$this->find->canAdvance())->help('Previous Match'),
                    Button(action: fn() => App::later(fn() => $this->searchFind(true)), label: Label('Next Match', systemImage: 'chevron.down'))
                        ->disabled(!$this->find->canAdvance())->help('Next Match'),
                    Button(action: fn() => App::later(fn() => $this->closeFind()), label: Label('Close Find', systemImage: 'xmark'))->help('Close Find'),
                )->padding(8)->buttonStyle(ButtonStyle::borderless)->labelStyle(LabelStyle::iconOnly)->id('find-bar') : null,
                WebView($web)->cornerRadius(8)->padding(Edge::bottom, 8)->frame(maxWidth: INF, maxHeight: INF)->id('page'),
            ))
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
                    ->disabled($tab === null)->help('Close Tab'),
            )
            ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error),
    )->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged())
        ->bottomAccessory(fn() => Button(action: fn() => App::later(fn() => $this->openTab()), label: Label('New Tab', systemImage: 'plus'))
            ->buttonStyle(ButtonStyle::borderless)->help('New Tab'));
};
