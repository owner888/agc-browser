<?php
declare(strict_types=1);

use AgcBrowser\DownloadStore;
use MyPHP\{App, DownloadStatus};

return function () {
    $tab = $this->tabs->active();
    $web = $this->activeView();
    return NavigationSplitView(
        columnVisibility: $this->visibility,
        sidebar: ListView(selection: $this->tabs->selection)(
            Each(array_values($this->tabs->items), id: 'id')(fn(array $row) => Label($this->tabLabel($row), systemImage: $row['favicon'] === null ? 'globe' : null, image: $row['favicon'])->tag($row['id'])),
        )->navigationSplitViewColumnWidth(220),
        detail: ($web === null || !($tab['showWeb'] ?? false)
            ? ($this->isPrivate()
                ? ContentUnavailableView('Private Browsing', systemImage: 'eye.slash', description: 'Website storage is temporary and separate from regular windows. Saved downloads and external records may remain.')
                : ContentUnavailableView('New Tab', systemImage: 'globe', description: 'Enter a website address or search.'))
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
                    ->labelsHidden()->frame(width: 300)->focused($this->addressFocused)->id('address-' . ($tab['id'] ?? 'empty'))->onSubmit(fn() => App::later(fn() => $this->navigate())),
                ($tab['loading'] ?? false) ? ProgressView()->frame(width: 20, height: 20)->id('loading') : null,
                abs(($tab['zoom'] ?? 1.0) - 1.0) > 0.001 ? Text(verbatim: round($tab['zoom'] * 100) . '%')->foregroundStyle(Color::secondary)->id('zoom') : null,
                Button(action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null, label: Label('Close Tab', systemImage: 'xmark'))
                    ->disabled($tab === null)->help('Close Tab'),
            )
            ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error),
    )->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged())
        ->bottomAccessory(fn() => HStack(spacing: 8)(
            Button(action: fn() => App::later(fn() => $this->openTab()), label: Label('New Tab', systemImage: 'plus'))->help('New Tab'),
            Spacer(),
            $this->downloads->active() > 0 ? Text(verbatim: (string)$this->downloads->active())->foregroundStyle(Color::secondary)->id('download-count') : null,
            Button(action: fn() => $this->showDownloads(), label: Label('Downloads', systemImage: 'arrow.down.circle'))->labelStyle(LabelStyle::iconOnly)->help('Downloads'),
        )->buttonStyle(ButtonStyle::borderless))
        ->sheet(isPresented: $this->downloads->visible, content: fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            Text('Downloads')->font(Font::title2)->bold(),
            $this->downloads->items === [] ? ContentUnavailableView('No Downloads', systemImage: 'arrow.down.circle', description: 'Saved files appear here.')
                : ListView(array_values(array_reverse($this->downloads->items, true)), id: 'id')(fn(array $row) => HStack(spacing: 12)(
                    VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Text(verbatim: $row['name'])->lineLimit(1),
                        Text(verbatim: match ($row['status']) {
                            DownloadStatus::AwaitingDestination => 'Choose destination', DownloadStatus::Downloading => 'Downloading', DownloadStatus::Paused => 'Paused',
                            DownloadStatus::Completed => $row['quarantined'] ? 'Completed' : 'Completed — quarantine unverified', DownloadStatus::Canceled => 'Canceled', DownloadStatus::Interrupted => 'Interrupted (' . $row['reason'] . ')',
                        } . ' · ' . DownloadStore::bytes($row['received']) . ($row['total'] > 0 ? ' / ' . DownloadStore::bytes($row['total']) : ''))->foregroundStyle(Color::secondary),
                        $row['status']->active() && $row['status'] !== DownloadStatus::AwaitingDestination
                            ? ProgressView(value: $row['total'] > 0 ? min(1, $row['received'] / $row['total']) : null)->id('progress') : null,
                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                    $row['status'] === DownloadStatus::Downloading ? Button('Pause', action: fn() => App::later(fn() => $this->downloadControl($row['id'], 'pause')))->id('pause') : null,
                    $row['status'] === DownloadStatus::Paused ? Button('Resume', action: fn() => App::later(fn() => $this->downloadControl($row['id'], 'resume')))->id('resume') : null,
                    $row['status']->active() ? Button('Cancel', action: fn() => App::later(fn() => $this->downloadControl($row['id'], 'cancel')))->id('cancel') : null,
                    $row['status'] === DownloadStatus::Completed ? Button('Show in Finder', action: fn() => App::later(fn() => $this->revealDownload($row['id'])))->disabled(!$row['quarantined'])->id('reveal') : null,
                )->padding(Edge::vertical, 6)),
            HStack()(Spacer(), Button('Done', action: fn() => $this->downloads->visible = false)),
        )->padding(16)->frame(width: 560, height: 360));
};
