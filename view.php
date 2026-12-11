<?php
declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSavedRecord, BrowserSpaceRecord, BrowserSpaces, DownloadStore, NavigationInput};
use MyPHP\{App, DownloadStatus};

return function () {
    if ($this->draggingRowId !== null && $this->window?->runtime !== null && !$this->window->runtime->input->mouseDown) {
        App::later(function (): void {
            if ($this->draggingRowId !== null && $this->window?->runtime !== null && !$this->window->runtime->input->mouseDown) {
                $this->cancelDrag();
                $this->window->runtime->invalidate();
            }
        });
    }
    $tab = $this->tabs->active();
    $web = $this->activeView();
    // Reference Nook's sidebar-first chrome: navigation beside the lights,
    // address below it, space heading/New Tab, tabs, then the space dock.
    $sidebarVisible = $this->visibility !== NavigationSplitViewVisibility::detailOnly;
    $spaceId = $this->spaces->selection;
    $favorites = $this->profileFavorites();
    $allPinnedOutline = $this->isPrivate() ? [] : $this->saved->pinnedOutline($spaceId);
    $pinnedCollapsed = $this->isPinnedCollapsed($spaceId);
    $activeSavedId = $tab['savedId'] ?? null;
    // A folded pinned section still shows its selected tab, as Nook/Arc do.
    $pinnedOutline = !$pinnedCollapsed ? $allPinnedOutline
        : array_values(array_filter($allPinnedOutline, static fn(array $e) => $e['row']->savedId === $activeSavedId));
    $folders = $this->isPrivate() ? [] : $this->saved->foldersInSpace($spaceId);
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
    // Nook v1.7 has two distinct editors: heading font in its global
    // command bar, secondary font in the clicked sidebar address panel.
    $palette = $this->addressPalette;
    $address = fn() => TextField('Search or Enter URL', text: $this->address, prompt: $palette ? 'Search or enter URL...' : 'Search or Enter URL...')
        ->labelsHidden()->textFieldStyle(TextFieldStyle::plain)->font($palette ? Font::system(17, Weight::semibold) : Font::system(12, Weight::medium))->selectAllOnAppear()
        ->focused($this->addressFocused)->id($this->addressFieldId())
        ->onChange(of: $this->address, action: fn() => $this->addressChoice = null)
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
    $addToFolderMenu = function (Closure $move, ?string $currentParent = null, ?string $selfId = null) use ($folders) {
        if ($folders === []) { return null; }
        $chain = $selfId === null ? [] : ($this->saved->folderChain($selfId) ?? []);
        return Menu('Add to Folder', systemImage: 'folder.badge.plus')(
            ...array_map(fn(array $f) => Button(str_repeat('   ', $f['depth']) . $f['row']->title, systemImage: 'folder.fill',
                action: fn() => App::later(fn() => $move($f['row']->savedId)))
                ->disabled($currentParent === $f['row']->savedId || $selfId === $f['row']->savedId || in_array($selfId, $this->saved->folderChain($f['row']->savedId) ?? [], true) || in_array($f['row']->savedId, $chain, true)),
                $folders),
        );
    };
    $savedMenu = fn(BrowserSavedRecord $row) => [
        Button('Open', action: fn() => App::later(fn() => $this->openSaved($row->savedId))),
        Button($row->kind === BrowserSavedItems::FAVORITE ? 'Pin to Space' : 'Add to Favorites', action: fn() => App::later(fn() => $this->moveSaved($row->savedId,
            $row->kind === BrowserSavedItems::FAVORITE ? BrowserSavedItems::PINNED : BrowserSavedItems::FAVORITE))),
        $row->kind === BrowserSavedItems::FAVORITE ? null : $addToFolderMenu(fn(string $fid) => $this->moveSaved($row->savedId, BrowserSavedItems::PINNED, $fid), $row->parentId, $row->savedId),
        $row->kind === BrowserSavedItems::FAVORITE ? null : Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder($row->parentId, $row->savedId))),
        $row->kind === BrowserSavedItems::FAVORITE ? null : Button('Rename', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename($row->savedId, $this->savedDisplayTitle($row->savedId)))),
        Button($row->kind === BrowserSavedItems::FAVORITE ? 'Remove from Favorites' : 'Unpin from Space', action: fn() => App::later(fn() => $this->removeSaved($row->savedId))),
        $this->savedHasLeftHome($row->savedId) ? Button('Reset to Pinned URL', action: fn() => App::later(fn() => $this->resetSavedHome($row->savedId))) : null,
        ($live = $this->savedTab($row->savedId)) !== null ? Button('Unload', action: fn() => App::later(fn() => $this->closeTab($live))) : null,
    ];
    $folderMenu = function (BrowserSavedRecord $folder) use ($folders) {
        $id = $folder->savedId; $depth = $this->saved->folderDepth($id);
        return [
            Button('Rename Folder', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename($id, $folder->title))),
            Button('Add Tab to Folder', systemImage: 'plus', action: fn() => App::later(fn() => $this->openTab(folderId: $id))),
            Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder($folder->parentId, $id))),
            Button('New Folder Inside', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder($id, null)))->disabled($depth + 1 >= BrowserSavedItems::MAX_FOLDER_DEPTH),
            Button('Alphabetize Tabs', systemImage: 'textformat.abc', action: fn() => App::later(fn() => $this->alphabetizeFolder($id))),
            Button('Collapse All Folders', systemImage: 'rectangle.compress.vertical', action: fn() => App::later(fn() => $this->setAllFoldersOpen(false)))->disabled($folders === []),
            Button('Expand All Folders', systemImage: 'rectangle.expand.vertical', action: fn() => App::later(fn() => $this->setAllFoldersOpen(true)))->disabled($folders === []),
            Button('Delete Folder', systemImage: 'trash', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->removeSaved($id))),
        ];
    };
    $rowAction = fn(string $key, string $label, string $symbol, Closure $action, float $size = 20) => Button(action: fn() => App::later($action), label:
        Image(systemName: $symbol)->font(Font::system($size === 14.0 ? 11 : 12, Weight::medium))->foregroundStyle(Color::primary)->frame(width: $size, height: $size))
        ->buttonStyle(ButtonStyle::plain)->background($this->hoveredTabAction === $key ? Color::primary->opacity(0.08) : Color::clear)->cornerRadius(6)
        ->onHover(function (bool $inside) use ($key) { if ($inside) { $this->hoveredTabAction = $key; } elseif ($this->hoveredTabAction === $key) { $this->hoveredTabAction = null; } })
        ->accessibilityLabel($label)->help($label)->id($key);
    // Nook v1.7 SidebarWidth.standard: four 55pt tiles, 8pt gaps/insets.
    // Browser-specific width; framework default HIG sidebar is unchanged.
    $sidebarWidth = $this->sidebarWidth;
    $spaceTheme = $this->activeTheme();
    $dark = $spaceTheme !== null ? $spaceTheme->effectiveDark(App::theme()->dark) : App::theme()->dark;
    $themeStops = $spaceTheme?->stops($dark, $this->window?->isFocused() ?? true) ?? [];
    $folderTint = $spaceTheme !== null ? Color::rgb($spaceTheme->accent()) : Color::accentColor;
    $trackPin = function (string $key, float $h) use ($sidebarWidth): \MyPHP\UI\Declarative\View {
        return Representable(function (\MyPHP\UI\Context $c) use ($key, $h, $sidebarWidth): void {
            $n = $c->box(0, 0, 0);
            if (($r = $c->runtime?->rectOf($n->id)) !== null) {
                $this->recordDropRect($key, [8.0, $r[1], max(1.0, $sidebarWidth - 16.0), $h]);
            }
        })->allowsHitTesting(false);
    };
    $inlineRename = fn(string $id, string $symbol, Color|MyPHP\UI\Declarative\ColorValue $tint, float $indent = 0) => HStack(spacing: 8)(
        Image(systemName: $symbol)->font(Font::system(14, Weight::medium))->foregroundStyle($tint)->frame(width: 16, height: 16),
        TextField('Rename', text: $this->renameDraft)->labelsHidden()->textFieldStyle(TextFieldStyle::plain)->font(Font::system(13, Weight::medium))
            ->selectAllOnAppear()->focused($this->renameFocused)->id('rename-' . $id)
            ->onSubmit(fn() => App::later(fn() => $this->commitRename()))
            ->onKeyPress(KeyEquivalent::escape, function () { App::later(fn() => $this->cancelRename()); return KeyPressResult::handled; })
            ->onChange(of: $this->renameFocused, action: fn() => $this->renameFocusChanged()),
    )->padding(Edge::horizontal, 10)->frame(maxWidth: INF, height: 36)->cornerRadius(12)->border($folderTint, 1.5)->padding(Edge::leading, $indent);
    $ordOutline = $this->ordinaryOutline();
    $ordAboveMap = []; $ordSeen = 0;
    foreach ($ordOutline as $oi) {
        if ($oi['type'] === 'tab') { $ordAboveMap[$oi['tab']['id']] = $ordSeen++; }
    }
    $ordSelCount = $this->selectedTabsCount();
    $renderSavedRow = function (array $entry) use ($savedMenu, $folderMenu, $rowAction, $folderTint, $inlineRename) {
        /** @var BrowserSavedRecord $row */
        $row = $entry['row']; $id = $row->savedId; $indent = $entry['depth'] * 20;
        $isDragging = $this->draggingRowId === $id;
        $targeted = $this->dropTargetFolderId === $id;
        if (BrowserSavedItems::isFolder($row->kind)) {
            $open = $entry['open']; $count = $entry['count']; $fHover = $this->hoveredFolderId === $id;
            if ($this->renamingId === $id) { return $inlineRename($id, $open ? 'folder.fill' : 'folder', $folderTint, $indent); }
            return HStack(spacing: 8)(
                Image(systemName: $open ? 'chevron.down' : 'chevron.right')->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::secondary->opacity(0.65))->frame(width: 10, height: 10),
                Image(systemName: $open ? 'folder.fill' : 'folder')->font(Font::system(14, Weight::medium))->foregroundStyle($folderTint)->frame(width: 16, height: 16),
                Text(verbatim: $row->title)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1),
                Spacer(),
                $fHover
                    ? Menu('Folder Actions', systemImage: 'ellipsis.circle.fill')(...$folderMenu($row))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Folder Actions')
                    : Text((string)$count)->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary->opacity(0.75)),
            )->padding(Edge::horizontal, 8)->frame(maxWidth: INF, height: 36, alignment: Alignment::leading)
                ->background($targeted ? Color::primary->opacity(0.14) : ($fHover ? Color::primary->opacity(0.05) : Color::clear))->cornerRadius(12)
                ->padding(Edge::leading, $indent)->opacity($isDragging ? 0.3 : 1)
                ->id('saved-row-' . $id)->onTapGesture(fn() => $this->openSaved($id))
                ->onHover(function (bool $inside) use ($id) {
                    if ($inside) { $this->hoveredFolderId = $id; }
                    elseif ($this->hoveredFolderId === $id) { $this->hoveredFolderId = null; }
                })
                ->gesture(DragGesture(minimumDistance: 4)
                    ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow($id, $v->translation->height, $v->startLocation->x, $v->startLocation->y))
                    ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow($id, $v->translation->height)))
                ->contextMenu(...$folderMenu($row));
        }
        $loaded = $this->savedLoaded($id);
        $title = $this->savedDisplayTitle($id); $icon = $this->savedDisplayIcon($id);
        if ($this->renamingId === $id) { return $inlineRename($id, 'globe', Color::secondary, $indent); }
        return Label($title, systemImage: $icon === null ? 'globe' : null, image: $icon)
            ->id('saved-row-' . $id)->tag($this->savedTag($id))->font(Font::system(13, Weight::medium))->tint(Color::secondary)
            ->frame(height: 36)->cornerRadius(12)->padding(Edge::leading, $indent)->opacity($isDragging ? 0.3 : ($loaded ? 1 : 0.55))
            ->sidebarTrailing(function (bool $hovered) use ($id, $title, $loaded, $rowAction) {
                if (!$hovered) {
                    if ($this->hoveredTabAction === 'close-' . $id || $this->hoveredTabAction === 'reset-' . $id) { $this->hoveredTabAction = null; }
                    return null;
                }
                return HStack(spacing: 0)(
                    $this->savedHasLeftHome($id) ? $rowAction('reset-' . $id, 'Reset to Pinned URL: ' . $title, 'arrow.uturn.backward', fn() => $this->resetSavedHome($id)) : null,
                    $rowAction('close-' . $id, ($loaded ? 'Unload: ' : 'Close: ') . $title, $loaded ? 'minus' : 'xmark', fn() => $this->closeSavedRow($id)),
                );
            })
            ->gesture(DragGesture(minimumDistance: 4)
                ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow($id, $v->translation->height, $v->startLocation->x, $v->startLocation->y))
                ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow($id, $v->translation->height)))
            ->contextMenu(...$savedMenu($row));
    };
    $sidebarHovered = $this->separatorHovered || ($this->window?->runtime !== null && $this->window->runtime->input->mouseInside
        && $this->window->runtime->input->mouseX >= 0 && $this->window->runtime->input->mouseX <= $sidebarWidth);
    $sidebar = ListView(selection: $this->tabs->selection)(
        Each($pinnedOutline, id: fn(array $entry) => $entry['row']->savedId)($renderSavedRow),
        // Nook SpaceSeparator: 14pt tall, full-width 1pt hairline; trailing "↓ Clear" shows whenever the pointer is over the sidebar and inactive ordinary tabs exist.
        HStack(spacing: 6)(
            Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
            $sidebarHovered && $this->clearableOrdinaryTabs() !== [] ? Button(action: fn() => App::later(fn() => $this->clearInactiveOrdinaryTabs()), label: HStack(spacing: 3)(
                Image(systemName: 'arrow.down')->font(Font::system(10, Weight::medium)),
                Text('Clear')->font(Font::system(11, Weight::medium)),
            )->foregroundStyle($this->clearHovered ? Color::primary : Color::secondary->opacity(0.75)))
                ->buttonStyle(ButtonStyle::plain)->onHover(fn(bool $inside) => $this->clearHovered = $inside)->help('Clear Inactive Tabs') : null,
        )->padding(Edge::horizontal, 8)->frame(maxWidth: INF, height: 14)
            ->onHover(fn(bool $inside) => $this->separatorHovered = $inside),
        // Nook SpaceView: when Pinned is empty during a drag, reuse the New Tab slot in-place so the tab list never shifts.
        $pinnedOutline === [] && !$this->isPrivate() && $this->draggingRowId !== null
            ? HStack(spacing: 0)(
                Canvas(static function (GraphicsContext $g, CGSize $s): void {
                    if ($s->width <= 2 || $s->height <= 2) { return; }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke($p, with: Color::primary->opacity(0.4), lineWidth: 1);
                })->frame(maxWidth: INF, height: 36),
                $trackPin('new-tab', 36.0),
            )->background($this->dropTargetSection === 'pinned' ? Color::primary->opacity(0.08) : Color::clear)->cornerRadius(12)
                ->padding(Edge::vertical, 2)->allowsHitTesting(false)
            : Button(action: fn() => App::later(fn() => $this->openTab()), label: HStack(spacing: 8)(
                Image(systemName: 'plus')->font(Font::system(16, Weight::medium)), Text('New Tab')->font(Font::system(13, Weight::medium)), Spacer(),
                $this->newTabHovered ? Text('⌘T')->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary) : null,
                $trackPin('new-tab', 36.0),
            )->padding(Edge::horizontal, 8)->frame(maxWidth: INF, height: 36, alignment: Alignment::leading))
                ->foregroundStyle(Color::secondary)->buttonStyle(ButtonStyle::plain)->background(Color::primary->opacity($this->newTabHovered ? 0.045 : 0))->cornerRadius(8)
                ->padding(Edge::vertical, 2)->onHover(fn(bool $inside) => $this->newTabHovered = $inside)->help('New Tab')
                ->contextMenu($this->isPrivate() ? null : Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder()))),
        Each($this->spaceNotes(), id: 'noteId')(fn(\AgcBrowser\BrowserNoteRecord $n) => HStack(spacing: 8)(
            Image(systemName: $n->kind === \AgcBrowser\BrowserNoteRecord::EASEL ? 'rectangle.on.rectangle.angled' : 'doc.text')
                ->font(Font::system(13, Weight::medium))->foregroundStyle($folderTint)->frame(width: 16, height: 16),
            Text(verbatim: $n->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
            Spacer(),
        )->padding(Edge::horizontal, 8)->frame(maxWidth: INF, height: 34, alignment: Alignment::leading)
            ->background($this->activeNoteId === $n->noteId ? Color::primary->opacity(0.1) : Color::clear)->cornerRadius(10)
            ->onTapGesture(fn() => $this->openNote($n->noteId))
            ->contextMenu(Button('Delete', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->deleteNote($n->noteId))))),
        Each($ordOutline, id: 'key')(function (array $item) use ($renderSavedRow, $rowAction, $addToFolderMenu, $inlineRename, $folderTint, $ordAboveMap, $ordSelCount) {
            if ($item['type'] === 'saved') { return $renderSavedRow($item['entry']); }
            $row = $item['tab'];
            if ($this->renamingId === $row['id']) { return $inlineRename($row['id'], 'globe', Color::secondary); }
            $id = $row['id']; $isDragging = $this->draggingRowId === $id;
            $multiSelected = isset($this->selectedTabIds[$id]);
            $selCount = $ordSelCount;
            $batchActive = $multiSelected && $selCount > 1;
            $aboveCount = $ordAboveMap[$id] ?? 0;
            $rowView = Label($this->tabLabel($row), systemImage: $row['favicon'] === null ? 'globe' : null, image: $row['favicon'])
                ->id('ord-row-' . $id)->tag($id)->font(Font::system(13, Weight::medium))->tint(Color::secondary)->frame(height: 36)->cornerRadius(12)
                ->opacity($isDragging ? 0.3 : ($row['showWeb'] ? 1 : 0.55))
                ->sidebarTrailing(function (bool $hovered) use ($row, $rowAction) {
                    $key = 'close-' . $row['id'];
                    if (!$hovered) { if ($this->hoveredTabAction === $key) { $this->hoveredTabAction = null; } return null; }
                    return $rowAction($key, 'Close: ' . $row['title'], 'xmark', fn() => $this->closeTab($row['id']));
                })
                ->gesture(DragGesture(minimumDistance: 4)
                    ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragOrdinaryTab($id, $v->translation->height, $v->startLocation->x, $v->startLocation->y))
                    ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->reorderOrdinaryTab($id, $v->translation->height)))
                ->contextMenu(
                    $batchActive && !$this->isPrivate() ? Button("Pin {$selCount} Selected Tabs", systemImage: 'pin', action: fn() => App::later(fn() => $this->pinSelectedTabs())) : null,
                    $batchActive ? Button("Unload {$selCount} Selected Tabs", systemImage: 'moon.zzz', action: fn() => App::later(fn() => $this->unloadSelectedTabs())) : null,
                    $batchActive ? Button("Close {$selCount} Selected Tabs", systemImage: 'xmark', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->closeSelectedTabs())) : null,
                    $batchActive ? Button('Clear Selection', action: fn() => App::later(fn() => $this->clearTabSelection())) : null,
                    !$batchActive && !$this->isPrivate() ? Button('Add to Favorites', action: fn() => App::later(fn() => $this->pinTab($row['id'], BrowserSavedItems::FAVORITE))) : null,
                    !$batchActive && !$this->isPrivate() ? Button('Pin to Space', action: fn() => App::later(fn() => $this->pinTab($row['id'], BrowserSavedItems::PINNED))) : null,
                    !$batchActive && !$this->isPrivate() ? $addToFolderMenu(fn(string $fid) => $this->pinTab($row['id'], BrowserSavedItems::PINNED, $fid)) : null,
                    !$batchActive && !$this->isPrivate() ? Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder())) : null,
                    !$batchActive ? Button('Rename', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename($row['id'], $row['customTitle'] ?? $row['title']))) : null,
                    !$batchActive ? Button('Tidy Tab Title', systemImage: 'sparkles', action: fn() => App::later(fn() => $this->tidyTabTitle($row['id']))) : null,
                    !$batchActive && ($row['customTitle'] ?? null) !== null ? Button('Reset Tab Name', systemImage: 'arrow.uturn.backward', action: fn() => App::later(fn() => $this->resetTabName($row['id']))) : null,
                    Button($multiSelected ? 'Deselect Tab' : 'Select Tab', systemImage: $multiSelected ? 'checkmark.circle.fill' : 'circle', action: fn() => App::later(fn() => $this->toggleTabSelection($row['id']))),
                    !$batchActive && $this->tabs->selection !== '' && $this->tabs->selection !== $row['id'] && !$this->isInSplit($row['id']) ? Button('Open in Split View', systemImage: 'rectangle.split.2x1', action: fn() => App::later(fn() => $this->enterSplit($row['id'], 'right'))) : null,
                    !$batchActive && $this->isInSplit($row['id']) ? Button('Swap Split Panes', systemImage: 'arrow.left.arrow.right', action: fn() => App::later(fn() => $this->swapSplitPanes())) : null,
                    !$batchActive && $this->isInSplit($row['id']) ? Button('Exit Split View', systemImage: 'rectangle', action: fn() => App::later(fn() => $this->exitSplit())) : null,
                    !$batchActive && !$this->isPrivate() && $row['url'] !== 'about:blank' ? Button('Archive Tab', systemImage: 'archivebox', action: fn() => App::later(fn() => $this->archiveTab($row['id']))) : null,
                    !$batchActive && $row['showWeb'] ? Button(($row['muted'] ?? false) ? 'Unmute Tab' : 'Mute Tab', systemImage: ($row['muted'] ?? false) ? 'speaker.wave.2' : 'speaker.slash', action: fn() => App::later(fn() => $this->toggleTabMute($row['id']))) : null,
                    !$batchActive && $row['showWeb'] ? Button('Unload Tab', action: fn() => App::later(fn() => $this->unloadTab($row['id']))) : null,
                    !$batchActive && $aboveCount > 0 ? Button("Close Tabs Above ({$aboveCount})", action: fn() => App::later(fn() => $this->closeTabsAbove($row['id']))) : null,
                    !$batchActive ? Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($row['id']))) : null);
            if ($multiSelected) {
                $rowView->overlay(RoundedRectangle(cornerRadius: 12)->stroke($folderTint, 1.5)->allowsHitTesting(false));
            }
            return $rowView;
        }),
    )->navigationSplitViewColumnWidth($sidebarWidth)->toolbar(...($sidebarVisible ? $navigation() : []))
        ->offset(x: $this->spaceSwipeOffset)
        ->onScrollWheel(fn(float $dx, float $dy, bool $precise, bool $momentum, int $phase = 0) => $this->handleSidebarScroll($dx, $dy, $precise, $momentum, $phase));
    $favoriteGrid = function () use ($favorites, $savedMenu, $sidebarWidth, $spaceTheme, $themeStops, $dark, $rowAction, $folderTint) {
        $anyDrag = $this->draggingRowId !== null;
        $favTargeted = $this->dropTargetSection === 'favorite';
        if ($favorites === []) {
            if ($this->isPrivate()) { return null; }
            return VStack(spacing: 8)(
                Image(systemName: 'star.circle.fill')->font(Font::system(20, Weight::regular))->foregroundStyle($favTargeted ? Color::primary : Color::secondary),
                VStack(spacing: 2)(
                    Text('Drag to add Favorites')->font(Font::system(13, Weight::semibold))->foregroundStyle($favTargeted ? Color::primary : Color::secondary),
                    Text("Favorites keep your most\nused sites and apps close")->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary->opacity(0.65))->multilineTextAlignment(TextAlignment::center),
                ),
            )->padding(Edge::vertical, 16)->padding(Edge::horizontal, 12)->frame(maxWidth: INF)
                ->background($favTargeted ? Color::primary->opacity(0.1) : ($anyDrag ? Color::primary->opacity(0.05) : Color::clear))->cornerRadius(12)
                ->overlay(Canvas(static function (GraphicsContext $g, CGSize $s) use ($favTargeted, $anyDrag): void {
                    if ($s->width <= 2 || $s->height <= 2) { return; }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke($p, with: $favTargeted ? Color::primary->opacity(0.5) : ($anyDrag ? Color::primary->opacity(0.4) : Color::secondary->opacity(0.3)), lineWidth: 1);
                })->allowsHitTesting(false));
        }
        // Nook PinnedGrid: live preview inserts a placeholder slot or reorders tiles in-place,
        // dynamically expanding 1 -> 2 -> 3 -> 4 columns side-by-side before drop.
        $displayItems = $this->favoriteGridItems($favorites);
        $favOrderKey = implode(',', array_column($displayItems, 'id'));
        // NookDesign.Motion.spring = Animation.snappy(duration: 0.3)
        $favSpring = new \MyPHP\UI\Animation(spring: new \MyPHP\UI\SpringOptions(0.3, 0.15));
        $width = $sidebarWidth - 2 * 8; $columns = min(4, count($displayItems), max(1, (int)floor(($width + 8) / (48 + 8))));
        $height = ceil(count($displayItems) / $columns) * 48 + (ceil(count($displayItems) / $columns) - 1) * 8;
        $fill = $spaceTheme === null ? Color::primary->opacity(0.045) : Color::rgb(\MyPHP\UI\Theme::mix($themeStops[0], $dark ? 0xffffff : 0, $dark ? 0.07 : 0.054));
        $selectedRGB = $spaceTheme === null ? 0 : \MyPHP\UI\Theme::mix($themeStops[0], 0xffffff, $dark ? 0.18 : 0.36);
        $hoverFill = $spaceTheme === null ? Color::primary->opacity(0.08) : Color::rgb(\MyPHP\UI\Theme::mix($themeStops[0], $dark ? 0xffffff : $selectedRGB, $dark ? 0.12 : 0.5));
        $focused = $this->window?->isFocused() ?? true;
        $selected = $spaceTheme === null ? Color::secondarySystemBackground : Color::white->opacity(($dark ? 0.45 : 0.8) * ($focused ? 1 : 0.5));
        $edge = $spaceTheme === null ? Color::primary->opacity(0.08) : Color::rgb(\MyPHP\UI\Theme::mix($selectedRGB, $dark ? 0xffffff : 0, $dark ? 0.14 : 0.2), $focused ? 1 : 0.2);
        $grid = LazyVGrid(columns: array_fill(0, $columns, GridItem::flexible(minimum: 48)), spacing: 8)(
            Each($displayItems, id: 'id')(function (array $entry) use ($savedMenu, $rowAction, $fill, $hoverFill, $selected, $edge, $folderTint, $favSpring, $favOrderKey) {
                if ($entry['row'] === null) {
                    return RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.1))
                        ->frame(maxWidth: INF, height: 48)->id('fav-tile-placeholder')
                        ->transition(\MyPHP\UI\Declarative\AnyTransition::scale(0.85))
                        ->animation($favSpring, value: $favOrderKey)->allowsHitTesting(false);
                }
                /** @var BrowserSavedRecord $row */
                $row = $entry['row'];
                $id = $row->savedId; $title = $this->savedDisplayTitle($id); $active = $this->savedActive($id); $hover = $this->hoveredFavorite === $id;
                $icon = $this->savedDisplayIcon($id);
                $isDragging = $this->draggingRowId === $id;
                $tile = Button(action: fn() => App::later(fn() => $this->openSaved($id)), label:
                    ($icon !== null ? Image($icon)->resizable()->scaledToFit() : Image(systemName: 'globe')->font(Font::system(17))->foregroundStyle(Color::secondary))
                        ->frame(width: 20, height: 20)->opacity($this->savedLoaded($id) ? 1 : 0.55))
                    ->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, height: 48)->background($active ? $selected : ($hover ? $hoverFill : $fill))->cornerRadius(12)->opacity($isDragging ? 0.3 : 1)
                    ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($active ? $edge : Color::clear, lineWidth: 2)->allowsHitTesting(false))
                    ->id('fav-tile-' . $id)->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())->animation($favSpring, value: $favOrderKey)
                    ->accessibilityLabel($title)->help($title)->contextMenu(...$savedMenu($row))
                    ->gesture(DragGesture(minimumDistance: 4)
                        ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragFavorite($id, $v->translation->width, $v->translation->height, $v->startLocation->x, $v->startLocation->y))
                        ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->reorderFavorite($id, $v->translation->width, $v->translation->height)))
                    ->onHover(function (bool $inside) use ($id) {
                        if ($inside) { $this->hoveredFavorite = $id; }
                        elseif ($this->hoveredFavorite === $id) { $this->hoveredFavorite = null; if ($this->hoveredTabAction === 'tile-reset-' . $id) { $this->hoveredTabAction = null; } }
                    });
                if ($hover && $this->savedHasLeftHome($id)) {
                    $tile->overlay($rowAction('tile-reset-' . $id, 'Reset to Pinned URL: ' . $title, 'arrow.uturn.backward', fn() => $this->resetSavedHome($id), 14)->padding(2), Alignment::topTrailing);
                }
                return $tile;
            }),
        )->frame(height: $height)->id('fav-grid')->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())->animation($favSpring, value: $favOrderKey);
        // Beyond three tile rows, scroll the dock so tabs stay reachable
        // even at the minimum window height.
        $maxHeight = 3 * 48 + 2 * 8;
        return $height > $maxHeight ? ScrollView()($grid)->frame(height: $maxHeight) : $grid;
    };
    if ($sidebarVisible) {
        $addrFill = $dark ? Color::white->opacity($this->addressHovered ? 0.15 : 0.10) : Color::black->opacity(0.08);
        $hasPinned = $allPinnedOutline !== [];
        $spaceDotColor = $spaceTheme !== null ? Color::rgb($spaceTheme->accent()) : Color::accentColor;
        $spaceLeading = ($this->spaceHeaderHovered && $hasPinned)
            ? Image(systemName: $pinnedCollapsed ? 'chevron.right' : 'chevron.down')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16)
            : ($this->spaceIcon() === 'circle.fill'
                ? Circle()->fill($spaceDotColor)->frame(width: 6, height: 6)->frame(width: 16, height: 16)
                : Image(systemName: $this->spaceIcon())->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16));
        $sidebar->safeAreaInset(Edge::top, content: fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
            HStack(spacing: 4)(
                Button(action: fn() => $this->focusAddress(), label: HStack(spacing: 6)(
                        $displayAddress['host'] === '' ? Image(systemName: 'magnifyingglass')->font(Font::system(11.5, Weight::regular))->foregroundStyle(Color::secondary) : null,
                        $displayAddress['insecure'] ? Image(systemName: 'lock.open.fill')->foregroundStyle(Color::secondary)->frame(width: 13, height: 13) : null,
                        $displayAddress['host'] === '' ? Text('Search or Enter URL…')->foregroundStyle(Color::secondary)->lineLimit(1)
                            : HStack(spacing: 0)(
                                Text(verbatim: $displayAddress['host'])->lineLimit(1)->truncationMode(TruncationMode::head)->layoutPriority(1),
                                $displayAddress['path'] === '' ? null : Text(verbatim: $displayAddress['path'])->lineLimit(1)->foregroundStyle(Color::secondary),
                            ),
                        Spacer(),
                    ))->font(Font::system(12, Weight::medium))->buttonStyle(ButtonStyle::plain)->pointerStyle(\MyPHP\UI\Cursor::Text)->frame(maxWidth: INF, height: 32, alignment: Alignment::leading)->accessibilityLabel('Address')->help('Search or enter address'),
                !$this->addressFocused && ($this->addressHovered || $this->siteSettingsVisible) && $this->currentHost() !== '' ? Button(action: fn() => App::later(fn() => $this->toggleSiteSettings()),
                    label: Label('Site Settings', systemImage: 'switch.2'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Site Settings') : null,
                Each(array_slice(array_values(array_filter($this->extensionsForCurrentProfile(), static fn(array $e) => $e['enabled'])), 0, 4), id: 'id')(fn(array $ext) => Button(
                    action: fn() => App::later(fn() => $this->openExtensionPopup($ext['id'])),
                    label: Label($ext['name'], systemImage: 'puzzlepiece.extension'),
                )->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help($ext['name'])),
                !$this->addressFocused && $this->addressHovered && $displayAddress['host'] !== '' ? Button(action: fn() => App::later(fn() => $this->copyCurrentURL()),
                    label: Label('Copy Link', systemImage: $this->copiedLinkBadge ? 'checkmark' : 'link'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Copy Link') : null,
                $trackPin('address-bar', 36.0),
            )->padding(Edge::horizontal, 10)->frame(height: 36)->background($addrFill)->cornerRadius(12)
                ->overlay(GeometryReader(function (GeometryProxy $g): ?\MyPHP\UI\Declarative\View {
                    if (!$this->loadingBarVisible) { return null; }
                    $bw = max(8.0, $g->size[0] * max(0.0, min(1.0, $this->loadingProgress)));
                    return HStack(spacing: 0)(
                        Rectangle()->fill(LinearGradient([Color::accentColor->opacity(0.85), Color::cyan->opacity(0.6)], UnitPoint::leading, UnitPoint::trailing))
                            ->frame(width: $bw, height: 2.5),
                        Spacer(),
                    )->frame(maxWidth: INF, height: 2.5)->id('loading-progress-bar');
                })->frame(maxWidth: INF, height: 2.5)->allowsHitTesting(false), Alignment::bottomLeading)
                ->clipShape(RoundedRectangle(cornerRadius: 12))
                ->onHover(fn(bool $inside) => $this->addressHovered = $inside)->id('address-bar'),
            $favoriteGrid(),
            ZStack(alignment: Alignment::topLeading)(
                HStack(spacing: 0)(
                $trackPin('space-title', 36.0),
                HStack(spacing: 8)(
                    $spaceLeading,
                    Text(verbatim: $this->spaceName())->font(Font::system(13, Weight::semibold))->foregroundStyle(Color::primary)->lineLimit(1),
                    Spacer(),
                )->frame(maxWidth: INF, height: 36, alignment: Alignment::leading)->onTapGesture(fn() => $this->togglePinnedCollapsed())
                    ->help($this->isPrivate() ? 'Private Browsing' : ($hasPinned ? 'Click to fold pinned tabs · Profile: ' . $this->profiles->name($this->activeProfile()) : 'Profile: ' . $this->profiles->name($this->activeProfile()))),
                $this->isPrivate() || !$this->spaceHeaderHovered ? null : Menu('Space Actions', systemImage: 'ellipsis')(
                    Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder())),
                    Button('Edit Theme Color…', systemImage: 'paintpalette', action: fn() => $this->openThemeEditor()),
                    Button('Rename Space…', action: fn() => App::later(fn() => App::go($this->renameCurrentSpace(...)))),
                    Menu('Space Icon')(Each(array_keys(BrowserSpaces::ICONS))(fn(string $symbol) => Button(BrowserSpaces::ICONS[$symbol], systemImage: $symbol,
                        action: fn() => App::later(fn() => $this->setSpaceIcon($spaceId, $symbol))))),
                    Button('Delete Space…', action: fn() => App::later(fn() => App::go($this->deleteCurrentSpace(...))))->disabled(count($this->spaces->items) <= 1),
                )->labelStyle(LabelStyle::iconOnly)->help('Space Actions'),
            )->padding(Edge::horizontal, 8)->frame(height: 36)->background($this->spaceHeaderHovered || $this->dropTargetSection === 'space-title' ? Color::primary->opacity(0.06) : Color::clear)->cornerRadius(12)
                ->onHover(fn(bool $inside) => $this->spaceHeaderHovered = $inside)
                ->contextMenu(
                    $this->isPrivate() ? null : Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(fn() => $this->createFolder())),
                    $this->isPrivate() ? null : Button('Edit Theme Color…', systemImage: 'paintpalette', action: fn() => $this->openThemeEditor()),
                )->id('space-header')->offset(x: $this->spaceSwipeOffset),
            )->frame(maxWidth: INF, height: 36, alignment: Alignment::topLeading)->clipShape(RoundedRectangle(cornerRadius: 0)),
        )->padding(Edge::horizontal, 8)->padding(Edge::bottom, 2));
    }
    $blockedUrl = $tab['blockedUrl'] ?? null;
    $blockedHost = $blockedUrl !== null ? ((string)(parse_url($blockedUrl, PHP_URL_HOST) ?? $blockedUrl)) : '';
    $blockedPageView = $blockedUrl === null ? null : VStack(spacing: 16)(
        Spacer(),
        Image(systemName: 'hand.raised.fill')->font(Font::system(40, Weight::regular))->foregroundStyle(Color::orange),
        VStack(spacing: 6)(
            Text('AGC Browser blocked this page')->font(Font::title2)->bold(),
            Text(verbatim: "{$blockedHost} is on the ad & tracker blocklist.")->font(Font::body)->foregroundStyle(Color::secondary)->multilineTextAlignment(TextAlignment::center),
        )->frame(maxWidth: 420),
        HStack(spacing: 10)(
            Button('Continue to ' . $blockedHost, action: fn() => App::later(fn() => $this->continueBlockedPage($tab['id'])))->buttonStyle(ButtonStyle::bordered),
            Button(($tab['url'] ?? 'about:blank') !== 'about:blank' ? 'Go Back' : 'Close', action: fn() => App::later(fn() => $this->leaveBlockedPage($tab['id'])))->buttonStyle(ButtonStyle::borderedProminent),
        ),
        Spacer(),
    )->padding(32)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('blocked-page-view');
    $loadError = $tab['loadError'] ?? null;
    $loadErrorView = $loadError === null ? null : VStack(spacing: 16)(
        Spacer(),
        Image(systemName: match ($loadError['kind']) {
            'offline' => 'wifi.slash',
            'certificate' => 'lock.slash.fill',
            'hostNotFound' => 'globe.badge.chevron.backward',
            default => 'exclamationmark.triangle',
        })->font(Font::system(40, Weight::regular))
            ->foregroundStyle($loadError['kind'] === 'certificate' ? Color::red : Color::secondary),
        VStack(spacing: 6)(
            Text(verbatim: $loadError['title'])->font(Font::title2)->bold(),
            Text(verbatim: $loadError['message'])->font(Font::body)->foregroundStyle(Color::secondary)->multilineTextAlignment(TextAlignment::center),
            Text(verbatim: $loadError['host'] . ' · Error ' . $loadError['code'])->font(Font::caption)->foregroundStyle(Color::secondary->opacity(0.75)),
        )->frame(maxWidth: 420),
        HStack(spacing: 10)(
            ($tab['url'] ?? 'about:blank') !== 'about:blank'
                ? Button('Go Back', action: fn() => App::later(fn() => $this->leaveFailedLoad($tab['id'])))->buttonStyle(ButtonStyle::bordered)
                : null,
            Button('Try Again', action: fn() => App::later(fn() => $this->retryFailedLoad($tab['id'])))->buttonStyle(ButtonStyle::borderedProminent),
        ),
        Spacer(),
    )->padding(32)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('load-error-view');
    $renderPane = function (string $paneId, string $side) use ($folderTint) {
        $pTab = $this->tabs->items[$paneId] ?? null;
        if ($pTab === null) { return RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.05))->frame(maxWidth: INF, maxHeight: INF); }
        $pWeb = $this->viewForTab($paneId);
        $pErr = $pTab['loadError'] ?? null;
        $focused = $this->tabs->selection === $paneId;
        $pHost = (string)(parse_url($pTab['pendingUrl'] ?? $pTab['url'], PHP_URL_HOST) ?? '');
        $body = $pErr !== null
            ? VStack(spacing: 12)(
                Spacer(),
                Text(verbatim: $pErr['title'])->font(Font::headline),
                Text(verbatim: $pErr['message'])->font(Font::caption)->foregroundStyle(Color::secondary)->multilineTextAlignment(TextAlignment::center),
                Button('Try Again', action: fn() => App::later(fn() => $this->retryFailedLoad($paneId)))->buttonStyle(ButtonStyle::borderedProminent),
                Spacer(),
            )->padding(20)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)
            : ($pWeb !== null && ($pTab['showWeb'] ?? false)
                ? WebView($pWeb)->frame(maxWidth: INF, maxHeight: INF)->id('split-web-' . $paneId)
                : VStack(spacing: 8)(
                    Spacer(),
                    Text(verbatim: $this->tabLabel($pTab))->font(Font::headline),
                    $pHost !== '' ? Text(verbatim: $pHost)->font(Font::caption)->foregroundStyle(Color::secondary) : null,
                    Spacer(),
                )->frame(maxWidth: INF, maxHeight: INF)->background(Color::primary->opacity(0.04)));
        return VStack(spacing: 0)(
            HStack(spacing: 6)(
                Circle()->fill($focused ? $folderTint : Color::secondary->opacity(0.3))->frame(width: 6, height: 6),
                Text(verbatim: $this->tabLabel($pTab))->font(Font::system(11, Weight::semibold))->lineLimit(1),
                $pHost !== '' ? Text(verbatim: $pHost)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1) : null,
                Spacer(),
                $side === 'right' ? Button(action: fn() => App::later(fn() => $this->swapSplitPanes()), label: Label('Swap Panes', systemImage: 'arrow.left.arrow.right'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Swap Split Panes') : null,
                Button(action: fn() => App::later(fn() => $this->exitSplit($side === 'left' ? 'right' : 'left')), label: Label('Close Split Pane', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close Pane'),
            )->padding(Edge::horizontal, 10)->frame(height: 28)->background(Color::primary->opacity($focused ? 0.08 : 0.03))
                ->onTapGesture(function () use ($paneId): void { $this->tabs->selection = $paneId; $this->selectionChanged(); }),
            $body,
        )->frame(maxWidth: INF, maxHeight: INF)->cornerRadius(12)
            ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($focused ? $folderTint->opacity(0.55) : Color::primary->opacity(0.08), $focused ? 1.5 : 1)->allowsHitTesting(false))
            ->id('split-pane-' . $side);
    };
    $activeNote = $this->activeNote();
    $noteOrEaselView = $activeNote === null ? null : ($activeNote->kind === \AgcBrowser\BrowserNoteRecord::EASEL
        ? VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            HStack(spacing: 8)(
                Image(systemName: 'rectangle.on.rectangle.angled')->font(Font::system(16))->foregroundStyle($folderTint),
                TextField('Easel Title', text: $this->noteDraftTitle)->labelsHidden()->font(Font::title3)->frame(maxWidth: INF),
                Button('Save Title', action: fn() => $this->saveActiveNote())->buttonStyle(ButtonStyle::bordered),
                Button('Close', action: fn() => $this->closeNote())->buttonStyle(ButtonStyle::borderless),
            ),
            HStack(spacing: 8)(
                TextField('Card title', text: $this->easelCardTitle)->labelsHidden()->frame(width: 160),
                TextField('Card note or URL…', text: $this->easelCardText)->labelsHidden()->frame(maxWidth: INF),
                Button('Add Card', systemImage: 'plus', action: fn() => $this->addCardToActiveEasel($this->easelCardTitle, $this->easelCardText))->buttonStyle(ButtonStyle::borderedProminent),
            ),
            ScrollView()(LazyVGrid(columns: [GridItem::flexible(minimum: 200), GridItem::flexible(minimum: 200)], spacing: 12)(
                Each($activeNote->easelCards(), id: 'id')(fn(array $card) => VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                    HStack()(
                        Text(verbatim: $card['title'])->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => $this->removeCardFromActiveEasel($card['id']), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                    ),
                    Text(verbatim: $card['text'])->font(Font::system(12))->foregroundStyle(Color::secondary),
                    $card['url'] !== '' ? Button('Open Link', action: fn() => App::later(fn() => $this->openTab($card['url'], true)))->buttonStyle(ButtonStyle::borderless)->font(Font::caption) : null,
                )->padding(12)->frame(maxWidth: INF, alignment: Alignment::topLeading)->background(Color::secondarySystemBackground)->cornerRadius(12)
                    ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.1), 1)->allowsHitTesting(false))),
            ))->frame(maxWidth: INF, maxHeight: INF),
        )->padding(20)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('easel-canvas-view')
        : VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            HStack(spacing: 8)(
                Image(systemName: 'doc.text')->font(Font::system(16))->foregroundStyle($folderTint),
                TextField('Note Title', text: $this->noteDraftTitle)->labelsHidden()->font(Font::title3)->frame(maxWidth: INF),
                Button('Save Note', action: fn() => $this->saveActiveNote())->buttonStyle(ButtonStyle::borderedProminent),
                Button('Close', action: fn() => $this->closeNote())->buttonStyle(ButtonStyle::borderless),
            ),
            TextField('Write your note here…', text: $this->noteDraftBody)->labelsHidden()->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading),
        )->padding(20)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('note-editor-view'));
    $showSplit = $this->isSplit() && $tab !== null && $this->isInSplit($tab['id']);
    $detail = ($noteOrEaselView !== null
            ? $noteOrEaselView
            : ($showSplit
            ? GeometryReader(function (GeometryProxy $g) use ($renderPane, $folderTint) {
                $totalW = max(120.0, $g->size[0] - 24.0);
                $leftW = max(80.0, ($totalW - 8.0) * $this->splitFraction);
                $rightW = max(80.0, ($totalW - 8.0) - $leftW);
                return HStack(spacing: 0)(
                    $renderPane((string)$this->splitLeftId, 'left')->frame(width: $leftW, maxHeight: INF),
                    Rectangle()->fill(Color::clear)->frame(width: 8, maxHeight: INF)
                        ->overlay(RoundedRectangle(cornerRadius: 2)->fill($this->splitDividerHovered ? $folderTint : Color::primary->opacity(0.14))->frame(width: 3, height: 48)->allowsHitTesting(false))
                        ->pointerStyle(\MyPHP\UI\Cursor::ResizeColumn)
                        ->onHover(fn(bool $inside) => $this->splitDividerHovered = $inside)
                        ->gesture(DragGesture(minimumDistance: 2)
                            ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->resizeSplit($v->translation->width, $totalW))
                            ->onEnded(fn() => $this->finishSplitResize()))
                        ->onTapGesture(fn() => $this->resetSplitFraction(), count: 2)
                        ->id('split-divider'),
                    $renderPane((string)$this->splitRightId, 'right')->frame(width: $rightW, maxHeight: INF),
                )->padding(8)->frame(maxWidth: INF, maxHeight: INF)->id('split-view');
            })->frame(maxWidth: INF, maxHeight: INF)
            : ($blockedPageView !== null
            ? $blockedPageView
            : ($loadErrorView !== null
            ? $loadErrorView
            : ($web === null || !($tab['showWeb'] ?? false)
            ? ($this->isPrivate()
                ? ContentUnavailableView('Private Browsing', systemImage: 'eye.slash', description: 'Website storage is temporary and separate from regular windows. Saved downloads and external records may remain.')
                : RoundedRectangle(cornerRadius: 14)->fill(Color::primary->opacity(0.06))->padding(8)->frame(maxWidth: INF, maxHeight: INF))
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
                    !$this->isPrivate() && $this->aiAssistantEnabled && trim($this->find->query) !== ''
                        ? Button('Ask AI', systemImage: 'sparkles', action: fn() => App::later(fn() => $this->askOnPage()))->buttonStyle(ButtonStyle::bordered)->disabled($this->find->asking)
                        : null,
                    Button(action: fn() => App::later(fn() => $this->closeFind()), label: Label('Close Find', systemImage: 'xmark'))->help('Close Find'),
                )->padding(8)->buttonStyle(ButtonStyle::borderless)->labelStyle(LabelStyle::iconOnly)->id('find-bar') : null,
                $this->find->visible && $this->find->askAnswer !== '' ? HStack(spacing: 8)(
                    Image(systemName: 'sparkles')->font(Font::system(12, Weight::semibold))->foregroundStyle($folderTint),
                    Text(verbatim: $this->find->askAnswer)->font(Font::system(12))->frame(maxWidth: INF, alignment: Alignment::leading),
                    Button(action: fn() => $this->find->askAnswer = '', label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                )->padding(10)->background(Color::secondarySystemBackground)->cornerRadius(10)->padding(Edge::horizontal, 12)->id('ask-on-page-card') : null,
                WebView($web)->cornerRadius(14)->padding(8)->frame(maxWidth: INF, maxHeight: INF)->id('page'),
                $this->isCurrentPagePdf() ? HStack(spacing: 6)(
                    Spacer(),
                    HStack(spacing: 4)(
                        Button(action: fn() => App::later(fn() => $this->zoom(-1)), label: Label('Zoom Out', systemImage: 'minus.magnifyingglass'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Zoom Out'),
                        Button(action: fn() => App::later(fn() => $this->zoom(1)), label: Label('Zoom In', systemImage: 'plus.magnifyingglass'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Zoom In'),
                        Button(action: fn() => App::later(fn() => $this->printCurrentPage()), label: Label('Print PDF', systemImage: 'printer'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Print PDF'),
                    )->padding(Edge::horizontal, 8)->padding(Edge::vertical, 4)->background(Color::secondarySystemBackground)->cornerRadius(10)
                        ->overlay(RoundedRectangle(cornerRadius: 10)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                        ->id('pdf-controls-bar'),
                )->padding(Edge::horizontal, 16)->padding(Edge::bottom, 8) : null,
            ))))))->id($activeNote !== null ? 'note:' . $activeNote->noteId : ($showSplit ? 'split:' . $this->splitLeftId . ':' . $this->splitRightId : ($tab['id'] ?? 'empty')))
        ->toolbarVisibility($sidebarVisible ? Visibility::hidden : Visibility::visible, for: ToolbarPlacement::navigationBar)
        ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error);
    if (!$sidebarVisible) {
        $miniAdopt = $this->miniMode ? [Button('Open in Space', systemImage: 'arrow.up.forward.square', action: fn() => App::later(fn() => $this->adoptMiniIntoSpace()))->help('Open in Space')] : [];
        $detail->navigationTitle($tab['title'] ?? 'AGC Browser')->toolbar(...[...$navigation(), ...$miniAdopt, Button(action: fn() => $this->openCommandBar(), label: Label('Address', systemImage: 'magnifyingglass'))->help('Search or Enter URL'),
            Button(action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null, label: Label('Close Tab', systemImage: 'xmark'))->disabled($tab === null)->help('Close Tab')]);
    }
    $shell = NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail)
        ->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged())
        ->onChange(of: $this->addressFocused, action: fn() => $this->addressFocusChanged())
        ->bottomAccessory(fn() => VStack(spacing: 6)(
            ($pipTab = $this->activePiPTab()) !== null && $this->pipMode === 'docked'
                ? VStack(spacing: 4)(
                    HStack(spacing: 6)(
                        Image(systemName: 'pip')->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::accentColor),
                        Text(verbatim: $this->tabLabel($pipTab))->font(Font::system(11, Weight::semibold))->lineLimit(1)->frame(maxWidth: INF, alignment: Alignment::leading),
                        Button(action: fn() => $this->setPiPMode('floating'), label: Label('Float PiP', systemImage: 'pip.swap'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Float PiP'),
                        Button(action: fn() => App::later(fn() => $this->returnToMediaTab($pipTab['id'])), label: Label('Return to PiP Tab', systemImage: 'arrow.uturn.backward'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Return to Tab'),
                        Button(action: fn() => $this->closePiP(), label: Label('Close PiP', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close PiP'),
                    ),
                    (($pipWeb = $this->viewForTab($pipTab['id'])) !== null
                        ? WebView($pipWeb)->frame(maxWidth: INF, height: 120)->cornerRadius(8)
                        : RoundedRectangle(cornerRadius: 8)->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 64)),
                )->padding(6)->background(Color::primary->opacity(0.08))->cornerRadius(10)->id('sidebar-pip-panel')
                : null,
            ($mediaTab = $this->audibleBackgroundTab()) !== null && ($this->pipTabId !== $mediaTab['id'])
                ? HStack(spacing: 4)(
                    Image(systemName: ($mediaTab['muted'] ?? false) ? 'speaker.slash.fill' : 'speaker.wave.2.fill')
                        ->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::accentColor)->frame(width: 14),
                    Text(verbatim: $this->tabLabel($mediaTab))->font(Font::system(11, Weight::medium))->lineLimit(1)->frame(maxWidth: INF, alignment: Alignment::leading),
                    Button(action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], -1)), label: Label('Previous Track', systemImage: 'backward.end.fill'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Previous'),
                    Button(action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], 0)), label: Label('Play / Pause', systemImage: 'playpause.fill'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Play / Pause'),
                    Button(action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], 1)), label: Label('Next Track', systemImage: 'forward.end.fill'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Next'),
                    Button(action: fn() => App::later(fn() => $this->toggleTabMute($mediaTab['id'])), label: Label(($mediaTab['muted'] ?? false) ? 'Unmute Media' : 'Mute Media', systemImage: ($mediaTab['muted'] ?? false) ? 'speaker.slash' : 'speaker.wave.2'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help(($mediaTab['muted'] ?? false) ? 'Unmute' : 'Mute'),
                    Button(action: fn() => App::later(fn() => $this->returnToMediaTab($mediaTab['id'])), label: Label('Return to Tab', systemImage: 'arrow.uturn.backward'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Return to Tab'),
                )->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)->background(Color::primary->opacity(0.08))->cornerRadius(10)->id('media-controls-bar')
                : null,
            $this->updateVersion !== '' && !$this->isPrivate()
                ? UpdateCapsule(version: $this->updateVersion, status: 'available', onAction: fn() => App::later(fn() => $this->checkForUpdates()))
                : null,
            HStack(spacing: 4)(
            Button(action: fn() => $this->toggleLibrary(), label: Label('Library', systemImage: 'books.vertical'))
                ->labelStyle(LabelStyle::iconOnly)->help('Library (⇧⌘L)'),
            Button(action: fn() => $this->showDownloads(), label: Label('Downloads', systemImage: $this->downloads->active() > 0 ? 'arrow.down.circle.fill' : 'arrow.down.circle'))
                ->labelStyle(LabelStyle::iconOnly)
                ->foregroundStyle($this->downloads->active() > 0 ? Color::accentColor : Color::primary)
                ->help('Downloads' . ($this->downloads->active() > 0 ? ' (' . $this->downloads->active() . ')' : '')),
            $this->isPrivate() ? Text('Private')->foregroundStyle(Color::secondary)->frame(maxWidth: INF)
                : GeometryReader(function (GeometryProxy $g) use ($spaceTheme) {
                    // Nook dock geometry: 4pt gaps, 8...24pt icons,
                    // scroll horizontally once the floor no longer fits.
                    $count = count($this->spaces->items); $width = max(0.0, $g->size[0]);
                    $size = min(24.0, max(8.0, ($width - 4 * max(0, $count - 1)) / max(1, $count)));
                    $gap = $count <= 1 ? 0.0 : min(4.0, max(0.0, ($width - $size * $count) / ($count - 1)));
                    $row = HStack(spacing: $gap)(Each(array_values($this->spaces->items), id: 'spaceId')(function (BrowserSpaceRecord $space) use ($size, $spaceTheme) {
                        $selected = $this->spaces->selection === $space->spaceId;
                        $p = $this->spaceDotProgress($space->spaceId);
                        $theme = $selected ? $spaceTheme : $space->theme();
                        $color = $theme !== null ? Color::rgb($theme->accent()) : ($selected ? Color::accentColor : Color::secondary);
                        $dot = 6.0 + 2.0 * $p;
                        $dotColor = $p > 0.5 ? ($theme !== null ? Color::rgb($theme->accent()) : Color::primary) : Color::secondary->opacity(0.55 + 0.35 * $p);
                        return Button(action: fn() => App::later(fn() => $this->switchSpace($space->spaceId)), label:
                            $size < 22 || $space->icon === 'circle.fill'
                                ? Circle()->fill($dotColor)->frame(width: $dot, height: $dot)
                                : Image(systemName: $space->icon)->foregroundStyle($p > 0.5 ? $color : Color::secondary->opacity(0.65))->frame(width: 13.0 + 2.0 * $p, height: 13.0 + 2.0 * $p))
                            ->frame(width: $size, height: 28)->background(Color::clear)
                            ->accessibilityLabel($space->name)->help($space->name);
                    }))->buttonStyle(ButtonStyle::borderless);
                    return $size * $count > $width ? ScrollView(Axis::horizontal)($row)->frame(height: 28) : $row->frame(maxWidth: INF, height: 28);
                })->frame(height: 28)->frame(maxWidth: INF),
            $this->isPrivate() ? null : $newSpace(),
        )->frame(height: 32)->buttonStyle(ButtonStyle::borderless)))
        ->sheet(isPresented: $this->downloads->visible, content: function () {
            $past = $this->pastDownloads();
            $empty = $this->downloads->items === [] && $past === [];
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack()(
                    Text('Downloads')->font(Font::title2)->bold(),
                    Spacer(),
                    $this->isPrivate() ? null : Button('Clear History', action: fn() => App::later(fn() => $this->clearDownloadHistory()))->disabled($past === []),
                ),
                $empty ? ContentUnavailableView('No Downloads', systemImage: 'arrow.down.circle', description: 'Saved files appear here.')
                    : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                        Each(array_values(array_reverse($this->downloads->items, true)), id: 'id')(fn(array $row) => HStack(spacing: 12)(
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
                        $past === [] ? null : Divider(),
                        Each($past, id: 'recordId')(fn(\AgcBrowser\BrowserDownloadRecord $rec) => HStack(spacing: 12)(
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(verbatim: $rec->name)->lineLimit(1),
                                Text(verbatim: ucfirst($rec->status) . ' · ' . DownloadStore::bytes($rec->size))->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                            )->frame(maxWidth: INF, alignment: Alignment::leading),
                            $rec->status === 'completed' ? Button('Show in Finder', action: fn() => App::later(fn() => $this->revealPastDownload($rec->recordId)))->disabled(!$rec->quarantined || !is_file($rec->path)) : null,
                            Button(action: fn() => App::later(fn() => $this->removeDownloadHistory($rec->recordId)), label: Image(systemName: 'xmark')->font(Font::system(12, Weight::medium)))->buttonStyle(ButtonStyle::borderless)->accessibilityLabel('Remove download: ' . $rec->name),
                        )->padding(Edge::vertical, 4)),
                    ))->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $this->downloads->visible = false)),
            )->padding(16)->frame(width: 560, height: 380);
        })
        ->sheet(isPresented: $this->historyVisible, content: function () {
            $entries = $this->historyEntries();
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack()(
                    Text('History')->font(Font::title2)->bold(),
                    Spacer(),
                    $this->isPrivate() ? null : Button('Clear History', action: fn() => App::later(fn() => App::go($this->confirmClearHistory(...))))->disabled($entries === []),
                ),
                $this->isPrivate()
                    ? ContentUnavailableView('Private Browsing', systemImage: 'eye.slash', description: 'Browsing history is not recorded in private windows.')
                    : VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        TextField('Search history', text: $this->historyQuery, prompt: 'Search history…')->labelsHidden(),
                        $entries === [] ? ContentUnavailableView('No History', systemImage: 'clock', description: 'Visited pages in this profile appear here.')
                            : ListView($entries, id: 'entryId')(fn(\AgcBrowser\BrowserHistoryRecord $entry) => HStack(spacing: 10)(
                                Button(action: fn() => App::later(fn() => $this->openHistoryEntry($entry->entryId)), label: VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                    Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                    Text(verbatim: $entry->url)->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1),
                                )->frame(maxWidth: INF, alignment: Alignment::leading))->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, alignment: Alignment::leading),
                                Button(action: fn() => App::later(fn() => $this->deleteHistoryEntry($entry->entryId)), label: Image(systemName: 'xmark')->font(Font::system(12, Weight::medium)))->buttonStyle(ButtonStyle::borderless)->accessibilityLabel('Delete history: ' . $entry->title)->help('Remove from History'),
                            )->padding(Edge::vertical, 4)),
                    )->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $this->historyVisible = false)),
            )->padding(16)->frame(width: 600, height: 420);
        })
        ->sheet(isPresented: $this->settingsVisible, content: function () {
            $engineBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->searchEngine, fn(string $v) => $this->setSearchEngine($v));
            $restoreBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->restoreSession, fn(bool $v) => $this->setRestoreSession($v));
            $idleBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->idleUnloadMinutes, fn(int $v) => $this->setIdleUnloadMinutes($v));
            $archiveBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->autoArchiveHours, fn(int $v) => $this->setAutoArchiveHours($v));
            $launcherBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->allowLauncherUrls, fn(bool $v) => $this->setAllowLauncherUrls($v));
            $miniLinkBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->externalLinksInMiniWindow, fn(bool $v) => $this->setExternalLinksInMiniWindow($v));
            $adBlockBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->adBlockerEnabled, fn(bool $v) => $this->setAdBlockerEnabled($v));
            $stripBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->stripTrackingParams, fn(bool $v) => $this->setStripTrackingParams($v));
            $aiOnBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->aiAssistantEnabled, fn(bool $v) => $this->setAiAssistantEnabled($v));
            $tidyTitleBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->tidyTabTitles, fn(bool $v) => $this->setTidyTabTitles($v));
            $tidyDlBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->tidyDownloads, fn(bool $v) => $this->setTidyDownloads($v));
            $autoPipBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->autoPiP, fn(bool $v) => $this->setAutoPiP($v));
            $aiProvBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->aiProvider, fn(string $v) => $this->setAiConfig($v, \AgcBrowser\BrowserAIAssistant::PROVIDERS[$v]['endpoint'] ?? $this->aiEndpoint, \AgcBrowser\BrowserAIAssistant::PROVIDERS[$v]['model'] ?? $this->aiModel));
            $mcpOnBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->devMcpEnabled, fn(bool $v) => $this->setDevMcpEnabled($v));
            $ruleSpaceBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->newRuleSpaceId !== '' && isset($this->spaces->items[$this->newRuleSpaceId]) ? $this->newRuleSpaceId : $this->spaces->selection, fn(string $v) => $this->newRuleSpaceId = $v);
            $rules = $this->routingRules();
            $searches = $this->siteSearches();
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                Text('Settings')->font(Font::title2)->bold(),
                Form()(
                    Section('General')(
                        Picker('Search Engine', selection: $engineBinding)(
                            ...array_map(static fn(string $id, array $info) => Text($info['label'])->tag($id), array_keys(\AgcBrowser\BrowserPreferences::SEARCH_ENGINES), \AgcBrowser\BrowserPreferences::SEARCH_ENGINES),
                        ),
                        Toggle('Restore tabs on startup', isOn: $restoreBinding),
                        Picker('Unload inactive tabs after', selection: $idleBinding)(
                            ...array_map(static fn(int $mins, string $label) => Text($label)->tag($mins), array_keys(\AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS), \AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS),
                        ),
                        Picker('Auto-archive tabs after', selection: $archiveBinding)(
                            ...array_map(static fn(int $hrs, string $label) => Text($label)->tag($hrs), array_keys(\AgcBrowser\BrowserPreferences::AUTO_ARCHIVE_OPTIONS), \AgcBrowser\BrowserPreferences::AUTO_ARCHIVE_OPTIONS),
                        ),
                        LabeledContent('Sidebar Width', (int)round($this->sidebarWidth) . ' pt'),
                    ),
                    $this->isPrivate() ? null : Section('Links & Air Traffic Control')(
                        Toggle('Allow agc-browser:// launcher links', isOn: $launcherBinding),
                        Toggle('Open external links in Mini Window', isOn: $miniLinkBinding),
                        Each($rules, id: 'id')(fn(array $r) => HStack(spacing: 8)(
                            Text(verbatim: $r['domain'])->font(Font::system(12, Weight::medium)),
                            Text('→ ' . ($this->spaces->items[$r['spaceId']]->name ?? 'Space'))->font(Font::caption)->foregroundStyle(Color::secondary),
                            Spacer(),
                            Button($r['enabled'] ? 'On' : 'Off', action: fn() => $this->toggleRoutingRule($r['id']))->buttonStyle(ButtonStyle::borderless),
                            Button(action: fn() => $this->deleteRoutingRule($r['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                        )),
                        HStack(spacing: 6)(
                            TextField('Domain (e.g. github.com)', text: $this->newRuleDomain)->labelsHidden()->frame(maxWidth: INF),
                            Picker('Space', selection: $ruleSpaceBinding)(
                                ...array_map(static fn(BrowserSpaceRecord $sp) => Text(verbatim: $sp->name)->tag($sp->spaceId), array_values($this->spaces->items)),
                            )->labelsHidden()->frame(width: 120),
                            Button('Add Rule', action: fn() => $this->addRoutingRule($this->newRuleDomain, $this->newRuleSpaceId !== '' ? $this->newRuleSpaceId : $this->spaces->selection))->buttonStyle(ButtonStyle::bordered),
                        ),
                    ),
                    $this->isPrivate() ? null : Section('Site Search')(
                        Each($searches, id: 'id')(fn(array $s) => HStack(spacing: 8)(
                            Text(verbatim: $s['keyword'])->font(Font::system(12, Weight::semibold)),
                            Text(verbatim: $s['name'])->font(Font::system(12))->foregroundStyle(Color::secondary),
                            Spacer(),
                            Button(action: fn() => $this->deleteSiteSearch($s['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                        )),
                        HStack(spacing: 6)(
                            TextField('Key', text: $this->newSearchKeyword)->labelsHidden()->frame(width: 56),
                            TextField('Name', text: $this->newSearchName)->labelsHidden()->frame(width: 90),
                            TextField('https://site/search?q={q}', text: $this->newSearchTemplate)->labelsHidden()->frame(maxWidth: INF),
                            Button('Add', action: fn() => $this->addSiteSearch($this->newSearchKeyword, $this->newSearchName, $this->newSearchTemplate))->buttonStyle(ButtonStyle::bordered),
                        ),
                    ),
                    $this->isPrivate() ? null : Section('Ad & Tracker Blocker')(
                        Toggle('Block ads and trackers', isOn: $adBlockBinding),
                        Toggle('Strip tracking parameters & skip redirects', isOn: $stripBinding),
                        HStack(spacing: 8)(
                            Text(verbatim: $this->filterLists->ruleCount() . ' filter rules loaded')->font(Font::caption)->foregroundStyle(Color::secondary),
                            Spacer(),
                            Button($this->updatingFilterLists ? 'Updating…' : 'Update Filter Lists', action: fn() => App::later(fn() => $this->updateFilterLists()))
                                ->buttonStyle(ButtonStyle::bordered)->disabled($this->updatingFilterLists),
                        ),
                        Each(array_keys(\AgcBrowser\BrowserFilterLists::CATALOG))(function (string $id) {
                            $meta = \AgcBrowser\BrowserFilterLists::CATALOG[$id];
                            $b = new \MyPHP\UI\Declarative\Binding(
                                fn() => in_array($id, $this->enabledFilterLists(), true),
                                fn(bool $v) => $this->toggleFilterList($id, $v),
                            );
                            return Toggle($meta['name'] . ' (' . $meta['category'] . ')', isOn: $b);
                        }),
                        Each($this->adBlockerAllowlist())(fn(string $dom) => HStack(spacing: 8)(
                            Text(verbatim: $dom)->font(Font::system(12, Weight::medium)),
                            Spacer(),
                            Button('Remove', action: fn() => $this->removeAdBlockerAllowlist($dom))->buttonStyle(ButtonStyle::borderless),
                        )),
                    ),
                    $this->isPrivate() ? null : Section('Site Tweaks & Boosts')(
                        ...array_map(function (string $k, string $label) {
                            $b = new \MyPHP\UI\Declarative\Binding(fn() => !empty($this->siteTweaks()[$k]), fn(bool $v) => $this->setSiteTweak($k, $v));
                            return Toggle($label, isOn: $b);
                        }, array_keys(\AgcBrowser\BrowserBoosts::SITE_TWEAKS), \AgcBrowser\BrowserBoosts::SITE_TWEAKS),
                    ),
                    $this->isPrivate() ? null : Section('Extensions')(
                        Each($this->extensionsForCurrentProfile(), id: 'id')(function (array $ext) {
                            $enBind = new \MyPHP\UI\Declarative\Binding(fn() => $ext['enabled'], fn(bool $v) => $this->setExtensionEnabled($ext['id'], $v));
                            $prBind = new \MyPHP\UI\Declarative\Binding(fn() => $ext['allowInPrivate'], fn(bool $v) => $this->setExtensionAllowInPrivate($ext['id'], $v));
                            return VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                HStack(spacing: 8)(
                                    Image(systemName: 'puzzlepiece.extension')->font(Font::system(13)),
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                        Text(verbatim: $ext['name'] . ' ' . $ext['version'])->font(Font::system(12, Weight::semibold)),
                                        Text(verbatim: 'MV' . $ext['manifestVersion'] . ($ext['shared'] ? ' · All Profiles' : ' · Current Profile'))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    ),
                                    Spacer(),
                                    Toggle('Enabled', isOn: $enBind)->labelsHidden(),
                                    Button('Remove', role: ButtonRole::destructive, action: fn() => $this->uninstallExtension($ext['id']))->buttonStyle(ButtonStyle::borderless),
                                ),
                                Toggle('Allow in Private Windows', isOn: $prBind)->font(Font::caption),
                            );
                        }),
                        Button('Install Unpacked Extension…', systemImage: 'plus.circle', action: fn() => App::later(fn() => App::go($this->pickUnpackedExtension(...))))->buttonStyle(ButtonStyle::bordered),
                    ),
                    $this->isPrivate() ? null : Section('Keyboard Shortcuts')(
                        Each(array_keys(\AgcBrowser\BrowserShortcuts::ACTIONS))(function (string $actId) {
                            $meta = \AgcBrowser\BrowserShortcuts::ACTIONS[$actId];
                            $editing = $this->shortcutEditId === $actId;
                            return HStack(spacing: 8)(
                                Text($meta['label'])->font(Font::system(12)),
                                Spacer(),
                                $editing
                                    ? TextField('CmdOrCtrl+Shift+K', text: $this->shortcutDraft)->labelsHidden()->frame(width: 140)
                                    : Text(verbatim: $this->shortcutFor($actId))->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                                $editing
                                    ? Button('Save', action: fn() => $this->saveShortcutDraft())->buttonStyle(ButtonStyle::borderedProminent)
                                    : Button('Edit', action: fn() => $this->startEditShortcut($actId))->buttonStyle(ButtonStyle::borderless),
                            );
                        }),
                        $this->shortcutError !== '' ? Text(verbatim: $this->shortcutError)->font(Font::caption)->foregroundStyle(Color::red) : null,
                        Button('Reset All Shortcuts', action: fn() => $this->resetAllShortcuts())->buttonStyle(ButtonStyle::borderless),
                    ),
                    $this->isPrivate() ? null : Section('AI & Developer')(
                        Toggle('Enable AI Sidebar Assistant (⇧⌘A) & Ask on Page', isOn: $aiOnBinding),
                        Toggle('Tidy Tab Titles (auto-shorten verbose titles)', isOn: $tidyTitleBinding),
                        Toggle('Tidy Downloads (rename cryptic downloads from page title)', isOn: $tidyDlBinding),
                        Toggle('Auto Picture-in-Picture when leaving playing video', isOn: $autoPipBinding),
                        Picker('AI Provider', selection: $aiProvBinding)(
                            ...array_map(static fn(string $k, array $info) => Text($info['label'])->tag($k), array_keys(\AgcBrowser\BrowserAIAssistant::PROVIDERS), \AgcBrowser\BrowserAIAssistant::PROVIDERS),
                        ),
                        HStack(spacing: 6)(
                            TextField('Model', text: $this->aiModel)->labelsHidden()->frame(width: 130),
                            TextField('Endpoint URL', text: $this->aiEndpoint)->labelsHidden()->frame(maxWidth: INF),
                            Button('Save', action: fn() => $this->setAiConfig($this->aiProvider, $this->aiEndpoint, $this->aiModel))->buttonStyle(ButtonStyle::bordered),
                        ),
                        Toggle('Enable local DevMCP Server (127.0.0.1:47823)', isOn: $mcpOnBinding),
                        Text('External MCP Servers (AI Tools)')->font(Font::caption)->foregroundStyle(Color::secondary),
                        Each($this->mcpServers(), id: 'id')(fn(array $srv) => HStack(spacing: 6)(
                            Text(verbatim: $srv['name'])->font(Font::system(12, Weight::medium)),
                            Text(verbatim: $srv['url'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                            Spacer(),
                            Button(action: fn() => $this->deleteMcpServer($srv['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                        )),
                        HStack(spacing: 6)(
                            TextField('Name', text: $this->newMcpName)->labelsHidden()->frame(width: 90),
                            TextField('http://127.0.0.1:47823/mcp', text: $this->newMcpUrl)->labelsHidden()->frame(maxWidth: INF),
                            Button('Add MCP', action: fn() => $this->addMcpServer($this->newMcpName, $this->newMcpUrl))->buttonStyle(ButtonStyle::bordered),
                        ),
                    ),
                    $this->isPrivate() ? null : Section('Data')(
                        Button('Reset Sidebar Width to 260 pt', action: fn() => $this->resetSidebarWidth()),
                        Button('Clear Browsing History…', action: fn() => App::later(fn() => App::go($this->confirmClearHistory(...)))),
                        Button('Clear Tab Archive', action: fn() => $this->clearArchive()),
                        Button('Clear Download History', action: fn() => $this->clearDownloadHistory()),
                        Button('Privacy Cleanup…', action: fn() => App::later(function (): void { $this->settingsVisible = false; $this->openPrivacyCleanup(); })),
                        Button('Make AGC Browser Default Browser', action: fn() => App::later(fn() => $this->makeDefaultBrowser())),
                        Button('Check for Updates…', action: fn() => App::later(fn() => $this->checkForUpdates())),
                    ),
                )->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $this->settingsVisible = false)),
            )->padding(16)->frame(width: 600, height: 520);
        });
    $textureView = static fn(string $kind, float $opacity) => Image(\AgcBrowser\BrowserThemeTexture::image($kind))
        ->resizable(resizingMode: ImageResizingMode::tile)->frame(maxWidth: INF, maxHeight: INF)->opacity($opacity)->allowsHitTesting(false)->accessibilityHidden();
    // Unified window chrome across both sidebar and page gutter (like Nook/Arc):
    // suppresses the 1pt split seam so the rounded page corner has no dark notch.
    $defaultChrome = $dark ? [Color::rgb(0x28292c), Color::rgb(0x1f2023)] : [Color::rgb(0xeeeff2), Color::rgb(0xe5e7eb)];
    $shell->background(Color::clear);
    $shell->background(ZStack()(
        LinearGradient(
            colors: $spaceTheme !== null ? array_map(static fn(int $rgb) => Color::rgb($rgb), $themeStops) : $defaultChrome,
            startPoint: $spaceTheme !== null && $spaceTheme->colors > 1 ? UnitPoint::topLeading : UnitPoint::top,
            endPoint: $spaceTheme !== null && $spaceTheme->colors > 1 ? UnitPoint::bottomTrailing : UnitPoint::bottom,
        ),
        $spaceTheme !== null && $spaceTheme->grain > 0.001 ? $textureView($spaceTheme->texture, 0.4 * $spaceTheme->grain)->id('chrome-grain') : null,
    )->frame(maxWidth: INF, maxHeight: INF)->allowsHitTesting(false));
    $themePanel = function () use ($dark, $textureView) {
        $draft = $this->themeDraft;
        if ($draft === null) { return null; }
        $w = 276; $h = 300;
        $strength = new \MyPHP\UI\Declarative\Binding(fn() => $draft->intensity, function (float $v) use ($draft) { $draft->intensity = $v; $this->themePreview = true; });
        return VStack(spacing: 12)(
            ZStack(alignment: Alignment::topLeading)(
                RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.045))->frame(width: $w, height: $h),
                Canvas(static function (GraphicsContext $g, CGSize $s): void {
                    static $dots = null;
                    if ($dots === null) {
                        $dots = new \MyPHP\UI\Path();
                        for ($y = 3.5; $y < 300; $y += 7) { for ($x = 3.5; $x < 276; $x += 7) { $dots->circle($x, $y, 0.75); } }
                    }
                    $g->fill($dots, with: Color::primary->opacity(0.14));
                })->frame(width: $w, height: $h)->drawingGroup()->allowsHitTesting(false),
                ...array_map(function (array $point, int $i) use ($draft, $dark, $w, $h) {
                    $s = $i === 0 ? 40 : 28;
                    return Circle()->fill(Color::rgb($draft->puck($draft->hues()[$i], $dark)))
                        ->overlay(Circle()->stroke(Color::white, lineWidth: 4))->frame(width: $s, height: $s)
                        ->shadow(Color::black->opacity(0.25), radius: 4, y: 1)
                        ->padding(Edge::leading, 20 + $point[0] * ($w - 40) - $s / 2)->padding(Edge::top, 20 + $point[1] * ($h - 40) - $s / 2)->allowsHitTesting(false)->id('puck-' . $i);
                }, $draft->points(), array_keys($draft->points())),
            )->frame(width: $w, height: $h)->cornerRadius(12)->gesture(DragGesture(minimumDistance: 0)
                ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragThemePoint($v, $w, $h))->onEnded(fn() => $this->commitTheme()))
                ->accessibilityLabel('Theme color canvas')->overlay(HStack(spacing: 16)(
                    Button(action: function () use ($draft) { --$draft->colors; $this->commitTheme(); }, label: Label('Remove Color', systemImage: 'minus'))->disabled($draft->colors <= 1)->labelStyle(LabelStyle::iconOnly)->help('Remove color'),
                    Button(action: function () use ($draft) { $draft->complementary = !$draft->complementary; $this->commitTheme(); },
                        label: Label($draft->complementary ? 'Complementary colors' : 'Analogous colors', systemImage: $draft->complementary ? 'circle.righthalf.filled' : 'circle.lefthalf.filled'))
                        ->labelStyle(LabelStyle::iconOnly)->disabled($draft->colors === 1)->help($draft->complementary ? 'Complementary colors' : 'Analogous colors'),
                    Button(action: function () use ($draft) { ++$draft->colors; $this->commitTheme(); }, label: Label('Add Color', systemImage: 'plus'))->disabled($draft->colors >= 3)->labelStyle(LabelStyle::iconOnly)->help('Add color'),
                )->font(Font::system(14, Weight::medium))->foregroundStyle(Color::secondary)->buttonStyle(ButtonStyle::borderless)->padding(Edge::bottom, 8), Alignment::bottom),
            HStack(spacing: 2)(
                Button(action: fn() => $this->changeThemePresetPage(-1), label: Image(systemName: 'chevron.left')->font(Font::system(13, Weight::semibold))->frame(width: 20, height: 20))
                    ->buttonStyle(ButtonStyle::plain)->foregroundStyle(Color::secondary)->disabled($this->themePresetPage === 0)->accessibilityLabel('Previous presets'),
                HStack(spacing: 4)(Each(range(0, 8))(fn(int $i) => Button(action: fn() => $this->chooseThemePreset($i),
                    label: Circle()->fill(Color::rgb(\AgcBrowser\BrowserTheme::presets($this->themePresetPage)[$i]))
                        ->overlay(Circle()->stroke(Color::primary->opacity(0.08), lineWidth: 1))->frame(width: 22, height: 22))
                    ->buttonStyle(ButtonStyle::plain)->accessibilityLabel('Theme preset ' . ($i + 1))))->id('presets-' . $this->themePresetPage),
                Button(action: fn() => $this->changeThemePresetPage(1), label: Image(systemName: 'chevron.right')->font(Font::system(13, Weight::semibold))->frame(width: 20, height: 20))
                    ->buttonStyle(ButtonStyle::plain)->foregroundStyle(Color::secondary)->disabled($this->themePresetPage === 2)->accessibilityLabel('Next presets'),
            ),
            HStack(spacing: 12)(
                Slider($strength, title: 'Intensity', onEditingChanged: fn(bool $editing) => !$editing ? $this->commitTheme() : null)->labelsHidden(),
                ZStack()(Circle()->fill(Color::primary->opacity(0.08)),
                    $textureView($draft->texture, 1)->clipShape(Circle()),
                    VStack(spacing: 0)(Capsule()->fill(Color::primary)->frame(width: 3, height: 8), Spacer())
                        ->padding(Edge::top, 8)->frame(width: 56, height: 56)->rotationEffect(-135 + 270 * $draft->grain)->allowsHitTesting(false),
                )->frame(width: 56, height: 56)->clipShape(Circle())->overlay(Circle()->stroke(Color::primary->opacity(0.08), lineWidth: 1)->allowsHitTesting(false))
                    ->onTapGesture(fn() => $this->cycleThemeTexture())->gesture(DragGesture(minimumDistance: 4)->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragThemeGrain($v))->onEnded(fn() => $this->commitTheme()))
                    ->accessibilityLabel('Theme texture')->accessibilityValue(ucfirst($draft->texture) . ', ' . round($draft->grain * 100) . ' percent')->help('Click to cycle texture; drag to adjust grain'),
            ),
            HStack(spacing: 6)(
                Text('Appearance')->font(Font::caption)->foregroundStyle(Color::secondary),
                Spacer(),
                ...array_map(fn(string $k, string $lbl) => Button($lbl, action: fn() => $this->setThemeAppearance($k))
                    ->buttonStyle($draft->appearance === $k ? ButtonStyle::borderedProminent : ButtonStyle::bordered)
                    ->font(Font::system(11, Weight::medium)), array_keys(\AgcBrowser\BrowserTheme::APPEARANCES), \AgcBrowser\BrowserTheme::APPEARANCES),
            ),
            HStack()(Button('Reset', action: fn() => $this->resetTheme()), Spacer(), Button('Done', action: fn() => $this->closeThemeEditor())),
        )->padding(12)->frame(width: 300)->background(Color::secondarySystemBackground)->cornerRadius(16)
            ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.08), lineWidth: 1)->allowsHitTesting(false))
            ->shadow(Color::black->opacity(0.16), radius: 32, y: 12)->onTapGesture(static function () {})->accessibilityLabel('Edit Theme Color');
    };
    // First-launch & data-migration Onboarding (4 stages, Nook-style forest green backdrop + grain).
    if ($this->onboardingVisible && !$this->isPrivate()) {
        $stage = $this->onboardingStage;
        $primaryText = match ($stage) { 0 => 'Get Started', 1 => 'Move your data', 2 => 'Continue', default => 'Start browsing' };
        $secondaryText = match ($stage) { 0 => '', 1 => 'Skip', default => 'Back' };
        $browserTile = fn(string $key, string $name, string $symbol) => Button(action: fn() => $this->importSource = $key, label: VStack(spacing: 6)(
            Image(systemName: $symbol)->font(Font::system(20, Weight::medium))->foregroundStyle($this->importSource === $key ? Color::black : Color::white)
                ->frame(width: 44, height: 44)->background($this->importSource === $key ? Color::white : Color::white->opacity(0.2))->cornerRadius(12),
            Text($name)->font(Font::system(11, Weight::medium))->foregroundStyle(Color::white->opacity(0.8)),
        ))->buttonStyle(ButtonStyle::plain)->accessibilityLabel('Import from ' . $name);
        $stageBody = match ($stage) {
            0 => VStack(spacing: 24)(
                Text('Say Hi to AGC Browser')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                ZStack()(
                    RoundedRectangle(cornerRadius: 28)->fill(Color::white->opacity(0.95))->frame(width: 128, height: 128)->shadow(Color::black->opacity(0.25), radius: 16, y: 6),
                    Image(systemName: 'safari')->font(Font::system(62, Weight::regular))->foregroundStyle(Color::rgb(0x13261e)),
                )->frame(width: 128, height: 128),
                Text('Your native PHP & Chromium browser.')->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::white),
            ),
            1 => VStack(spacing: 24)(
                Text('Transition to AGC Browser')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                HStack(spacing: 24)(
                    $browserTile('arc', 'Arc', 'globe'),
                    $browserTile('safari', 'Safari', 'safari'),
                    $browserTile('dia', 'Dia', 'globe'),
                ),
            ),
            2 => VStack(spacing: 20)(
                Text('Choose your search engine')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                $this->importSummary !== '' ? Text(verbatim: $this->importSummary)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::white->opacity(0.8)) : null,
                HStack(spacing: 10)(Each(array_keys(\AgcBrowser\BrowserPreferences::SEARCH_ENGINES))(fn(string $id) => Button(
                    action: fn() => $this->setSearchEngine($id),
                    label: Text(\AgcBrowser\BrowserPreferences::SEARCH_ENGINES[$id]['label'])->font(Font::system(13, Weight::semibold))
                        ->foregroundStyle($this->searchEngine === $id ? Color::black : Color::white)
                        ->padding(Edge::vertical, 10)->padding(Edge::horizontal, 16)
                        ->background($this->searchEngine === $id ? Color::white : Color::white->opacity(0.16))->cornerRadius(10),
                )->buttonStyle(ButtonStyle::plain))),
            ),
            default => VStack(spacing: 12)(
                Text('All done')->font(Font::system(22, Weight::semibold))->foregroundStyle(Color::white),
                Text('Welcome onboard')->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::white->opacity(0.75)),
                $this->importSummary !== '' ? Text(verbatim: $this->importSummary)->font(Font::system(12, Weight::medium))->foregroundStyle(Color::white->opacity(0.65)) : null,
            ),
        };
        return ZStack()(
            LinearGradient(colors: [Color::rgb(0x6b8f72), Color::rgb(0x23463a), Color::rgb(0x0a1612)], startPoint: UnitPoint::topLeading, endPoint: UnitPoint::bottomTrailing)->frame(maxWidth: INF, maxHeight: INF),
            $textureView('grain', 0.08),
            VStack(spacing: 0)(
                HStack(spacing: 8)(Each(range(0, 3))(fn(int $i) => Circle()->fill($i === $stage ? Color::white : Color::white->opacity(0.4))->frame(width: 10, height: 10)))->padding(Edge::top, 6),
                Spacer(),
                $stageBody,
                Spacer(),
                HStack(spacing: 12)(
                    Button(action: fn() => App::later(fn() => App::go($this->advanceOnboarding(...))), label: HStack(spacing: 8)(
                        Text($primaryText)->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::black),
                        Image(systemName: 'return')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::black->opacity(0.8)),
                    )->padding(Edge::vertical, 12)->padding(Edge::horizontal, 24)->background(Color::white)->cornerRadius(12))->buttonStyle(ButtonStyle::plain),
                    $secondaryText === '' ? null : Button(action: fn() => App::later(fn() => $stage === 1 ? $this->skipOnboardingImport() : $this->backOnboarding()), label:
                        Text($secondaryText)->font(Font::system(14, Weight::semibold))->foregroundStyle(Color::white->opacity(0.8))->padding(12))->buttonStyle(ButtonStyle::plain),
                ),
            )->padding(24)->frame(maxWidth: INF, maxHeight: INF),
        )->frame(maxWidth: INF, maxHeight: INF)->onKeyPress(KeyEquivalent::return, function () { App::later(fn() => App::go($this->advanceOnboarding(...))); return KeyPressResult::handled; })
            ->alert('Navigation unavailable', isPresented: $this->showError, message: $this->error);
    }
    // Keep the overlay wrapper and root geometry stable even when closed.
    // Nook v1.7's CommandPalette and URLBarView have different metrics.
    return $shell->overlay(GeometryReader(function (GeometryProxy $g) use ($palette, $address, $suggestions, $chosen, $sidebarVisible, $sidebarWidth, $themePanel, $spaceTheme, $folderTint) {
        [$w, $h] = $g->size;
        $this->recordDropRect('sidebar', [0.0, 0.0, $sidebarWidth, $h]);
        if ($this->peek !== null && !$this->addressFocused) {
            $pkW = min(1040.0, max(360.0, $w * 0.86));
            $pkH = min(700.0, max(280.0, $h * 0.84));
            $pkUrl = $this->peek['url'];
            $pkTitle = $this->peek['title'];
            $pkHost = (string)(parse_url($pkUrl, PHP_URL_HOST) ?? $pkUrl);
            $pkView = $this->peek['view'];
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.32))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->dismissPeek())->id('peek-dismiss'),
                VStack(spacing: 0)(
                    HStack(spacing: 8)(
                        Image(systemName: 'eye')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary),
                        Text(verbatim: $pkTitle)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Text(verbatim: $pkHost)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                        Spacer(),
                        !$this->isSplit() && $this->tabs->selection !== ''
                            ? Button('Open in Split', systemImage: 'rectangle.split.2x1', action: fn() => App::later(fn() => $this->expandPeekToSplit()))->buttonStyle(ButtonStyle::bordered)
                            : null,
                        Button('Expand to Tab', systemImage: 'arrow.up.left.and.arrow.down.right', action: fn() => App::later(fn() => $this->expandPeekToTab()))->buttonStyle(ButtonStyle::borderedProminent),
                        Button(action: fn() => App::later(fn() => $this->dismissPeek()), label: Label('Close Peek', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close Peek (Esc)'),
                    )->padding(Edge::horizontal, 12)->frame(height: 40)->background(Color::secondarySystemBackground),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                    $pkView !== null
                        ? WebView($pkView)->frame(maxWidth: INF, maxHeight: INF)->id('peek-web')
                        : VStack(spacing: 8)(Spacer(), Text(verbatim: $pkUrl)->font(Font::caption)->foregroundStyle(Color::secondary), Spacer())->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground),
                )->frame(width: $pkW, height: $pkH)->background(Color::systemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.4), radius: 24, y: 12)->id('peek-overlay'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->dismissPeek(); return KeyPressResult::handled; });
        }
        if ($this->libraryVisible && !$this->addressFocused) {
            $libW = min(520.0, max(340.0, $w - 48.0));
            $railBtn = fn(string $tabKey, string $label, string $icon, string $activeIcon) => Button(
                action: fn() => App::later(function () use ($tabKey): void { $this->libraryTab = $tabKey; $this->libraryQuery = ''; }),
                label: VStack(spacing: 4)(
                    Image(systemName: $this->libraryTab === $tabKey ? $activeIcon : $icon)->font(Font::system(16, Weight::medium)),
                    Text($label)->font(Font::system(11, Weight::medium)),
                )->frame(width: 82, height: 48)->background($this->libraryTab === $tabKey ? Color::primary->opacity(0.1) : Color::clear)->cornerRadius(10),
            )->buttonStyle(ButtonStyle::plain)->foregroundStyle($this->libraryTab === $tabKey ? Color::primary : Color::secondary);

            $libContent = match ($this->libraryTab) {
                'archive' => (function () {
                    $entries = $this->archiveEntries();
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        HStack(spacing: 8)(
                            TextField('Search Archive', text: $this->libraryQuery, prompt: 'Search Archive')->labelsHidden()->frame(maxWidth: INF),
                            $entries !== [] ? Button('Clear', action: fn() => App::later(fn() => $this->clearArchive()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(12)) : null,
                        ),
                        $entries === []
                            ? ContentUnavailableView('No Archived Tabs', systemImage: 'archivebox', description: 'Tabs you close show up here for 30 days.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                Each($entries, id: 'archiveId')(fn(\AgcBrowser\BrowserArchiveRecord $entry) => HStack(spacing: 8)(
                                    Button(action: fn() => App::later(fn() => $this->restoreArchivedTab($entry->archiveId)), label: HStack(spacing: 8)(
                                        Image(systemName: 'globe')->font(Font::system(13))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16),
                                        VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                            Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                            Text(verbatim: $entry->host() !== '' ? $entry->host() : $entry->url)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                                        )->frame(maxWidth: INF, alignment: Alignment::leading),
                                        Text(verbatim: date('M j', $entry->archivedAt))->font(Font::caption)->foregroundStyle(Color::secondary->opacity(0.75)),
                                    ))->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, alignment: Alignment::leading),
                                    Button(action: fn() => App::later(fn() => $this->removeArchivedTab($entry->archiveId)),
                                        label: Image(systemName: 'xmark')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless)->help('Remove from Archive'),
                                )->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)->background(Color::primary->opacity(0.03))->cornerRadius(8)
                                    ->contextMenu(
                                        Button('Restore', action: fn() => App::later(fn() => $this->restoreArchivedTab($entry->archiveId))),
                                        Button('Remove from Archive', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->removeArchivedTab($entry->archiveId))),
                                    )),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
                'history' => (function () {
                    $entries = $this->isPrivate() ? [] : $this->history->search($this->activeProfile(), $this->libraryQuery);
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        TextField('Search History', text: $this->libraryQuery, prompt: 'Search History')->labelsHidden()->frame(maxWidth: INF),
                        $entries === []
                            ? ContentUnavailableView($this->isPrivate() ? 'History Off in Private' : 'No History', systemImage: 'clock', description: $this->isPrivate() ? 'Private windows do not record browsing history.' : 'Pages you visit appear here.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                Each($entries, id: 'entryId')(fn(\AgcBrowser\BrowserHistoryRecord $entry) => Button(
                                    action: fn() => App::later(function () use ($entry): void { $this->closeLibrary(); $this->openHistoryEntry($entry->entryId); }),
                                    label: VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                        Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: $entry->url)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading)->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)->background(Color::primary->opacity(0.03))->cornerRadius(8),
                                )->buttonStyle(ButtonStyle::plain)),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
                'spaces' => VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    HStack()(Text('Spaces')->font(Font::headline), Spacer(), Button('New Space', systemImage: 'plus', action: fn() => App::later(function (): void { $this->closeLibrary(); App::go(fn() => $this->createSpace(null)); }))->buttonStyle(ButtonStyle::bordered)),
                    ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                        Each(array_values($this->spaces->items), id: 'spaceId')(fn(BrowserSpaceRecord $sp) => Button(
                            action: fn() => App::later(function () use ($sp): void { $this->closeLibrary(); $this->switchSpace($sp->spaceId); }),
                            label: HStack(spacing: 10)(
                                Image(systemName: $sp->icon)->font(Font::system(14))->foregroundStyle($this->spaces->selection === $sp->spaceId ? Color::accentColor : Color::secondary)->frame(width: 20),
                                VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                    Text(verbatim: $sp->name)->font(Font::system(13, Weight::semibold)),
                                    Text(verbatim: $this->profiles->name($sp->profileId))->font(Font::caption)->foregroundStyle(Color::secondary),
                                ),
                                Spacer(),
                                $this->spaces->selection === $sp->spaceId ? Image(systemName: 'checkmark')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::accentColor) : null,
                            )->padding(10)->frame(maxWidth: INF, alignment: Alignment::leading)->background(Color::primary->opacity($this->spaces->selection === $sp->spaceId ? 0.08 : 0.03))->cornerRadius(10),
                        )->buttonStyle(ButtonStyle::plain)),
                    ))->frame(maxWidth: INF, maxHeight: INF),
                )->padding(12)->frame(maxWidth: INF, maxHeight: INF),
                default => (function () {
                    $past = $this->pastDownloads();
                    $empty = $this->downloads->items === [] && $past === [];
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        HStack()(Text('Downloads')->font(Font::headline), Spacer(), $past !== [] ? Button('Clear History', action: fn() => $this->clearDownloadHistory())->buttonStyle(ButtonStyle::borderless)->font(Font::system(12)) : null),
                        $empty
                            ? ContentUnavailableView('No Downloads', systemImage: 'arrow.down.circle', description: 'Saved files appear here.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                                Each(array_values($this->downloads->items), id: 'id')(fn(array $row) => HStack(spacing: 8)(
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                        Text(verbatim: $row['name'])->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: DownloadStore::progressLabel($row))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                                    $row['status'] === DownloadStatus::InProgress ? Button('Cancel', action: fn() => $this->controlDownload($row['id'], 'cancel'))->buttonStyle(ButtonStyle::borderless) : null,
                                )->padding(8)->background(Color::primary->opacity(0.04))->cornerRadius(8)),
                                Each($past, id: 'recordId')(fn(\AgcBrowser\BrowserDownloadRecord $rec) => HStack(spacing: 8)(
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                        Text(verbatim: $rec->name)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: $rec->status . ($rec->received > 0 ? ' · ' . DownloadStore::bytes($rec->received) : ''))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                                    $rec->path !== '' && is_file($rec->path) ? Button('Reveal', action: fn() => $this->revealPastDownload($rec->recordId))->buttonStyle(ButtonStyle::borderless) : null,
                                )->padding(8)->background(Color::primary->opacity(0.03))->cornerRadius(8)),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
            };
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::black->opacity(0.18))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeLibrary())->id('library-dismiss'),
                HStack(spacing: 0)(
                    VStack(spacing: 12)(
                        Spacer(),
                        $railBtn('history', 'History', 'clock', 'clock.fill'),
                        $this->isPrivate() ? null : $railBtn('archive', 'Archive', 'archivebox', 'archivebox.fill'),
                        $this->isPrivate() ? null : $railBtn('spaces', 'Spaces', 'square.on.square', 'square.fill.on.square.fill'),
                        $railBtn('downloads', 'Downloads', 'arrow.down.circle', 'arrow.down.circle.fill'),
                        Spacer(),
                        Button(action: fn() => $this->closeLibrary(), label: Label('Close Library', systemImage: 'arrow.backward'))
                            ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close Library'),
                    )->padding(Edge::vertical, 14)->frame(width: 104, height: max(200, $h - 16)),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(width: 1, height: max(200, $h - 16)),
                    $libContent,
                )->frame(width: $libW, height: max(200, $h - 16))->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.32), radius: 20, x: 4, y: 6)->padding(8)->id('library-overlay'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->closeLibrary(); return KeyPressResult::handled; });
        }
        if ($this->themeEditorVisible && !$this->addressFocused) {
            $panel = $themePanel();
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeThemeEditor())->id('theme-dismiss'),
                ($h < 520 ? ScrollView()($panel)->frame(width: 300, height: max(100, $h - 20)) : $panel)
                    ->padding(Edge::leading, 8)->padding(Edge::top, $h < 520 ? 10 : 70)->id('theme-editor'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
        }
        if ($this->activeExtensionPopup !== null && !$this->addressFocused) {
            $ep = $this->activeExtensionPopup;
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeExtensionPopup())->id('ext-popup-dismiss'),
                VStack(spacing: 0)(
                    HStack(spacing: 8)(
                        Image(systemName: 'puzzlepiece.extension.fill')->font(Font::system(12))->foregroundStyle($folderTint),
                        Text(verbatim: $ep['name'])->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => $this->closeExtensionPopup(), label: Label('Close Extension Popup', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless),
                    )->padding(Edge::horizontal, 12)->frame(height: 36)->background(Color::secondarySystemBackground),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                    $ep['view'] !== null
                        ? WebView($ep['view'])->frame(width: 360, height: 400)->id('ext-popup-web')
                        : VStack(spacing: 8)(Spacer(), Text(verbatim: $ep['name'])->font(Font::headline), Spacer())->frame(width: 360, height: 220)->background(Color::systemBackground),
                )->frame(width: 360)->background(Color::systemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.32), radius: 18, y: 6)->padding(Edge::leading, 12)->padding(Edge::top, 84)->id('extension-popup-panel'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->closeExtensionPopup(); return KeyPressResult::handled; });
        }
        if ($this->lookupResult !== null && !$this->addressFocused) {
            $lu = $this->lookupResult;
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.3))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->dismissLookItUp())->id('lookup-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    HStack(spacing: 8)(
                        Image(systemName: 'sparkle.magnifyingglass')->font(Font::system(18))->foregroundStyle($folderTint),
                        Text(verbatim: 'Look It Up · ' . $lu['query'])->font(Font::headline)->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => $this->dismissLookItUp(), label: Label('Close Look It Up', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless),
                    ),
                    ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        Text(verbatim: $lu['summary'])->font(Font::system(13)),
                        $lu['sources'] === [] ? null : Text('Sources')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::secondary),
                        Each($lu['sources'], id: 'url')(fn(array $src) => HStack(spacing: 8)(
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(verbatim: $src['title'])->font(Font::system(12, Weight::semibold))->lineLimit(1),
                                Text(verbatim: $src['host'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                            )->frame(maxWidth: INF, alignment: Alignment::leading),
                            Button('Peek', action: fn() => App::later(function () use ($src): void { $this->dismissLookItUp(); $this->openPeek($src['url'], $src['title']); }))->buttonStyle(ButtonStyle::bordered),
                            Button('Open', action: fn() => App::later(function () use ($src): void { $this->dismissLookItUp(); $this->openTab($src['url'], true); }))->buttonStyle(ButtonStyle::borderedProminent),
                        )->padding(8)->background(Color::primary->opacity(0.04))->cornerRadius(10)),
                    ))->frame(maxHeight: 420),
                )->padding(18)->frame(width: min(640, max(360, $w - 48)))->background(Color::secondarySystemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.38), radius: 22, y: 10)->id('lookup-panel'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->dismissLookItUp(); return KeyPressResult::handled; });
        }
        if ($this->organizePreview !== null && !$this->addressFocused) {
            $op = $this->organizePreview;
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.3))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->cancelOrganizePreview())->id('organize-preview-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    HStack(spacing: 8)(
                        Image(systemName: 'sparkles')->font(Font::system(18))->foregroundStyle($folderTint),
                        Text('Organize Tabs Preview')->font(Font::headline),
                    ),
                    $op['duplicates'] === [] ? null : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Text(verbatim: 'Close ' . count($op['duplicates']) . ' duplicate tab(s):')->font(Font::system(12, Weight::semibold)),
                        Each($op['duplicates'], id: 'id')(fn(array $d) => Text(verbatim: '• ' . $d['title'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1)),
                    ),
                    $op['groups'] === [] ? null : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Text(verbatim: 'Group into ' . count($op['groups']) . ' folder(s):')->font(Font::system(12, Weight::semibold)),
                        Each($op['groups'], id: 'domain')(fn(array $g) => Text(verbatim: '• ' . $g['name'] . ' (' . count($g['tabs']) . ' tabs)')->font(Font::caption)->foregroundStyle(Color::secondary)),
                    ),
                    HStack(spacing: 8)(
                        Spacer(),
                        Button('Cancel', action: fn() => $this->cancelOrganizePreview())->buttonStyle(ButtonStyle::bordered),
                        Button('Apply Organization', action: fn() => App::later(fn() => $this->applyOrganizePreview()))->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(18)->frame(width: 400)->background(Color::secondarySystemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.35), radius: 22, y: 10)->id('organize-preview-sheet'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->cancelOrganizePreview(); return KeyPressResult::handled; });
        }
        if ($this->cookieInspectorVisible && !$this->addressFocused && $this->currentHost() !== '') {
            $ciHost = $this->currentHost();
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeCookieInspector())->id('cookie-inspector-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    HStack(spacing: 6)(
                        Image(systemName: 'key.viewfinder')->font(Font::system(13, Weight::semibold)),
                        Text(verbatim: 'Cookies · ' . $ciHost)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => $this->closeCookieInspector(), label: Label('Close Cookie Inspector', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless),
                    ),
                    $this->inspectedCookies === []
                        ? Text('No visited cookies loaded yet. Delete by name or click Refresh.')->font(Font::caption)->foregroundStyle(Color::secondary)
                        : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                            Each($this->inspectedCookies)(fn(array $c) => HStack(spacing: 6)(
                                VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                    Text(verbatim: (string)$c['name'])->font(Font::system(12, Weight::medium))->lineLimit(1),
                                    Text(verbatim: (string)$c['domain'] . (($c['secure'] ?? false) ? ' · Secure' : '') . (($c['httponly'] ?? false) ? ' · HttpOnly' : ''))->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                                )->frame(maxWidth: INF, alignment: Alignment::leading),
                                Button(action: fn() => App::later(fn() => $this->deleteNamedSiteCookie((string)$c['name'])), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                            )->padding(Edge::horizontal, 6)->padding(Edge::vertical, 4)->background(Color::primary->opacity(0.04))->cornerRadius(6)),
                        ))->frame(maxHeight: 160),
                    HStack(spacing: 6)(
                        TextField('Cookie name (e.g. _ga)', text: $this->deleteCookieNameDraft)->labelsHidden()->frame(maxWidth: INF),
                        Button('Delete', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->deleteNamedSiteCookie($this->deleteCookieNameDraft)))->buttonStyle(ButtonStyle::bordered)->disabled(trim($this->deleteCookieNameDraft) === ''),
                    ),
                    HStack(spacing: 8)(
                        Button('Refresh', action: fn() => App::later(fn() => $this->refreshSiteCookies()))->buttonStyle(ButtonStyle::borderless),
                        Button('Clear All', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->clearCookies(true)))->buttonStyle(ButtonStyle::borderless),
                        Spacer(),
                        Button('Done', action: fn() => $this->closeCookieInspector())->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(14)->frame(width: 310)->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)->padding(Edge::leading, 12)->padding(Edge::top, 84)->id('cookie-inspector-panel'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->closeCookieInspector(); return KeyPressResult::handled; });
        }
        if ($this->privacyCleanupVisible && !$this->addressFocused) {
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.3))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->privacyCleanupVisible = false)->id('privacy-cleanup-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    HStack(spacing: 8)(
                        Image(systemName: 'checkmark.shield.fill')->font(Font::system(20))->foregroundStyle($folderTint),
                        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                            Text('Privacy Cleanup')->font(Font::headline),
                            Text('Choose what to clear. Spaces, Favorites and Pinned tabs are kept.')->font(Font::caption)->foregroundStyle(Color::secondary),
                        ),
                    ),
                    $this->isPrivate() ? null : Toggle('Browsing History', isOn: $this->cleanupHistory),
                    $this->isPrivate() ? null : Toggle('Tab Archive', isOn: $this->cleanupArchive),
                    $this->isPrivate() ? null : Toggle('Download History', isOn: $this->cleanupDownloads),
                    Toggle('Favicon Cache', isOn: $this->cleanupFavicons),
                    Toggle('All Cookies in Current Profile', isOn: $this->cleanupCookies),
                    Picker('Time Range', selection: $this->cleanupRange)(
                        ...array_map(static fn(string $k, string $lbl) => Text($lbl)->tag($k), array_keys(\AgcBrowser\BrowserState::CLEANUP_RANGES), \AgcBrowser\BrowserState::CLEANUP_RANGES),
                    ),
                    HStack(spacing: 8)(
                        Spacer(),
                        Button('Cancel', action: fn() => $this->privacyCleanupVisible = false)->buttonStyle(ButtonStyle::bordered),
                        Button('Clean Selected', role: ButtonRole::destructive, action: fn() => App::later(fn() => $this->runPrivacyCleanup()))->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(18)->frame(width: 380)->background(Color::secondarySystemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.35), radius: 22, y: 10)->id('privacy-cleanup-sheet'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->privacyCleanupVisible = false; return KeyPressResult::handled; });
        }
        if ($this->linkPreview !== null && !$this->addressFocused) {
            $lp = $this->linkPreview;
            return ZStack(alignment: Alignment::bottomLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->dismissLinkPreview())->id('link-preview-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                    HStack(spacing: 6)(
                        Image(systemName: 'link')->font(Font::system(11, Weight::semibold))->foregroundStyle($folderTint),
                        Text(verbatim: $lp['host'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => $this->dismissLinkPreview(), label: Label('Close Preview', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless),
                    ),
                    Text(verbatim: $lp['title'])->font(Font::system(13, Weight::semibold))->lineLimit(2),
                    Text(verbatim: $lp['summary'])->font(Font::system(12))->foregroundStyle(Color::secondary)->lineLimit(3),
                    HStack(spacing: 8)(
                        Button('Open in Peek', action: fn() => App::later(fn() => $this->openLinkPreviewInPeek()))->buttonStyle(ButtonStyle::bordered),
                        Button('Open Tab', action: fn() => App::later(fn() => $this->openLinkPreviewInTab()))->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(14)->frame(width: 340)->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.32), radius: 18, y: 6)->padding(Edge::leading, $sidebarVisible ? $sidebarWidth + 16 : 16)->padding(Edge::bottom, 20)->id('link-preview-card'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::bottomLeading);
        }
        $floatingPiP = (($fPip = $this->activePiPTab()) !== null && $this->pipMode === 'floating')
            ? VStack(spacing: 6)(
                HStack(spacing: 6)(
                    Image(systemName: 'pip')->font(Font::system(11, Weight::semibold))->foregroundStyle($folderTint),
                    Text(verbatim: $this->tabLabel($fPip))->font(Font::system(11, Weight::semibold))->lineLimit(1)->frame(maxWidth: INF, alignment: Alignment::leading),
                    Button(action: fn() => $this->setPiPMode('docked'), label: Label('Dock PiP to Sidebar', systemImage: 'sidebar.left'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Dock to Sidebar'),
                    Button(action: fn() => App::later(fn() => $this->returnToMediaTab($fPip['id'])), label: Label('Return to PiP Tab', systemImage: 'arrow.uturn.backward'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Return to Tab'),
                    Button(action: fn() => $this->closePiP(), label: Label('Close Floating PiP', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close PiP'),
                ),
                (($fpWeb = $this->viewForTab($fPip['id'])) !== null
                    ? WebView($fpWeb)->frame(width: 340, height: 190)->cornerRadius(10)
                    : RoundedRectangle(cornerRadius: 10)->fill(Color::primary->opacity(0.08))->frame(width: 340, height: 120)),
            )->padding(8)->background(Color::secondarySystemBackground)->cornerRadius(14)
                ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                ->shadow(Color::black->opacity(0.35), radius: 18, y: 8)->id('floating-pip-panel')
            : null;
        if ($this->pendingExtensionConsent !== null && !$this->addressFocused) {
            $ec = $this->pendingExtensionConsent;
            $lines = $ec['consentLines'];
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.32))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->cancelInstallExtension())->id('ext-consent-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    HStack(spacing: 10)(
                        Image(systemName: 'puzzlepiece.extension.fill')->font(Font::system(22))->foregroundStyle($folderTint),
                        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                            Text(verbatim: 'Add "' . $ec['name'] . '"?')->font(Font::headline),
                            Text(verbatim: 'Version ' . $ec['version'] . ' · Manifest V' . $ec['manifestVersion'])->font(Font::caption)->foregroundStyle(Color::secondary),
                        ),
                    ),
                    $ec['description'] !== '' ? Text(verbatim: $ec['description'])->font(Font::system(12))->foregroundStyle(Color::secondary) : null,
                    Text('This extension requests permission to:')->font(Font::system(12, Weight::semibold)),
                    $lines === []
                        ? Text('No special permissions requested.')->font(Font::caption)->foregroundStyle(Color::secondary)
                        : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                            Each($lines)(fn(string $line) => HStack(spacing: 6)(
                                Image(systemName: 'exclamationmark.shield')->font(Font::system(11))->foregroundStyle(Color::orange),
                                Text(verbatim: $line)->font(Font::system(12)),
                            )),
                        ),
                    HStack(spacing: 8)(
                        Spacer(),
                        Button('Cancel', action: fn() => $this->cancelInstallExtension())->buttonStyle(ButtonStyle::bordered),
                        Button('Install Extension', action: fn() => App::later(fn() => $this->confirmInstallExtension()))->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(18)->frame(width: 420)->background(Color::secondarySystemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.38), radius: 22, y: 10)->id('extension-consent-sheet'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->cancelInstallExtension(); return KeyPressResult::handled; });
        }
        if ($this->aiSidebarVisible && $this->aiAssistantEnabled && !$this->isPrivate() && !$this->addressFocused) {
            return ZStack(alignment: Alignment::topTrailing)(
                VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                    HStack(spacing: 8)(
                        Image(systemName: 'sparkles')->font(Font::system(13, Weight::semibold))->foregroundStyle($folderTint),
                        Text('AI Assistant')->font(Font::system(13, Weight::semibold)),
                        Spacer(),
                        $this->aiMessages !== [] ? Button('Clear', action: fn() => $this->clearAiChat())->buttonStyle(ButtonStyle::borderless)->font(Font::system(11)) : null,
                        Button(action: fn() => $this->toggleAiSidebar(), label: Label('Close AI Assistant', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless),
                    )->padding(Edge::horizontal, 12)->padding(Edge::top, 10),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                    $this->aiMessages === []
                        ? ContentUnavailableView('Ask AGC Assistant', systemImage: 'sparkles', description: 'Ask about the current page or anything else.')->frame(maxWidth: INF, maxHeight: INF)
                        : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                            Each($this->aiMessages, id: 'id')(fn(array $m) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text($m['role'] === 'user' ? 'You' : 'Assistant')->font(Font::caption)->foregroundStyle(Color::secondary),
                                Text(verbatim: $m['content'])->font(Font::system(12)),
                            )->padding(8)->frame(maxWidth: INF, alignment: Alignment::leading)
                                ->background(Color::primary->opacity($m['role'] === 'user' ? 0.08 : 0.03))->cornerRadius(10)),
                        )->padding(Edge::horizontal, 12))->frame(maxWidth: INF, maxHeight: INF),
                    HStack(spacing: 6)(
                        TextField('Ask a question…', text: $this->aiDraft)->labelsHidden()->frame(maxWidth: INF)
                            ->onSubmit(fn() => App::later(fn() => $this->sendAiMessage())),
                        Button('Send', action: fn() => App::later(fn() => $this->sendAiMessage()))->buttonStyle(ButtonStyle::borderedProminent)->disabled($this->aiLoading || trim($this->aiDraft) === ''),
                    )->padding(10),
                )->frame(width: 320, height: max(220, $h - 16))->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.28), radius: 18, x: -4, y: 4)->padding(8)->id('ai-sidebar-panel'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topTrailing);
        }
        if ($this->boostEditorVisible && !$this->addressFocused) {
            $bFontBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->boostDraftFont, fn(string $v) => $this->boostDraftFont = $v);
            $bEnabledBinding = new \MyPHP\UI\Declarative\Binding(fn() => $this->boostDraftEnabled, fn(bool $v) => $this->boostDraftEnabled = $v);
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeBoostEditor())->id('boost-dismiss'),
                VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    HStack()(
                        Image(systemName: 'paintbrush.pointed')->font(Font::system(13, Weight::semibold)),
                        Text(verbatim: 'Boost · ' . $this->boostDraftHost)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Spacer(),
                        Toggle('On', isOn: $bEnabledBinding)->labelsHidden(),
                    ),
                    Picker('Font', selection: $bFontBinding)(
                        ...array_map(static fn(string $f, string $lbl) => Text($lbl)->tag($f), array_keys(\AgcBrowser\BrowserBoosts::FONT_FAMILIES), \AgcBrowser\BrowserBoosts::FONT_FAMILIES),
                    ),
                    HStack(spacing: 6)(
                        Text('Size')->font(Font::system(12)),
                        Spacer(),
                        Button('-', action: fn() => $this->boostDraftScale = max(75, $this->boostDraftScale - 5))->buttonStyle(ButtonStyle::bordered),
                        Text(verbatim: $this->boostDraftScale . '%')->font(Font::system(12))->frame(width: 44),
                        Button('+', action: fn() => $this->boostDraftScale = min(150, $this->boostDraftScale + 5))->buttonStyle(ButtonStyle::bordered),
                    ),
                    Text('Hidden Elements (Zap Selectors)')->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::secondary),
                    Each($this->boostDraftZaps)(fn(string $sel) => HStack(spacing: 6)(
                        Text(verbatim: $sel)->font(Font::caption)->lineLimit(1)->frame(maxWidth: INF, alignment: Alignment::leading),
                        Button(action: fn() => $this->removeBoostZap($sel), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                    )),
                    HStack(spacing: 6)(
                        TextField('.promo-banner', text: $this->boostDraftZapInput)->labelsHidden()->frame(maxWidth: INF),
                        Button('Add', action: fn() => $this->addBoostZap($this->boostDraftZapInput))->buttonStyle(ButtonStyle::bordered),
                        Button('Pick on Page', action: fn() => App::later(fn() => $this->startInteractiveZap()))->buttonStyle(ButtonStyle::bordered)->disabled($this->activeView() === null),
                    ),
                    Text('Custom CSS')->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::secondary),
                    TextField('body { ... }', text: $this->boostDraftCss)->labelsHidden()->frame(maxWidth: INF),
                    HStack(spacing: 6)(
                        Button('Copy JSON', action: fn() => $this->exportBoostJson())->buttonStyle(ButtonStyle::borderless)->font(Font::caption),
                        Spacer(),
                        $this->boostDraftId !== '' ? Button('Delete', role: ButtonRole::destructive, action: fn() => $this->deleteBoost($this->boostDraftId))->buttonStyle(ButtonStyle::borderless) : null,
                        Button('Cancel', action: fn() => $this->closeBoostEditor())->buttonStyle(ButtonStyle::bordered),
                        Button('Save Boost', action: fn() => $this->saveBoostDraft())->buttonStyle(ButtonStyle::borderedProminent),
                    ),
                )->padding(14)->frame(width: 300)->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)->padding(Edge::leading, 12)->padding(Edge::top, 84)->id('boost-editor-panel'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->closeBoostEditor(); return KeyPressResult::handled; });
        }
        if ($this->siteSettingsVisible && !$this->addressFocused && $this->currentHost() !== '') {
            $ssHost = $this->currentHost();
            $ssZoom = (int)round(($this->tabs->active()['zoom'] ?? $this->savedZoomForHost($ssHost)) * 100);
            $ssPerms = $this->siteSettingsPermissions;
            $ssHasWeb = $this->activeView() !== null;
            $ssDevOpen = $this->isDevToolsOpened();
            $ssAdBinding = new \MyPHP\UI\Declarative\Binding(
                fn() => $this->isHostBlockingAds($ssHost),
                fn(bool $v) => $this->setHostBlockingAds($ssHost, $v),
            );
            $ssCard = VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 6)(
                    Image(systemName: $this->addressDisplay()['insecure'] ? 'lock.open.fill' : 'lock.fill')
                        ->font(Font::system(12, Weight::medium))->foregroundStyle($this->addressDisplay()['insecure'] ? Color::orange : Color::secondary),
                    Text(verbatim: $ssHost)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                    Spacer(),
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                HStack(spacing: 6)(
                    Text('Zoom')->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button(action: fn() => App::later(fn() => $this->zoom(-1)), label: Label('Zoom Out', systemImage: 'minus'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::bordered)->disabled($ssZoom <= 50),
                    Text(verbatim: $ssZoom . '%')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary)->frame(width: 44),
                    Button(action: fn() => App::later(fn() => $this->zoom(1)), label: Label('Zoom In', systemImage: 'plus'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::bordered)->disabled($ssZoom >= 200),
                    $ssZoom !== 100 ? Button('Reset', action: fn() => App::later(fn() => $this->zoom(0)))->buttonStyle(ButtonStyle::borderless)->font(Font::system(11, Weight::medium)) : null,
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                $this->isPrivate() ? null : Toggle('Block ads and trackers', isOn: $ssAdBinding)->disabled(!$this->adBlockerEnabled),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                    HStack()(
                        Text('Permissions')->font(Font::system(12, Weight::semibold)),
                        Spacer(),
                        $ssHasWeb ? Button('Reset', action: fn() => App::later(fn() => $this->resetSiteSettingsPermissions()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(11, Weight::medium)) : null,
                    ),
                    Each(['camera' => 'Camera', 'microphone' => 'Microphone', 'geolocation' => 'Location', 'notifications' => 'Notifications'])(fn(string $label, string $key) => HStack()(
                        Text($label)->font(Font::system(12))->foregroundStyle(Color::secondary),
                        Spacer(),
                        Text(verbatim: ucfirst($ssPerms[$key] ?? 'Ask'))->font(Font::system(12, Weight::medium)),
                    )),
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                HStack(spacing: 8)(
                    $this->isPrivate() ? null : Button('Boost…', systemImage: 'paintbrush.pointed',
                        action: fn() => App::later(fn() => $this->openBoostEditor()))
                        ->buttonStyle(ButtonStyle::bordered),
                    Button($ssDevOpen ? 'Close Developer Tools' : 'Inspect / DevTools', systemImage: 'wrench.and.screwdriver',
                        action: fn() => App::later(function (): void { $this->closeSiteSettings(); $this->toggleDevTools(); }))
                        ->buttonStyle(ButtonStyle::bordered)->disabled(!$ssHasWeb),
                ),
                HStack(spacing: 8)(
                    Button('Cookies…', systemImage: 'key.viewfinder', action: fn() => App::later(fn() => $this->openCookieInspector()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button('Clear Site Data…', role: ButtonRole::destructive,
                        action: fn() => App::later(function (): void { $this->closeSiteSettings(); App::go($this->clearCurrentSiteData(...)); }))
                        ->buttonStyle(ButtonStyle::borderless)->font(Font::system(12, Weight::medium))->disabled(!$ssHasWeb),
                ),
            )->padding(14)->frame(width: 280)->background(Color::secondarySystemBackground)->cornerRadius(14)
                ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)->id('site-settings-panel');
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->closeSiteSettings())->id('site-settings-dismiss'),
                $ssCard->padding(Edge::leading, 12)->padding(Edge::top, 84),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () { $this->closeSiteSettings(); return KeyPressResult::handled; });
        }
        if (!$this->addressFocused) {
            $toastView = $this->toast === null ? null : HStack(spacing: 8)(
                Image(systemName: $this->toast['icon'])->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary)
                    ->frame(width: 14, height: 14)->padding(4)->background(Color::primary->opacity(0.08))->cornerRadius(6),
                VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                    Text(verbatim: $this->toast['text'])->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary),
                    $this->toast['subtitle'] !== null ? Text(verbatim: $this->toast['subtitle'])->font(Font::caption)->foregroundStyle(Color::secondary) : null,
                ),
            )->padding(10)->background(Color::secondarySystemBackground)->cornerRadius(12)
                ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                ->shadow(Color::black->opacity(0.22), radius: 10, y: 4)->allowsHitTesting(false)->id('toast-view');

            if ($this->tabSwitcher !== null) {
                $swItems = $this->tabSwitcher['items'];
                $swIdx = $this->tabSwitcher['index'];
                return ZStack(alignment: Alignment::center)(
                    Rectangle()->fill(Color::black->opacity(0.18))->frame(maxWidth: INF, maxHeight: INF)
                        ->onTapGesture(fn() => $this->cancelTabSwitcher())->id('tab-switcher-dismiss'),
                    VStack(spacing: 10)(
                        HStack(spacing: 8)(
                            Each(array_keys($swItems))(function (int $i) use ($swItems, $swIdx, $folderTint) {
                                $tid = $swItems[$i];
                                $row = $this->tabs->items[$tid] ?? null;
                                if ($row === null) { return null; }
                                $sel = $i === $swIdx;
                                $host = (string)(parse_url($row['pendingUrl'] ?? $row['url'], PHP_URL_HOST) ?? '');
                                return VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                                    ZStack(alignment: Alignment::center)(
                                        RoundedRectangle(cornerRadius: 8)->fill(Color::primary->opacity(0.06))->frame(width: 144, height: 76),
                                        ($row['favicon'] !== null
                                            ? Image($row['favicon'])->resizable()->scaledToFit()->frame(width: 28, height: 28)
                                            : Image(systemName: 'globe')->font(Font::system(24, Weight::regular))->foregroundStyle(Color::secondary)),
                                    ),
                                    HStack(spacing: 6)(
                                        ($row['favicon'] !== null
                                            ? Image($row['favicon'])->resizable()->scaledToFit()->frame(width: 14, height: 14)
                                            : Image(systemName: 'globe')->font(Font::system(12))->foregroundStyle(Color::secondary)),
                                        VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                            Text(verbatim: $this->tabLabel($row))->font(Font::system(12, Weight::semibold))->lineLimit(1),
                                            $host !== '' ? Text(verbatim: $host)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1) : null,
                                        ),
                                    ),
                                )->padding(8)->frame(width: 160)->background($sel ? Color::primary->opacity(0.12) : Color::clear)->cornerRadius(12)
                                    ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($sel ? $folderTint : Color::primary->opacity(0.08), $sel ? 2 : 1)->allowsHitTesting(false))
                                    ->onTapGesture(fn() => $this->commitTabSwitcher($tid))->id('switcher-tile-' . $tid);
                            }),
                        ),
                        HStack(spacing: 12)(
                            Button('Cancel', action: fn() => $this->cancelTabSwitcher())->buttonStyle(ButtonStyle::bordered),
                            Button('Switch Tab', action: fn() => $this->commitTabSwitcher())->buttonStyle(ButtonStyle::borderedProminent),
                        ),
                    )->padding(14)->background(Color::secondarySystemBackground)->cornerRadius(16)
                        ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                        ->shadow(Color::black->opacity(0.32), radius: 20, y: 10)->id('tab-switcher-overlay'),
                )->frame(maxWidth: INF, maxHeight: INF)
                    ->onKeyPress(KeyEquivalent::escape, function () { $this->cancelTabSwitcher(); return KeyPressResult::handled; })
                    ->onKeyPress(KeyEquivalent::return, function () { $this->commitTabSwitcher(); return KeyPressResult::handled; });
            }

            if (!$sidebarVisible) {
                $hoverDrawer = !$this->hoverSidebarVisible ? null : VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                    HStack(spacing: 8)(
                        Text(verbatim: $this->spaceName())->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Spacer(),
                        Button(action: fn() => App::later(fn() => $this->toggleSidebar()), label: Label('Pin Sidebar', systemImage: 'sidebar.left'))
                            ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Pin Sidebar'),
                    )->padding(Edge::horizontal, 10)->padding(Edge::top, 10),
                    Button(action: fn() => App::later(fn() => $this->openTab()), label: HStack(spacing: 8)(
                        Image(systemName: 'plus')->font(Font::system(14, Weight::medium)), Text('New Tab')->font(Font::system(13, Weight::medium)), Spacer(),
                    )->padding(Edge::horizontal, 10)->frame(maxWidth: INF, height: 32, alignment: Alignment::leading))
                        ->buttonStyle(ButtonStyle::plain)->foregroundStyle(Color::secondary),
                    ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                        Each($this->visibleTabs(), id: 'id')(fn(array $tr) => Button(action: fn() => App::later(function () use ($tr): void {
                            $this->tabs->selection = $tr['id']; $this->selectionChanged(); $this->setHoverSidebarVisible(false);
                        }), label: HStack(spacing: 8)(
                            ($tr['favicon'] !== null ? Image($tr['favicon'])->resizable()->scaledToFit()->frame(width: 14, height: 14) : Image(systemName: 'globe')->font(Font::system(13))->foregroundStyle(Color::secondary)),
                            Text(verbatim: $this->tabLabel($tr))->font(Font::system(13, Weight::medium))->lineLimit(1),
                            Spacer(),
                        )->padding(Edge::horizontal, 10)->frame(maxWidth: INF, height: 32, alignment: Alignment::leading))
                            ->buttonStyle(ButtonStyle::plain)
                            ->background($this->tabs->selection === $tr['id'] ? Color::primary->opacity(0.1) : Color::clear)->cornerRadius(8)),
                    ))->frame(maxHeight: INF),
                )->padding(Edge::bottom, 10)->frame(width: $sidebarWidth, height: max(120, $h - 16), alignment: Alignment::topLeading)
                    ->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.28), radius: 16, x: 4, y: 4)
                    ->padding(Edge::leading, 8)->padding(Edge::vertical, 8)
                    ->onHover(function (bool $inside): void { if (!$inside && !$this->addressFocused) { $this->setHoverSidebarVisible(false); } })
                    ->id('hover-sidebar-overlay');
                return ZStack(alignment: Alignment::topLeading)(
                    Rectangle()->fill(Color::clear)->frame(width: 10, height: max(20, $h))
                        ->onHover(function (bool $inside): void { if ($inside) { $this->setHoverSidebarVisible(true); } })
                        ->id('hover-sidebar-trigger'),
                    $hoverDrawer,
                    $toastView === null ? null : HStack()(Spacer(), $toastView)->padding(Edge::top, 16)->padding(Edge::trailing, 16)->allowsHitTesting(false),
                )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
            }
            if ($h <= 20) { return null; }
            $neighborOverlay = null;
            $neighborTop = 88.0;
            if (!$this->isPrivate() && $this->spaceSwipeNeighbor !== null && abs($this->spaceSwipeOffset) > 0.5 && isset($this->spaces->items[$this->spaceSwipeNeighbor])) {
                $nb = $this->spaces->items[$this->spaceSwipeNeighbor];
                $nbId = $nb->spaceId;
                $nbTheme = $nb->theme();
                $nbAccent = $nbTheme !== null ? Color::rgb($nbTheme->accent()) : Color::accentColor;
                $nbPinned = $this->saved->pinnedOutline($nbId);
                $nbTabs = array_values(array_filter($this->tabs->items, static fn(array $r) => $r['spaceId'] === $nbId && $r['savedId'] === null));
                $nbX = $this->spaceSwipeOffset + $this->spaceSwipeSide * $sidebarWidth;
                $neighborTop = $this->spaceTitleTop();
                $neighborOverlay = VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                    HStack(spacing: 8)(
                        $nb->icon === 'circle.fill' ? Circle()->fill($nbAccent)->frame(width: 6, height: 6)->frame(width: 16, height: 16)
                            : Image(systemName: $nb->icon)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16),
                        Text(verbatim: $nb->name)->font(Font::system(13, Weight::semibold))->foregroundStyle(Color::primary)->lineLimit(1),
                        Spacer(),
                    )->padding(Edge::horizontal, 8)->frame(height: 36),
                    array_map(fn(array $e) => HStack(spacing: 8)(
                        Image(systemName: BrowserSavedItems::isFolder($e['row']->kind) ? ($e['open'] ? 'folder.fill' : 'folder') : 'globe')
                            ->font(Font::system(14, Weight::medium))->foregroundStyle(BrowserSavedItems::isFolder($e['row']->kind) ? $nbAccent : Color::secondary)->frame(width: 16, height: 16),
                        Text(verbatim: $e['row']->title)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1),
                        Spacer(),
                    )->padding(Edge::leading, 8 + $e['depth'] * 20)->frame(height: 36), array_slice($nbPinned, 0, 12)),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1)->padding(Edge::horizontal, 8),
                    HStack(spacing: 8)(Image(systemName: 'plus')->font(Font::system(16, Weight::medium)), Text('New Tab')->font(Font::system(13, Weight::medium)), Spacer())
                        ->foregroundStyle(Color::secondary)->padding(Edge::horizontal, 8)->frame(height: 36),
                    array_map(fn(array $tr) => HStack(spacing: 8)(
                        Image(systemName: 'globe')->font(Font::system(14, Weight::medium))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16),
                        Text(verbatim: $this->tabLabel($tr))->font(Font::system(13, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1),
                        Spacer(),
                    )->padding(Edge::horizontal, 8)->frame(height: 36), array_slice($nbTabs, 0, 8)),
                    Spacer(),
                )->padding(Edge::horizontal, 8)->frame(width: $sidebarWidth, height: max(0, $h - $neighborTop - 46), alignment: Alignment::topLeading)
                    ->offset(x: $nbX)->allowsHitTesting(false);
            }
            $dragDropLine = null;
            if ($this->draggingRowId !== null && $this->dropLineY !== null && $sidebarVisible) {
                $indent = $this->dropDepth * 20.0;
                $lineW = max(24.0, $sidebarWidth - 16.0 - $indent);
                // NookDesign.Motion.tabReorder = Animation.easeOut(duration: 0.10)
                $dragDropLine = HStack(spacing: 0)(
                    Circle()->stroke(Color::primary->opacity(0.75), 2)->frame(width: 6, height: 6),
                    Capsule()->fill(Color::primary->opacity(0.75))->frame(maxWidth: INF, height: 2),
                )->frame(width: $lineW, height: 6)->offset(x: 8.0 + $indent, y: $this->dropLineY - 3.0)
                    ->id('drag-drop-line')->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
                    ->animation(new \MyPHP\UI\Animation(0.10), value: [$this->dropLineY, $this->dropDepth])
                    ->allowsHitTesting(false);
            }
            $dragCard = null;
            if ($this->draggingRowId !== null && $this->dragCardTitle !== '' && ($this->dragX > 0 || $this->dragY > 0)) {
                // NookDragPreviewWindow: morphs from full sidebar row (W×36) into a 48×48 favorite tile over Favorites.
                $isFavTile = $this->dropTargetSection === 'favorite';
                $rowW = max(140.0, $sidebarWidth - 16.0);
                $cardW = $isFavTile ? 48.0 : $rowW;
                $cardH = $isFavTile ? 48.0 : 36.0;
                $grabFrac = max(0.0, min(1.0, $this->dragGrabX / $rowW));
                $cardX = max(4.0, $this->dragX - $cardW * $grabFrac);
                $cardY = max(4.0, $this->dragY - ($isFavTile ? 24.0 : $this->dragGrabY));
                $cardAnim = new \MyPHP\UI\Animation(spring: new \MyPHP\UI\SpringOptions(0.22, 0.12));
                $dragCard = HStack(spacing: $isFavTile ? 0 : 8)(
                    ($this->dragCardIcon !== null
                        ? Image($this->dragCardIcon)->resizable()->scaledToFit()
                        : Image(systemName: $this->dragCardSymbol)->font(Font::system($isFavTile ? 18 : 14, Weight::medium))->foregroundStyle($this->dragCardSymbol === 'folder.fill' ? $folderTint : Color::secondary))
                        ->frame(width: $isFavTile ? 20 : 16, height: $isFavTile ? 20 : 16),
                    $isFavTile ? null : Text(verbatim: $this->dragCardTitle)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1),
                    $isFavTile ? null : Spacer(),
                )->padding(Edge::horizontal, $isFavTile ? 0 : 10)->frame(width: $cardW, height: $cardH, alignment: $isFavTile ? Alignment::center : Alignment::leading)
                    ->background(Color::secondarySystemBackground)->cornerRadius(12)
                    ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.28), radius: 10, y: 4)->opacity(0.95)
                    ->id('drag-floating-card')->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())->animation($cardAnim, value: $isFavTile)
                    ->offset(x: $cardX, y: $cardY)->allowsHitTesting(false);
            }
            $indicator = $spaceTheme === null ? Color::secondary : Color::rgb($spaceTheme->accent());
            return ZStack(alignment: Alignment::topLeading)(
                $neighborOverlay === null ? null : ZStack(alignment: Alignment::topLeading)($neighborOverlay)
                    ->frame(width: $sidebarWidth, height: max(0, $h - $neighborTop - 46), alignment: Alignment::topLeading)->clipShape(RoundedRectangle(cornerRadius: 0))
                    ->padding(Edge::top, $neighborTop)->allowsHitTesting(false),
                $dragDropLine,
                $dragCard,
                VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                    Spacer()->frame(height: 10),
                    HStack(spacing: 0)(Spacer()->frame(width: $sidebarWidth - 4),
                    Rectangle()->fill(Color::clear)->frame(width: 8, height: $h - 20)
                        ->overlay(RoundedRectangle(cornerRadius: 2)->fill($this->sidebarResizeHovered ? $indicator : Color::clear)->frame(width: 2, height: $h - 20)->allowsHitTesting(false))
                        ->pointerStyle(\MyPHP\UI\Cursor::ResizeColumn)->onHover(fn(bool $inside) => $this->sidebarResizeHovered = $inside)
                        ->gesture(DragGesture(minimumDistance: 3)->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->resizeSidebar($v->translation->width, $v->velocity->width))->onEnded(fn() => $this->finishSidebarResize()))
                        ->onTapGesture(fn() => $this->resetSidebarWidth(), count: 2)->accessibilityLabel('Resize Sidebar')
                        ->id('sidebar-resize'), Spacer()),
                    Spacer()->frame(height: 10),
                )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading),
                $floatingPiP === null ? null : VStack()(Spacer(), HStack()(Spacer(), $floatingPiP))->padding(16),
                $toastView === null ? null : HStack()(Spacer(), $toastView)->padding(Edge::top, 16)->padding(Edge::trailing, 16)->allowsHitTesting(false),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
        }
        $width = $palette ? min(765, max(200, $w - 20)) : min(440, max(240, $w - 32));
        $radius = $palette ? 24 : 15;
        $panel = VStack(alignment: HorizontalAlignment::leading, spacing: $palette ? 6 : 0)(
            HStack(spacing: $palette ? 15 : 12)(
                Image(systemName: $palette && NavigationInput::isAddress($this->address) ? 'globe' : 'magnifyingglass')
                    ->font(Font::system($palette ? 13 : 16, Weight::regular))->foregroundStyle($palette ? Color::primary : Color::secondary)->frame(width: 15),
                $address()->frame(maxWidth: INF),
                $palette && trim($this->address) !== '' && !NavigationInput::isAddress($this->address)
                    ? Button('Look It Up', systemImage: 'sparkle.magnifyingglass', action: fn() => App::later(fn() => $this->runLookItUp($this->address)))->buttonStyle(ButtonStyle::bordered)->font(Font::system(11, Weight::medium))
                    : null,
            )->padding(Edge::horizontal, $palette ? 8 : 16)->padding(Edge::vertical, $palette ? 8 : 0)->frame(height: $palette ? null : 50),
            $suggestions === [] ? null : Rectangle()->fill(Color::primary->opacity(0.08))->frame(height: 0.5)->padding(Edge::horizontal, $palette ? 0 : 10),
            $suggestions === [] ? null : VStack(spacing: $palette ? 5 : 0)(Each($suggestions, id: 'id')(function (array $row) use ($chosen, $palette) {
                $selected = $chosen === $row['id']; $typed = $row['id'] === 'typed'; $isHist = str_starts_with($row['id'], 'history:');
                $icon = $row['favicon'] !== null ? Image($row['favicon'])->resizable()->scaledToFit() : Image(systemName: $row['symbol'])->font(Font::system(13, Weight::regular))->foregroundStyle(Color::secondary);
                $label = $palette ? HStack(spacing: 9)(
                    $icon->frame(width: 14, height: 14)->frame(width: 24, height: 24)->background($typed ? Color::clear : Color::primary->opacity(0.045))->cornerRadius(4),
                    Text(verbatim: $row['title'])->font(Font::system(13, Weight::semibold))->lineLimit(1)->layoutPriority(1), Spacer(),
                    $typed ? null : ($isHist ? Text(verbatim: $row['detail'])->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1) : HStack(spacing: 10)(
                        Text($row['detail'])->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1),
                        Image(systemName: 'arrow.right')->font(Font::system(13, Weight::semibold))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16)
                            ->frame(width: 24, height: 24)->background(Color::primary->opacity(0.045))->cornerRadius(4),
                    )),
                ) : HStack(spacing: 12)(
                    $icon->frame(width: 20, height: 20),
                    Text(verbatim: $row['title'])->font(Font::system(12, Weight::medium))->lineLimit(1)->layoutPriority(1),
                    $row['host'] === '' ? null : Text(verbatim: '— ' . $row['host'])->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1)->truncationMode(TruncationMode::head), Spacer(),
                );
                return Button(action: fn() => $this->chooseAddressSuggestion($row['id']), label: $label->padding(Edge::horizontal, $palette ? 10 : 12)->frame(maxWidth: INF, height: $palette ? 46 : 45))
                    ->buttonStyle(ButtonStyle::plain)->background(Color::primary->opacity($selected ? 0.08 : ($this->addressHoverChoice === $row['id'] ? 0.045 : 0)))
                    ->cornerRadius($palette ? 6 : 7)->onHover(function (bool $inside) use ($row) {
                        if ($inside) { $this->addressHoverChoice = $row['id']; }
                        elseif ($this->addressHoverChoice === $row['id']) { $this->addressHoverChoice = null; }
                    })->accessibilityLabel($row['title'] . ' — ' . $row['detail']);
            }))->padding($palette ? 0 : 6),
        )->padding($palette ? 10 : 0)->frame(width: $width)->background($palette ? Color::secondarySystemBackground : Color::background)->cornerRadius($radius)
            ->overlay(RoundedRectangle(cornerRadius: $radius)->stroke(Color::primary->opacity($palette ? 0.08 : 0.2), lineWidth: $palette ? 1 : 0.5)->allowsHitTesting(false))
            ->shadow(Color::black->opacity($palette ? 0.16 : 0.32), radius: $palette ? 32 : 24, y: $palette ? 12 : 10)
            ->onTapGesture(static function () {})->accessibilityLabel('Address Search Panel');
        return ZStack(alignment: Alignment::topLeading)(
            Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $this->dismissAddress())->id('address-dismiss'),
            $panel->padding(Edge::leading, $palette ? max(10, ($w - $width) / 2) : 8)->padding(Edge::top, $palette ? max(10, ($h - 328) / 2) : 44)->id('address-panel'),
        )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
    })->frame(maxWidth: INF, maxHeight: INF), Alignment::topLeading);
};
