<?php
declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSavedRecord, BrowserSpaceRecord, BrowserSpaces, DownloadStore};
use MyPHP\{App, Dialog, DownloadStatus, MessageOptions};

return function () {
    $tab = $this->tabs->active();
    $web = $this->activeView();
    // Reference Nook's sidebar-first chrome: navigation beside the lights,
    // address below it, space heading/New Tab, tabs, then the space dock.
    $sidebarVisible = $this->visibility !== NavigationSplitViewVisibility::detailOnly;
    $spaceId = $this->spaces->selection;
    $favorites = $this->isPrivate() ? [] : $this->saved->inSpace($spaceId, BrowserSavedItems::FAVORITE);
    $pinned = $this->isPrivate() ? [] : $this->saved->inSpace($spaceId, BrowserSavedItems::PINNED);
    $displayAddress = $this->addressDisplay();
    $navigation = fn() => [
        Button(action: fn() => App::later(fn() => $this->back()), label: Label('Back', systemImage: 'arrow.left'))
            ->disabled(!($tab['back'] ?? false))->help('Back'),
        Button(action: fn() => App::later(fn() => $this->forward()), label: Label('Forward', systemImage: 'arrow.right'))
            ->disabled(!($tab['forward'] ?? false))->help('Forward'),
        Button(action: fn() => $tab !== null ? App::later(fn() => ($tab['loading'] ?? false) ? $this->stop($tab['id']) : $this->reload($tab['id'])) : null,
            label: ($tab['loading'] ?? false) ? Label('Stop', systemImage: 'xmark') : Label('Reload', systemImage: 'arrow.clockwise'))
            ->disabled($web === null && !($tab['loading'] ?? false))->help(($tab['loading'] ?? false) ? 'Stop Loading' : 'Reload'),
    ];
    // 13pt medium matches the supplied 2× reference's ~274px prompt;
    // titles are semibold, not bold. Use explicit SF symbol point sizes.
    $address = fn() => TextField('Search or Enter URL', text: $this->address, prompt: 'Search or Enter URL...')
        ->labelsHidden()->textFieldStyle(TextFieldStyle::plain)->font(Font::system(13, Weight::medium))
        ->focused($this->addressFocused)->id($this->addressFieldId())
        ->onSubmit(fn() => App::later(fn() => $this->chooseAddressSuggestion()))
        ->onKeyPress(KeyEquivalent::upArrow, function () { $this->moveAddressSuggestion(-1); return KeyPressResult::handled; })
        ->onKeyPress(KeyEquivalent::downArrow, function () { $this->moveAddressSuggestion(1); return KeyPressResult::handled; })
        ->onKeyPress(KeyEquivalent::escape, function () { $this->dismissAddress(); return KeyPressResult::handled; });
    $suggestions = $this->addressFocused ? $this->addressSuggestions() : [];
    $chosen = $this->selectedAddressSuggestion($suggestions);
    $newSpace = fn() => Menu('New Space', systemImage: 'plus')(
        Button('Use Default Profile', action: fn() => App::later(fn() => App::go(fn() => $this->createSpace(null)))),
        Each(array_values($this->profiles->items), id: 'storeId')(fn($profile) => Button('Use ' . $profile->name,
            action: fn() => App::later(fn() => App::go(fn() => $this->createSpace($profile->storeId))))),
    )->labelStyle(LabelStyle::iconOnly)->help('New Space');
    $savedMenu = fn(BrowserSavedRecord $row) => [
        Button('Open', action: fn() => App::later(fn() => $this->openSaved($row->savedId))),
        Button($row->kind === BrowserSavedItems::FAVORITE ? 'Pin to Space' : 'Add to Favorites', action: fn() => App::later(fn() => $this->moveSaved($row->savedId,
            $row->kind === BrowserSavedItems::FAVORITE ? BrowserSavedItems::PINNED : BrowserSavedItems::FAVORITE))),
        Button($row->kind === BrowserSavedItems::FAVORITE ? 'Remove from Favorites' : 'Unpin from Space', action: fn() => App::later(fn() => $this->removeSaved($row->savedId))),
        ($live = $this->savedTab($row->savedId)) !== null ? Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($live))) : null,
    ];
    // Reference browser chrome uses 4 × 49pt favorites, 8pt gaps and
    // 8pt side insets. This is a product width, not a framework HIG change.
    $sidebarWidth = 236;
    $sidebar = ListView(selection: $this->tabs->selection)(
        Each($pinned, id: 'savedId')(fn(BrowserSavedRecord $row) => Label($row->title, systemImage: $this->savedIcon($row->savedId) === null ? 'globe' : null, image: $this->savedIcon($row->savedId))
            ->tag($this->savedTag($row->savedId))->contextMenu(...$savedMenu($row))),
        $pinned === [] ? null : Divider()->padding(Edge::vertical, 4),
        Button(action: fn() => App::later(fn() => $this->openTab()), label: HStack(spacing: 8)(Label('New Tab', systemImage: 'plus'), Spacer()))
            ->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary)->buttonStyle(ButtonStyle::borderless)->frame(maxWidth: INF, height: 32, alignment: Alignment::leading)->help('New Tab'),
        Each($this->visibleTabs(), id: 'id')(fn(array $row) => Label($this->tabLabel($row), systemImage: $row['favicon'] === null ? 'globe' : null, image: $row['favicon'])
            ->tag($row['id'])->contextMenu(
                $this->isPrivate() ? null : Button('Add to Favorites', action: fn() => App::later(fn() => $this->pinTab($row['id'], BrowserSavedItems::FAVORITE))),
                $this->isPrivate() ? null : Button('Pin to Space', action: fn() => App::later(fn() => $this->pinTab($row['id'], BrowserSavedItems::PINNED))),
                Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($row['id']))))),
    )->navigationSplitViewColumnWidth($sidebarWidth)->toolbar(...($sidebarVisible ? $navigation() : []));
    $favoriteGrid = function () use ($favorites, $savedMenu, $sidebarWidth) {
        if ($favorites === []) { return null; }
        // Keep the grid's columns stable even with just one favorite.
        $width = $sidebarWidth - 2 * 8; $columns = min(4, max(1, (int)floor(($width + 8) / (48 + 8))));
        $height = ceil(count($favorites) / $columns) * 48 + (ceil(count($favorites) / $columns) - 1) * 8;
        $grid = LazyVGrid(columns: array_fill(0, $columns, GridItem::flexible(minimum: 48)), spacing: 8)(
            Each($favorites, id: 'savedId')(fn(BrowserSavedRecord $row) => Button(action: fn() => App::later(fn() => $this->openSaved($row->savedId)), label:
                ($icon = $this->savedIcon($row->savedId)) !== null ? Image($icon)->frame(width: 24, height: 24) : Image(systemName: 'globe')->foregroundStyle(Color::secondary)->frame(width: 24, height: 24))
                ->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, height: 48)->background(Color::primary->opacity(0.12))->cornerRadius(12)
                ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($this->savedActive($row->savedId) ? Color::accentColor : Color::clear, lineWidth: 2))
                ->accessibilityLabel($row->title)->help($row->title)->contextMenu(...$savedMenu($row))),
        )->frame(height: $height);
        // Beyond three tile rows, scroll the dock so tabs stay reachable
        // even at the minimum window height.
        $maxHeight = 3 * 48 + 2 * 8;
        return $height > $maxHeight ? ScrollView()($grid)->frame(height: $maxHeight) : $grid;
    };
    if ($sidebarVisible) {
        $sidebar->safeAreaInset(Edge::top, content: fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
            HStack(spacing: 4)(
                Button(action: fn() => $this->focusAddress(), label: HStack(spacing: 4)(
                        $displayAddress['host'] === '' ? Image(systemName: 'magnifyingglass')->font(Font::system(12, Weight::regular))->foregroundStyle(Color::secondary)->frame(width: 15, height: 15) : null,
                        $displayAddress['insecure'] ? Image(systemName: 'lock.open.fill')->foregroundStyle(Color::secondary)->frame(width: 13, height: 13) : null,
                        $displayAddress['host'] === '' ? Text('Search or Enter URL…')->foregroundStyle(Color::secondary)->lineLimit(1)
                            : HStack(spacing: 0)(
                                Text(verbatim: $displayAddress['host'])->lineLimit(1)->truncationMode(TruncationMode::head)->layoutPriority(1),
                                $displayAddress['path'] === '' ? null : Text(verbatim: $displayAddress['path'])->lineLimit(1)->foregroundStyle(Color::secondary),
                            ),
                        Spacer(),
                    ))->font(Font::system(13, Weight::medium))->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, height: 32, alignment: Alignment::leading)->accessibilityLabel('Address')->help('Search or enter address'),
                !$this->addressFocused && $this->addressHovered && $web !== null ? Button(action: fn() => App::later(fn() => App::go($this->showSitePermissions(...))),
                    label: Label('Site Permissions', systemImage: 'slider.horizontal.3'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Site Permissions') : null,
            )->padding(Edge::horizontal, 8)->frame(height: 36)->background(Color::primary->opacity(0.12))->cornerRadius(12)
                ->onHover(fn(bool $inside) => $this->addressHovered = $inside)->id('address-bar'),
            $favoriteGrid(),
            HStack(spacing: 8)(
                Text(verbatim: $this->spaceName())->font(Font::system(13, Weight::semibold))->foregroundStyle(Color::secondary)->lineLimit(1)->help($this->isPrivate() ? 'Private Browsing' : 'Profile: ' . $this->profiles->name($this->activeProfile())),
                Spacer(),
                $this->isPrivate() || !$this->spaceHeaderHovered ? null : Menu('Space Actions', systemImage: 'ellipsis')(
                    Button('Rename Space…', action: fn() => App::later(fn() => App::go($this->renameCurrentSpace(...)))),
                    Menu('Space Icon')(Each(array_keys(BrowserSpaces::ICONS))(fn(string $symbol) => Button(BrowserSpaces::ICONS[$symbol], systemImage: $symbol,
                        action: fn() => App::later(fn() => $this->setSpaceIcon($spaceId, $symbol))))),
                    Button('Delete Space…', action: fn() => App::later(fn() => App::go($this->deleteCurrentSpace(...))))->disabled(count($this->spaces->items) <= 1),
                )->labelStyle(LabelStyle::iconOnly)->help('Space Actions'),
            )->frame(height: 32)->padding(Edge::horizontal, 8)->onHover(fn(bool $inside) => $this->spaceHeaderHovered = $inside)->id('space-header'),
        )->padding(Edge::horizontal, 8)->padding(Edge::bottom, 2));
    }
    $detail = ($web === null || !($tab['showWeb'] ?? false)
            ? ($this->isPrivate()
                ? ContentUnavailableView('Private Browsing', systemImage: 'eye.slash', description: 'Website storage is temporary and separate from regular windows. Saved downloads and external records may remain.')
                : RoundedRectangle(cornerRadius: 14)->fill(Color::primary->opacity(0.06))->padding(10)->frame(maxWidth: INF, maxHeight: INF))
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
                WebView($web)->cornerRadius(14)->padding(10)->frame(maxWidth: INF, maxHeight: INF)->id('page'),
            ))->id($tab['id'] ?? 'empty')
        ->toolbarVisibility($sidebarVisible ? Visibility::hidden : Visibility::visible, for: ToolbarPlacement::navigationBar)
        ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error);
    if (!$sidebarVisible) {
        $detail->navigationTitle($tab['title'] ?? 'AGC Browser')->toolbar(...[...$navigation(), Button(action: fn() => $this->focusAddress(), label: Label('Address', systemImage: 'magnifyingglass'))->help('Search or Enter URL'),
            Button(action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null, label: Label('Close Tab', systemImage: 'xmark'))->disabled($tab === null)->help('Close Tab')]);
    }
    $shell = NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail)
        ->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged())
        ->onChange(of: $this->addressFocused, action: fn() => $this->addressFocusChanged())
        ->bottomAccessory(fn() => HStack(spacing: 4)(
            Button(action: fn() => $this->showDownloads(), label: Label('Downloads', systemImage: 'arrow.down.circle'))
                ->labelStyle(LabelStyle::iconOnly)->help('Downloads' . ($this->downloads->active() > 0 ? ' (' . $this->downloads->active() . ')' : '')),
            $this->isPrivate() ? Text('Private')->foregroundStyle(Color::secondary)->frame(maxWidth: INF)
                : GeometryReader(function (GeometryProxy $g) {
                    // Nook/Arc dock geometry: 4pt gaps, 8...24pt icons,
                    // scroll horizontally once the floor no longer fits.
                    $count = count($this->spaces->items); $width = max(0.0, $g->size[0]);
                    $size = min(24.0, max(8.0, ($width - 4 * max(0, $count - 1)) / max(1, $count)));
                    $gap = $count <= 1 ? 0.0 : min(4.0, max(0.0, ($width - $size * $count) / ($count - 1)));
                    $row = HStack(spacing: $gap)(Each(array_values($this->spaces->items), id: 'spaceId')(fn(BrowserSpaceRecord $space) =>
                        Button(action: fn() => App::later(fn() => $this->switchSpace($space->spaceId)), label:
                            $size < 22 || $space->icon === 'circle.fill'
                                ? Circle()->fill($this->spaces->selection === $space->spaceId ? Color::accentColor : Color::secondary)->frame(width: 7, height: 7)
                                : Image(systemName: $space->icon)->foregroundStyle($this->spaces->selection === $space->spaceId ? Color::accentColor : Color::secondary)->frame(width: 14, height: 14))
                            ->frame(width: $size, height: 28)->background($this->spaces->selection === $space->spaceId ? Color::primary->opacity(0.10) : Color::clear)
                            ->cornerRadius(6)->accessibilityLabel($space->name)->help($space->name)))->buttonStyle(ButtonStyle::borderless);
                    return $size * $count > $width ? ScrollView(Axis::horizontal)($row)->frame(height: 28) : $row->frame(maxWidth: INF, height: 28);
                })->frame(height: 28)->frame(maxWidth: INF),
            $this->isPrivate() ? null : $newSpace(),
        )->frame(height: 32)->buttonStyle(ButtonStyle::borderless))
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
    $panel = null;
    if ($this->addressFocused) {
        // An in-window surface, not an inline TextField or a separate modal
        // window. The hit shield keeps interactions out of the native page.
        $panel = VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
            HStack(spacing: 12)(
                Image(systemName: 'magnifyingglass')->font(Font::system(12, Weight::regular))->frame(width: 15, height: 16),
                $address()->frame(maxWidth: INF),
                Button(action: fn() => App::later(fn() => App::go(fn() => Dialog::message(new MessageOptions(parent: $this->window,
                    title: 'Address Search', message: 'Type a website address or search terms. Use ↑ / ↓ to choose an open tab, Return to open it, and Esc to dismiss. Suggestions stay in your current profile.')))),
                    label: Image(systemName: 'info.circle')->font(Font::system(15, Weight::regular))->foregroundStyle(Color::secondary)->frame(width: 24, height: 24))
                    ->buttonStyle(ButtonStyle::plain)->background(Color::primary->opacity(0.05))->cornerRadius(12)->accessibilityLabel('Address Search Help')->help('Address Search Help'),
            )->padding(Edge::horizontal, 15)->frame(height: 34),
            $suggestions === [] ? null : VStack(spacing: 4)(Each($suggestions, id: 'id')(function (array $row) use ($chosen) {
                $selected = $chosen === $row['id'];
                return Button(action: fn() => $this->chooseAddressSuggestion($row['id']), label: HStack(spacing: 8)(
                    ($row['favicon'] !== null ? Image($row['favicon'])->resizable()->scaledToFit() : Image(systemName: $row['id'] === 'typed' ? 'magnifyingglass' : 'globe')->font(Font::system(12, Weight::regular))->foregroundStyle($selected ? Color::accentColor : Color::secondary))
                        ->frame(width: 14, height: 14)->frame(width: 24, height: 24)->background($selected ? Color::white : Color::clear)->cornerRadius(4),
                    Text(verbatim: $row['title'])->lineLimit(1)->font(Font::system(13, Weight::semibold))->layoutPriority(1),
                    Spacer(),
                    Text($row['detail'])->lineLimit(1)->foregroundStyle($selected ? Color::white : Color::secondary)->font(Font::system(13, Weight::medium)),
                    Image(systemName: 'arrow.right')->font(Font::system(13, Weight::semibold))->foregroundStyle($selected ? Color::accentColor : Color::secondary)->frame(width: 16, height: 16)
                        ->frame(width: 24, height: 24)->background($selected ? Color::white : Color::primary->opacity(0.07))->cornerRadius(4),
                )->padding(Edge::horizontal, 10)->frame(maxWidth: INF, height: 46))
                    ->buttonStyle(ButtonStyle::plain)->foregroundStyle($selected ? Color::white : Color::primary)
                    ->background($selected ? Color::accentColor : Color::clear)->cornerRadius(7)->accessibilityLabel($row['title'] . ' — ' . $row['detail']);
            })),
        )->padding(9)->frame(width: 350)->background(Color::background)->cornerRadius(12)
            ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::separator, lineWidth: 1)->allowsHitTesting(false))
            ->shadow(Color::black->opacity(0.32), radius: 16, y: 6)->onTapGesture(static function () {})->accessibilityLabel('Address Search Panel');
    }
    // Keep the overlay wrapper even when closed: the split view's lifecycle,
    // selection and native page IDs must not change when opening the panel.
    return $shell->overlay(ZStack(alignment: Alignment::topLeading)(
        $panel === null ? null : Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->dismissAddress())->id('address-dismiss'),
        $panel?->padding(Edge::leading, 8)->padding(Edge::top, 40)->id('address-panel'),
    )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading), Alignment::topLeading);
};
