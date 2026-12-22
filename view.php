<?php

declare(strict_types=1);

use AgcBrowser\{
    BrowserSavedItems,
    BrowserSavedRecord,
    BrowserSpaceRecord,
    BrowserSpaces,
    DownloadStore,
    NavigationInput
};
use MyPHP\{App, DownloadStatus};

return function () {
    if (
        $this->draggingRowId !== null
        && $this->window?->runtime !== null
        && !$this->window->runtime->input->mouseDown
    ) {
        App::later(function (): void {
            if (
                $this->draggingRowId !== null
                && $this->window?->runtime !== null
                && !$this->window->runtime->input->mouseDown
            ) {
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
    // A folded pinned section still shows its selected tab, as Nook/Arc do; the split pair is one row.
    $pinnedOutline = $this->shownPinnedOutline();
    $folders = $this->isPrivate() ? [] : $this->saved->foldersInSpace($spaceId);
    $displayAddress = $this->addressDisplay();
    $navigation = fn() => [
        Button(action: fn() => App::later(fn() => $this->back()), label: Label('Back', systemImage: 'arrow.left'))
            ->disabled(!($tab['back'] ?? false))
            ->help('Back'),
        Button(
            action: fn() => App::later(fn() => $this->forward()),
            label: Label('Forward', systemImage: 'arrow.right'),
        )
            ->disabled(!($tab['forward'] ?? false))
            ->help('Forward'),
        Button(
            action: fn() => $tab !== null
                ? App::later(fn() => $tab['loading'] ?? false
                    ? $this->stop($tab['id'])
                    : $this->reload(
                        $tab['id'],
                    )) : null,
            label: $tab['loading'] ?? false
                ? Label('Stop', systemImage: 'xmark')
                : Label('Reload', systemImage: 'arrow.clockwise'),
        )
            ->disabled($web === null && !($tab['loading'] ?? false))
            ->help($tab['loading'] ?? false ? 'Stop Loading' : 'Reload'),
    ];
    // Nook v1.7 has two distinct editors: heading font in its global
    // command bar, secondary font in the clicked sidebar address panel.
    $palette = $this->commandPalette->isVisible;
    $address = function () use ($palette) {
        $field = TextField(
            'Search or Enter URL',
            text: $this->address,
            prompt: $palette ? 'Search or enter URL...' : 'Search or Enter URL...',
        )
            ->labelsHidden()
            ->textFieldStyle(TextFieldStyle::plain)
            ->font($palette ? Font::system(17, Weight::semibold) : Font::system(12, Weight::medium))
            ->selectAllOnAppear()
            ->id($this->addressFieldId())
            ->onChange(of: $this->address, action: fn() => $this->addressChoice = null)
            ->onSubmit(fn() => App::later(fn() => $this->chooseAddressSuggestion()))
            ->onKeyPress(KeyEquivalent::upArrow, function () {
                $this->moveAddressSuggestion(-1);
                return KeyPressResult::handled;
            })
            ->onKeyPress(KeyEquivalent::downArrow, function () {
                $this->moveAddressSuggestion(1);
                return KeyPressResult::handled;
            })
            ->onKeyPress(KeyEquivalent::escape, function () {
                $this->dismissAddress();
                return KeyPressResult::handled;
            });
        // Nook's palette field has its own focus (isSearchFocused), given when the palette shows; the sidebar editor's is addressFocused.
        return $palette ? $field->focused($this->paletteSearchFocused) : $field->focused($this->addressFocused);
    };
    $suggestions = $this->addressPanelVisible() ? $this->addressSuggestions() : [];
    $chosen = $this->selectedAddressSuggestion($suggestions);
    $addToFolderMenu = function (Closure $move, ?string $currentParent = null, ?string $selfId = null) use ($folders) {
        if ($folders === []) {
            return null;
        }
        $chain = $selfId === null ? [] : $this->saved->folderChain($selfId) ?? [];
        return Menu('Add to Folder', systemImage: 'folder.badge.plus')(
            ...array_map(fn(array $f) => Button(
                str_repeat('   ', $f['depth']) . $f['row']->title,
                systemImage: 'folder.fill',
                action: fn() => App::later(fn() => $move($f['row']->savedId)),
            )
                ->disabled(
                    $currentParent === $f['row']->savedId
                    || $selfId === $f['row']->savedId
                    || in_array($selfId, $this->saved->folderChain($f['row']->savedId) ?? [], true)
                    || in_array($f['row']->savedId, $chain, true),
                ), $folders),
        );
    };
    // Arc's Favorite and Pinned Tab context menus, item for item (verified on Arc 1.178.1):
    // Copy Link, Share | Rename…, Mute/Unmute, Customize Page… (Pinned only once loaded), Edit Pinned Page ▸ |
    // Add/Open in Split View, Duplicate, Move to ▸ (Spaces + New Space…) | Close Tab (Favorite while open), Remove Favorite / Remove Pin.
    // Arc's Change Icon… is left out for now: saved items have no custom icon picker yet.
    $savedMenu = function (BrowserSavedRecord $row) {
        $id = $row->savedId;
        $isFav = $row->kind === BrowserSavedItems::FAVORITE;
        $live = $this->savedTab($id);
        $tab = $live === null ? null : $this->tabs->items[$live];
        $muted = (bool) ($tab['muted'] ?? false);
        $sounding = $tab !== null && ($muted || ($tab['audible'] ?? false));
        $spaces = array_values(array_filter($this->spaces->items, fn(BrowserSpaceRecord $sp) => in_array(
            $sp->spaceId,
            $this->profileSpaceIds(),
            true,
        )));
        return [
            Button('Copy Link', action: fn() => App::later(fn() => $this->copySavedLink($id))),
            ShareLink($tab !== null ? (string) ($tab['pendingUrl'] ?? $tab['url']) : $row->url),
            Divider(),
            $isFav
                ? Button('Rename…', action: fn() => App::later(fn() => App::go(fn() => $this->promptRenameSaved($id))))
                : Button('Rename…', action: fn() => App::later(fn() => $this->startRename(
                    $id,
                    $this->savedDisplayTitle($id),
                ))),
            Button($muted ? 'Unmute' : 'Mute', action: fn() => $live === null
                ? null
                : App::later(fn() => $this->toggleTabMute($live)))->disabled(!$sounding),
            $isFav || $this->savedLoaded($id)
                ? Button('Customize Page…', action: fn() => App::later(fn() => $this->customizeSavedPage($id)))
                : null,
            Menu('Edit Pinned Page')(
                Button('Replace Pinned URL with Current', action: fn() => App::later(
                    fn() => $this->replaceSavedURLWithCurrent($id),
                ))->disabled(!$this->savedHasLeftHome($id)),
                Button($isFav ? 'Edit Pinned URL…' : 'Edit…', action: fn() => App::later(fn() => App::go(
                    fn() => $this->promptEditSavedURL($id),
                ))),
            ),
            Divider(),
            // Arc's: the active saved page adds a split beside it with a new tab; another opens beside the page shown.
            $this->savedActive($id)
                ? Button('Add Split View', action: fn() => App::later(fn() => $this->openNewTabInSplit()))->disabled(
                    $this->isSplit(),
                )
                : Button('Open in Split View', action: fn() => App::later(
                    fn() => $this->splitWithSaved($id),
                ))->disabled($this->tabs->selection === ''),
            Button('Duplicate', action: fn() => App::later(fn() => $this->duplicateSaved($id))),
            Menu('Move to')(...[
                ...array_map(fn(BrowserSpaceRecord $sp) => Button(
                    $sp->name,
                    action: fn() => App::later(fn() => $this->moveSaved(
                        $id,
                        BrowserSavedItems::PINNED,
                        null,
                        true,
                        $sp->spaceId,
                    )),
                )->disabled(!$isFav && $sp->spaceId === $row->spaceId), $spaces),
                Divider(),
                Button('New Space…', action: fn() => App::later(fn() => App::go(
                    fn() => $this->moveSavedToNewSpace($id),
                ))),
            ]),
            Divider(),
            $isFav && $live !== null
                ? Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($live)))
                : null,
            Button($isFav ? 'Remove Favorite' : 'Remove Pin', action: fn() => App::later(
                fn() => $this->removeSaved($id),
            )),
        ];
    };
    $folderMenu = function (BrowserSavedRecord $folder) use ($folders) {
        $id = $folder->savedId;
        $depth = $this->saved->folderDepth($id);
        return [
            Button('Rename Folder', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename(
                $id,
                $folder->title,
            ))),
            Button('Add Tab to Folder', systemImage: 'plus', action: fn() => App::later(fn() => $this->openTab(
                folderId: $id,
            ))),
            Button(
                'New Folder',
                systemImage: 'folder.badge.plus',
                action: fn() => App::later(fn() => $this->createFolder($folder->parentId, $id)),
            ),
            Button('New Folder Inside', systemImage: 'folder.badge.plus', action: fn() => App::later(
                fn() => $this->createFolder($id, null),
            ))->disabled(($depth + 1) >= BrowserSavedItems::MAX_FOLDER_DEPTH),
            Button('Alphabetize Tabs', systemImage: 'textformat.abc', action: fn() => App::later(
                fn() => $this->alphabetizeFolder($id),
            )),
            Button('Collapse All Folders', systemImage: 'rectangle.compress.vertical', action: fn() => App::later(
                fn() => $this->setAllFoldersOpen(false),
            ))->disabled($folders === []),
            Button('Expand All Folders', systemImage: 'rectangle.expand.vertical', action: fn() => App::later(
                fn() => $this->setAllFoldersOpen(true),
            ))->disabled($folders === []),
            Button('Delete Folder', systemImage: 'trash', role: ButtonRole::destructive, action: fn() => App::later(
                fn() => $this->removeSaved($id),
            )),
        ];
    };
    $rowAction = fn(string $key, string $label, string $symbol, Closure $action, float $size = 20) => Button(
        action: fn() => App::later($action),
        label: Image(systemName: $symbol)
            ->font(Font::system($size === 14.0 ? 11 : 12, Weight::medium))
            ->foregroundStyle(Color::primary)
            ->frame(width: $size, height: $size),
    )
        ->buttonStyle(ButtonStyle::plain)
        ->background($this->hoveredTabAction === $key ? Color::primary->opacity(0.08) : Color::clear)
        ->cornerRadius(6)
        ->onHover(function (bool $inside) use ($key) {
            if ($inside) {
                $this->hoveredTabAction = $key;
            } elseif ($this->hoveredTabAction === $key) {
                $this->hoveredTabAction = null;
            }
        })
        ->accessibilityLabel(Text(verbatim: $label))
        ->help(Text(verbatim: $label))
        ->id($key); // $label is said already, and holds a title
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
    $inlineRename = fn(
        string $id,
        string $symbol,
        Color|MyPHP\UI\Declarative\ColorValue $tint,
        float $indent = 0,
    ) => HStack(spacing: 8)(
        Image(systemName: $symbol)
            ->font(Font::system(14, Weight::medium))
            ->foregroundStyle($tint)
            ->frame(width: 16, height: 16),
        TextField('Rename', text: $this->renameDraft)
            ->labelsHidden()
            ->textFieldStyle(TextFieldStyle::plain)
            ->font(Font::system(13, Weight::medium))
            ->selectAllOnAppear()
            ->focused($this->renameFocused)
            ->id('rename-' . $id)
            ->onSubmit(fn() => App::later(fn() => $this->commitRename()))
            ->onKeyPress(KeyEquivalent::escape, function () {
                App::later(fn() => $this->cancelRename());
                return KeyPressResult::handled;
            })
            ->onChange(of: $this->renameFocused, action: fn() => $this->renameFocusChanged()),
    )
        ->padding(Edge::horizontal, 10)
        ->frame(maxWidth: INF, height: 36)
        ->cornerRadius(12)
        ->border($folderTint, 1.5)
        ->padding(Edge::leading, $indent);
    $ordOutline = $this->ordinaryOutline();
    // Nook's SpaceView.splitPair: the window's split pair drawn as one row, wherever the left tab's row is (pinned, in a folder or
    // open), or the right's when the left has none (a Favorite, or in a closed folder).
    $splitAnchor = $this->splitAnchorId();
    // The split pair's sidebar row as Arc's, its four looks measured from Arc's screenshots (white over the sidebar):
    // not chosen, the two halves plain with a hairline between (16%); not chosen under the pointer, the row at 10%, the
    // hairline (15%) and one close button at its end for the pair; chosen (so from entering the split), a 36pt row at 20% whose
    // halves are tiles of their own (25%, 28pt, 4pt in and apart); chosen under the pointer, a close button on each tile.
    // The row's close button is Arc's 10pt cross at 64%, 13pt in from the edge; a tile's 7pt at 73%, its middle 13pt in from the tile's edge, the favicon 6pt in. The title is its tooltip.
    $pairClose = fn(string $key, string $label, Closure $action, float $font, float $alpha, float $box = 20) => Button(
        action: fn() => App::later($action),
        label: Image(systemName: 'xmark')
            ->font(Font::system($font, Weight::medium))
            ->foregroundStyle(Color::primary->opacity($alpha))
            ->frame(width: $box, height: $box),
    )
        ->buttonStyle(ButtonStyle::plain)
        ->background($this->hoveredTabAction === $key ? Color::primary->opacity(0.08) : Color::clear)
        ->cornerRadius(6)
        ->onHover(function (bool $inside) use ($key) {
            if ($inside) {
                $this->hoveredTabAction = $key;
            } elseif ($this->hoveredTabAction === $key) {
                $this->hoveredTabAction = null;
            }
        })
        ->accessibilityLabel(Text(verbatim: $label))
        ->help(Text(verbatim: $label))
        ->id($key);
    $splitHalf = function (string $id, bool $tile, bool $closes, float $reserve = 0.0) use ($pairClose) {
        $t = $this->tabs->items[$id];
        return HStack(spacing: 8)(
            $t['favicon'] !== null
                ? Image($t['favicon'])->resizable()->scaledToFit()->frame(width: 16, height: 16)->cornerRadius(4)
                : Image(systemName: 'globe')
                    ->font(Font::system(13))
                    ->foregroundStyle(Color::secondary)
                    ->frame(width: 16, height: 16),
            Text(verbatim: $this->tabLabel($t))
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::primary)
                ->lineLimit(1)
                ->truncationMode(TruncationMode::tail),
            Spacer(minLength: 4),
            $closes
                ? $pairClose(
                    'close-' . $id,
                    String(localized: 'Close: {title}', title: $t['title']),
                    fn() => $this->closeTab($id),
                    11,
                    0.73,
                    16,
                )
                : null,
        )
            ->padding(Edge::leading, $tile ? 6 : 8)
            ->padding(Edge::trailing, ($closes ? 5 : 8) + $reserve)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background($tile ? Color::primary->opacity(0.07) : Color::clear)
            ->cornerRadius(8)
            ->onHover(function (bool $inside) use ($id): void {
                if ($inside) {
                    $this->hoveredSplitHalf = $id;
                } elseif ($this->hoveredSplitHalf === $id) {
                    $this->hoveredSplitHalf = null;
                }
            })
            // Arc's: back to the pair from another tab, either half brings back the pane last in use; with the pair chosen, a half chooses itself.
            ->onTapGesture(function () use ($id, $tile): void {
                $last = $this->splitLastActive;
                $this->tabs->selection = !$tile && $last !== null && $this->isInSplit($last) ? $last : $id;
                $this->selectionChanged();
            })
            ->help(Text(verbatim: $t['title']))
            // Nook's SplitHalfTab: each half is its tab's drag source, dimmed while it is dragged; it drops as any tab does.
            ->opacity($this->draggingRowId === ($t['savedId'] ?? $id) ? 0.3 : 1)
            ->gesture(
                $t['savedId'] !== null
                    ? DragGesture(minimumDistance: 4) // a pinned tab's half drags as its pinned row
                        ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow(
                            $t['savedId'],
                            $v->translation->height,
                            $v->startLocation->x,
                            $v->startLocation->y,
                        ))
                        ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow(
                            $t['savedId'],
                            $v->translation->height,
                        ))
                    : DragGesture(minimumDistance: 4)
                        ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragOrdinaryTab(
                            $id,
                            $v->translation->height,
                            $v->startLocation->x,
                            $v->startLocation->y,
                        ))
                        ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->reorderOrdinaryTab(
                            $id,
                            $v->translation->height,
                        )),
            )
            ->contextMenu(
                Button('Swap Split Panes', systemImage: 'arrow.left.arrow.right', action: fn() => App::later(
                    fn() => $this->swapSplitPanes(),
                )),
                Button('Separate Tabs', systemImage: 'rectangle.split.2x1.slash', action: fn() => App::later(
                    fn() => $this->exitSplit(),
                )),
                Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($id))),
            )
            ->id('split-half-' . $id);
    };
    $splitTabRow = function () use ($splitHalf, $pairClose) {
        $left = (string) $this->splitLeftId;
        $right = (string) $this->splitRightId;
        $chosen = in_array($this->tabs->selection, [$left, $right], true);
        $hovered = $this->hoveredSplitRow;
        $hairline = fn(float $alpha) => Rectangle()
            ->fill(Color::primary->opacity($alpha))
            ->frame(width: 1)
            ->padding(Edge::vertical, 8);
        $pairTitle = $this->tabs->items[$left]['title'] . ' · ' . $this->tabs->items[$right]['title'];
        return HStack(spacing: $chosen ? 4 : 0)(
            $splitHalf($left, $chosen, $chosen && $hovered),
            $chosen ? null : $hairline($hovered ? 0.15 : 0.16),
            // Arc's: the pair's cross comes over the right half, the halves staying where they are; its title only gives way to it.
            $splitHalf($right, $chosen, $chosen && $hovered, !$chosen && $hovered ? 20.0 : 0.0),
        )
            ->padding($chosen ? 4 : 0)
            ->frame(maxWidth: INF, height: 36)
            ->overlay(
                !$chosen && $hovered
                    ? $pairClose(
                        'close-pair',
                        String(localized: 'Close: {title}', title: $pairTitle),
                        function () use ($left, $right): void {
                            $this->closeTab($right);
                            $this->closeTab($left);
                        },
                        12,
                        0.64,
                    )->padding(Edge::trailing, 8)
                    : EmptyView(),
                alignment: Alignment::trailing,
            )
            ->background(
                $chosen ? Color::primary->opacity(0.2) : ($hovered ? Color::primary->opacity(0.1) : Color::clear),
            )
            ->cornerRadius(12)
            ->onHover(function (bool $inside): void {
                $this->hoveredSplitRow = $inside;
            })
            ->padding(Edge::vertical, 2)
            ->id('split-row');
    };
    $ordAboveMap = [];
    $ordSeen = 0;
    foreach ($ordOutline as $oi) {
        if ($oi['type'] === 'tab') {
            $ordAboveMap[$oi['tab']['id']] = $ordSeen++;
        }
    }
    $ordSelCount = $this->selectedTabsCount();
    $renderSavedRow = function (array $entry) use (
        $savedMenu,
        $folderMenu,
        $rowAction,
        $folderTint,
        $inlineRename,
        $splitAnchor,
        $splitTabRow,
    ) {
        /** @var BrowserSavedRecord $row */
        $row = $entry['row'];
        $id = $row->savedId;
        $indent = $entry['depth'] * 20;
        if (
            $splitAnchor !== null
            && !BrowserSavedItems::isFolder($row->kind)
            && $this->savedTab($id) === $splitAnchor
        ) {
            return $splitTabRow()->padding(Edge::leading, $indent);
        }
        $isDragging = $this->draggingRowId === $id;
        $targeted = $this->dropTargetFolderId === $id;
        if (BrowserSavedItems::isFolder($row->kind)) {
            $open = $entry['open'];
            $count = $entry['count'];
            $fHover = $this->hoveredFolderId === $id;
            if ($this->renamingId === $id) {
                return $inlineRename($id, $open ? 'folder.fill' : 'folder', $folderTint, $indent);
            }
            return HStack(spacing: 8)(
                Image(systemName: $open ? 'chevron.down' : 'chevron.right')
                    ->font(Font::system(11, Weight::semibold))
                    ->foregroundStyle(Color::secondary->opacity(0.65))
                    ->frame(width: 10, height: 10),
                Image(systemName: $open ? 'folder.fill' : 'folder')
                    ->font(Font::system(14, Weight::medium))
                    ->foregroundStyle($folderTint)
                    ->frame(width: 16, height: 16),
                Text(verbatim: $row->title)
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::primary)
                    ->lineLimit(1),
                Spacer(),
                $fHover
                    ? Menu('Folder Actions', systemImage: 'ellipsis.circle.fill')(...$folderMenu($row))
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Folder Actions')
                    : Text((string) $count)
                        ->font(Font::system(11, Weight::medium))
                        ->foregroundStyle(Color::secondary->opacity(0.75)),
            )
                ->padding(Edge::horizontal, 8)
                ->frame(maxWidth: INF, height: 36, alignment: Alignment::leading)
                ->background(
                    $targeted
                        ? Color::primary->opacity(0.14)
                        : ($fHover ? Color::primary->opacity(0.05) : Color::clear),
                )
                ->cornerRadius(12)
                ->padding(Edge::leading, $indent)
                ->opacity($isDragging ? 0.3 : 1)
                ->id('saved-row-' . $id)
                ->onTapGesture(fn() => $this->openSaved($id))
                ->onHover(function (bool $inside) use ($id) {
                    if ($inside) {
                        $this->hoveredFolderId = $id;
                    } elseif ($this->hoveredFolderId === $id) {
                        $this->hoveredFolderId = null;
                    }
                })
                ->gesture(DragGesture(minimumDistance: 4)
                    ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow(
                        $id,
                        $v->translation->height,
                        $v->startLocation->x,
                        $v->startLocation->y,
                    ))
                    ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow(
                        $id,
                        $v->translation->height,
                    )))
                ->contextMenu(...$folderMenu($row));
        }
        $loaded = $this->savedLoaded($id);
        $title = $this->savedDisplayTitle($id);
        $icon = $this->savedDisplayIcon($id);
        if ($this->renamingId === $id) {
            return $inlineRename($id, 'globe', Color::secondary, $indent);
        }
        return Label(Text(verbatim: $title), systemImage: $icon === null ? 'globe' : null, image: $icon)
            ->id('saved-row-' . $id)
            ->tag($this->savedTag($id))
            ->font(Font::system(13, Weight::medium))
            ->tint(Color::secondary)
            ->frame(height: 36)
            ->cornerRadius(12)
            ->padding(Edge::leading, $indent)
            ->opacity($isDragging ? 0.3 : ($loaded ? 1 : 0.55))
            ->sidebarTrailing(function (bool $hovered) use ($id, $title, $loaded, $rowAction) {
                if (!$hovered) {
                    if ($this->hoveredTabAction === 'close-' . $id || $this->hoveredTabAction === 'reset-' . $id) {
                        $this->hoveredTabAction = null;
                    }
                    return null;
                }
                return HStack(spacing: 0)(
                    $this->savedHasLeftHome($id)
                        ? $rowAction(
                            'reset-' . $id,
                            String(localized: 'Reset to Pinned URL: {title}', title: $title),
                            'arrow.uturn.backward',
                            fn() => $this->resetSavedHome($id),
                        ) : null,
                    $rowAction(
                        'close-' . $id,
                        $loaded
                            ? String(localized: 'Unload: {title}', title: $title)
                            : String(localized: 'Close: {title}', title: $title),
                        $loaded ? 'minus' : 'xmark',
                        fn() => $this->closeSavedRow($id),
                    ),
                );
            })
            ->gesture(DragGesture(minimumDistance: 4)
                ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow(
                    $id,
                    $v->translation->height,
                    $v->startLocation->x,
                    $v->startLocation->y,
                ))
                ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow(
                    $id,
                    $v->translation->height,
                )))
            ->contextMenu(...$savedMenu($row));
    };
    $sidebarHovered =
        $this->separatorHovered
        || $this->window?->runtime !== null
        && $this->window->runtime->input->mouseInside
        && $this->window->runtime->input->mouseX >= 0
        && $this->window->runtime->input->mouseX <= $sidebarWidth;
    $sidebar = ListView(selection: $this->tabs->selection)(
        Each($pinnedOutline, id: fn(array $entry) => $entry['row']->savedId)($renderSavedRow),
        // Nook SpaceSeparator: 14pt tall, full-width 1pt hairline; trailing "↓ Clear" shows whenever the pointer is over the sidebar and inactive ordinary tabs exist.
        HStack(spacing: 6)(
            Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
            $sidebarHovered && $this->clearableOrdinaryTabs() !== []
                ? Button(
                    action: fn() => App::later(fn() => $this->clearInactiveOrdinaryTabs()),
                    label: HStack(spacing: 3)(
                        Image(systemName: 'arrow.down')->font(Font::system(10, Weight::medium)),
                        Text('Clear')->font(Font::system(11, Weight::medium)),
                    )->foregroundStyle($this->clearHovered ? Color::primary : Color::secondary->opacity(0.75)),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->onHover(fn(bool $inside) => $this->clearHovered = $inside)
                    ->help('Clear Inactive Tabs')
                : null,
        )
            ->padding(Edge::horizontal, 8)
            ->frame(maxWidth: INF, height: 14)
            ->onHover(fn(bool $inside) => $this->separatorHovered = $inside),
        // Nook SpaceView: when Pinned is empty during a drag, reuse the New Tab slot in-place so the tab list never shifts.
        $pinnedOutline === [] && !$this->isPrivate() && $this->draggingRowId !== null
            ? HStack(spacing: 0)(
                Canvas(static function (GraphicsContext $g, CGSize $s): void {
                    if ($s->width <= 2 || $s->height <= 2) {
                        return;
                    }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke($p, with: Color::primary->opacity(0.4), lineWidth: 1);
                })->frame(maxWidth: INF, height: 36),
                $trackPin('new-tab', 36.0),
            )
                ->background($this->dropTargetSection === 'pinned' ? Color::primary->opacity(0.08) : Color::clear)
                ->cornerRadius(12)
                ->padding(Edge::vertical, 2)
                ->allowsHitTesting(false)
            : Button(
                action: fn() => App::later(fn() => $this->openTab()),
                label: HStack(spacing: 8)(
                    Image(systemName: 'plus')->font(Font::system(16, Weight::medium)),
                    Text('New Tab')->font(Font::system(13, Weight::medium)),
                    Spacer(),
                    $this->newTabHovered
                        ? Text('⌘T')->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary)
                        : null,
                    $trackPin('new-tab', 36.0),
                )
                    ->padding(Edge::horizontal, 8)
                    ->frame(maxWidth: INF, height: 36, alignment: Alignment::leading),
            )
                ->foregroundStyle($this->draftNewTab ? Color::primary : Color::secondary)
                ->buttonStyle(ButtonStyle::plain)
                ->background(Color::primary->opacity($this->draftNewTab ? 0.12 : ($this->newTabHovered ? 0.045 : 0)))
                ->cornerRadius(10)
                ->padding(Edge::vertical, 2)
                ->onHover(fn(bool $inside) => $this->newTabHovered = $inside)
                ->help('New Tab')
                ->contextMenu(
                    $this->isPrivate()
                        ? null
                        : Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(
                            fn() => $this->createFolder(),
                        )),
                ),
        !$this->isPrivate() && $this->liveGithubRepo !== ''
            ? VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                HStack(spacing: 6)(
                    Image(systemName: $this->livePrsExpanded ? 'chevron.down' : 'chevron.right')
                        ->font(Font::system(10, Weight::semibold))
                        ->foregroundStyle(Color::secondary),
                    Image(systemName: 'arrow.triangle.pull')
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle($folderTint),
                    Text('PRs · {repo}', repo: $this->liveGithubRepo)
                        ->font(Font::system(12, Weight::semibold))
                        ->lineLimit(1),
                    Spacer(),
                    Text(verbatim: (string) count($this->livePrs))
                        ->font(Font::caption)
                        ->foregroundStyle(Color::secondary),
                    Button(
                        action: fn() => App::later(fn() => $this->refreshLivePrs()),
                        label: Label('Refresh Pull Requests', systemImage: 'arrow.clockwise'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                )
                    ->padding(Edge::horizontal, 8)
                    ->frame(maxWidth: INF, height: 32)
                    ->onTapGesture(fn() => $this->toggleLivePrsExpanded())
                    ->id('live-pr-folder'),
                $this->livePrsExpanded
                    ? Each($this->livePrs, id: 'number')(
                        fn(array $pr) => Button(
                            action: fn() => App::later(fn() => $this->openTab($pr['url'], true)),
                            label: HStack(spacing: 6)(
                                Text(verbatim: '#' . $pr['number'])->font(Font::caption)->foregroundStyle($folderTint),
                                Text(verbatim: $pr['title'])->font(Font::system(12, Weight::medium))->lineLimit(1),
                                Spacer(),
                            )
                                ->padding(Edge::leading, 24)
                                ->padding(Edge::trailing, 8)
                                ->frame(maxWidth: INF, height: 30, alignment: Alignment::leading),
                        )->buttonStyle(ButtonStyle::plain),
                    ) : null,
            ) : null,
        Each($this->spaceNotes(), id: 'noteId')(fn(\AgcBrowser\BrowserNoteRecord $n) => HStack(spacing: 8)(
            Image(
                systemName: $n->kind === \AgcBrowser\BrowserNoteRecord::EASEL
                    ? 'rectangle.on.rectangle.angled'
                    : 'doc.text',
            )
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle($folderTint)
                ->frame(width: 16, height: 16),
            Text(verbatim: $n->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
            Spacer(),
        )
            ->padding(Edge::horizontal, 8)
            ->frame(maxWidth: INF, height: 34, alignment: Alignment::leading)
            ->background($this->activeNoteId === $n->noteId ? Color::primary->opacity(0.1) : Color::clear)
            ->cornerRadius(10)
            ->onTapGesture(fn() => $this->openNote($n->noteId))
            ->contextMenu(Button(
                'Delete',
                role: ButtonRole::destructive,
                action: fn() => App::later(fn() => $this->deleteNote($n->noteId)),
            ))),
        Each($this->shownOrdinaryOutline(), id: 'key')(function (array $item) use (
            $renderSavedRow,
            $rowAction,
            $addToFolderMenu,
            $inlineRename,
            $folderTint,
            $ordAboveMap,
            $ordSelCount,
            $splitAnchor,
            $splitTabRow,
        ) {
            if ($item['type'] === 'saved') {
                return $renderSavedRow($item['entry']);
            }
            $row = $item['tab'];
            if ($row['id'] === $splitAnchor) {
                return $splitTabRow();
            } // the pair is one row, at its anchor
            if ($this->renamingId === $row['id']) {
                return $inlineRename($row['id'], 'globe', Color::secondary);
            }
            $id = $row['id'];
            $isDragging = $this->draggingRowId === $id;
            $multiSelected = isset($this->selectedTabIds[$id]);
            $selCount = $ordSelCount;
            $batchActive = $multiSelected && $selCount > 1;
            $aboveCount = $ordAboveMap[$id] ?? 0;
            $rowView = Label(
                Text(verbatim: $this->tabLabel($row)),
                systemImage: $row['favicon'] === null ? 'globe' : null,
                image: $row['favicon'],
            )
                ->id('ord-row-' . $id)
                ->tag($id)
                ->font(Font::system(13, Weight::medium))
                ->tint(Color::secondary)
                ->frame(height: 36)
                ->cornerRadius(12)
                ->opacity($isDragging ? 0.3 : ($row['showWeb'] ? 1 : 0.55))
                ->sidebarTrailing(function (bool $hovered) use ($row, $rowAction) {
                    $key = 'close-' . $row['id'];
                    if (!$hovered) {
                        if ($this->hoveredTabAction === $key) {
                            $this->hoveredTabAction = null;
                        }
                        return null;
                    }
                    return $rowAction(
                        $key,
                        String(localized: 'Close: {title}', title: $row['title']),
                        'xmark',
                        fn() => $this->closeTab($row['id']),
                    );
                })
                ->gesture(DragGesture(minimumDistance: 4)
                    ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragOrdinaryTab(
                        $id,
                        $v->translation->height,
                        $v->startLocation->x,
                        $v->startLocation->y,
                    ))
                    ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->reorderOrdinaryTab(
                        $id,
                        $v->translation->height,
                    )))
                ->contextMenu(
                    $batchActive && !$this->isPrivate()
                        ? Button(
                            String(localized: 'Pin Selected Tabs ({n})', n: $selCount),
                            systemImage: 'pin',
                            action: fn() => App::later(fn() => $this->pinSelectedTabs()),
                        ) : null,
                    $batchActive
                        ? Button(
                            String(localized: 'Unload Selected Tabs ({n})', n: $selCount),
                            systemImage: 'moon.zzz',
                            action: fn() => App::later(fn() => $this->unloadSelectedTabs()),
                        ) : null,
                    $batchActive
                        ? Button(
                            String(localized: 'Close Selected Tabs ({n})', n: $selCount),
                            systemImage: 'xmark',
                            role: ButtonRole::destructive,
                            action: fn() => App::later(fn() => $this->closeSelectedTabs()),
                        ) : null,
                    $batchActive
                        ? Button('Clear Selection', action: fn() => App::later(fn() => $this->clearTabSelection()))
                        : null,
                    !$batchActive && !$this->isPrivate()
                        ? Button('Add to Favorites', action: fn() => App::later(fn() => $this->pinTab(
                            $row['id'],
                            BrowserSavedItems::FAVORITE,
                        ))) : null,
                    !$batchActive && !$this->isPrivate()
                        ? Button('Pin to Space', action: fn() => App::later(fn() => $this->pinTab(
                            $row['id'],
                            BrowserSavedItems::PINNED,
                        ))) : null,
                    !$batchActive && !$this->isPrivate()
                        ? $addToFolderMenu(fn(string $fid) => $this->pinTab(
                            $row['id'],
                            BrowserSavedItems::PINNED,
                            $fid,
                        )) : null,
                    !$batchActive && !$this->isPrivate()
                        ? Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(
                            fn() => $this->createFolder(),
                        ))
                        : null,
                    !$batchActive
                        ? Button('Rename', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename(
                            $row['id'],
                            $row['customTitle'] ?? $row['title'],
                        )))
                        : null,
                    !$batchActive
                        ? Button(
                            'Tidy Tab Title',
                            systemImage: 'sparkles',
                            action: fn() => App::later(fn() => $this->tidyTabTitle($row['id'])),
                        ) : null,
                    !$batchActive && ($row['customTitle'] ?? null) !== null
                        ? Button(
                            'Reset Tab Name',
                            systemImage: 'arrow.uturn.backward',
                            action: fn() => App::later(fn() => $this->resetTabName($row['id'])),
                        ) : null,
                    Button(
                        $multiSelected ? 'Deselect Tab' : 'Select Tab',
                        systemImage: $multiSelected ? 'checkmark.circle.fill' : 'circle',
                        action: fn() => App::later(fn() => $this->toggleTabSelection($row['id'])),
                    ),
                    !$batchActive
                    && $this->tabs->selection !== ''
                    && $this->tabs->selection !== $row['id']
                    && !$this->isInSplit($row['id'])
                        ? Button(
                            'Open in Split View',
                            systemImage: 'rectangle.split.2x1',
                            action: fn() => App::later(fn() => $this->enterSplit($row['id'], 'right')),
                        ) : null,
                    !$batchActive && $this->isInSplit($row['id'])
                        ? Button('Swap Split Panes', systemImage: 'arrow.left.arrow.right', action: fn() => App::later(
                            fn() => $this->swapSplitPanes(),
                        ))
                        : null,
                    !$batchActive && $this->isInSplit($row['id'])
                        ? Button('Exit Split View', systemImage: 'rectangle', action: fn() => App::later(
                            fn() => $this->exitSplit(),
                        ))
                        : null,
                    !$batchActive && !$this->isPrivate() && $row['url'] !== 'about:blank'
                        ? Button(
                            'Archive Tab',
                            systemImage: 'archivebox',
                            action: fn() => App::later(fn() => $this->archiveTab($row['id'])),
                        ) : null,
                    !$batchActive && $row['showWeb']
                        ? Button(
                            $row['muted'] ?? false ? 'Unmute Tab' : 'Mute Tab',
                            systemImage: $row['muted'] ?? false ? 'speaker.wave.2' : 'speaker.slash',
                            action: fn() => App::later(fn() => $this->toggleTabMute($row['id'])),
                        ) : null,
                    !$batchActive && $row['showWeb']
                        ? Button('Unload Tab', action: fn() => App::later(fn() => $this->unloadTab($row['id'])))
                        : null,
                    !$batchActive && $aboveCount > 0
                        ? Button(
                            String(localized: 'Close Tabs Above ({n})', n: $aboveCount),
                            action: fn() => App::later(fn() => $this->closeTabsAbove($row['id'])),
                        ) : null,
                    !$batchActive
                        ? Button('Close Tab', action: fn() => App::later(fn() => $this->closeTab($row['id'])))
                        : null,
                );
            if ($multiSelected) {
                $rowView->overlay(
                    RoundedRectangle(cornerRadius: 12)->stroke($folderTint, 1.5)->allowsHitTesting(false),
                );
            }
            return $rowView;
        }),
        $this->historyVisible
            ? HStack(spacing: 8)(
                Image(systemName: 'clock.arrow.circlepath')
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::rgb(0x6aa3f8))
                    ->frame(width: 16, height: 16),
                Text('History')
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::primary)
                    ->lineLimit(1),
                Spacer(minLength: 0),
                $this->historySidebarHovered
                    ? Button(
                        action: fn() => $this->closeHistory(),
                        label: Image(systemName: 'xmark')
                            ->font(Font::system(10, Weight::semibold))
                            ->foregroundStyle(Color::secondary),
                    )
                        ->buttonStyle(ButtonStyle::plain)
                        ->frame(width: 20, height: 20)
                        ->accessibilityLabel('Close History')
                        ->id('sidebar-history-close')
                    : null,
            )
                ->padding(Edge::horizontal, 8)
                ->frame(maxWidth: INF, height: 34, alignment: Alignment::leading)
                ->background(Color::primary->opacity(0.12))
                ->cornerRadius(10)
                ->onHover(fn(bool $inside) => $this->historySidebarHovered = $inside)
                ->id('sidebar-history-row')
            : null,
    )
        ->navigationSplitViewColumnWidth($sidebarWidth)
        ->toolbar(...$sidebarVisible ? $navigation() : [])
        ->offset(x: $this->spaceSwipeOffset)
        ->onScrollWheel(
            fn(float $dx, float $dy, bool $precise, bool $momentum, int $phase = 0) => $this->handleSidebarScroll(
                $dx,
                $dy,
                $precise,
                $momentum,
                $phase,
            ),
        );
    $favoriteGrid = function () use (
        $favorites,
        $savedMenu,
        $sidebarWidth,
        $spaceTheme,
        $themeStops,
        $dark,
        $rowAction,
        $folderTint,
    ) {
        $anyDrag = $this->draggingRowId !== null;
        $favTargeted = $this->dropTargetSection === 'favorite';
        if ($favorites === []) {
            if ($this->isPrivate()) {
                return null;
            }
            return VStack(spacing: 8)(
                Image(systemName: 'star.circle.fill')
                    ->font(Font::system(20, Weight::regular))
                    ->foregroundStyle($favTargeted ? Color::primary : Color::secondary),
                VStack(spacing: 2)(
                    Text('Drag to add Favorites')
                        ->font(Font::system(13, Weight::semibold))
                        ->foregroundStyle($favTargeted ? Color::primary : Color::secondary),
                    Text("Favorites keep your most\nused sites and apps close")
                        ->font(Font::system(12, Weight::medium))
                        ->foregroundStyle(Color::secondary->opacity(0.65))
                        ->multilineTextAlignment(TextAlignment::center),
                ),
            )
                ->padding(Edge::vertical, 16)
                ->padding(Edge::horizontal, 12)
                ->frame(maxWidth: INF)
                ->background(
                    $favTargeted
                        ? Color::primary->opacity(0.1)
                        : ($anyDrag ? Color::primary->opacity(0.05) : Color::clear),
                )
                ->cornerRadius(12)
                ->overlay(Canvas(static function (GraphicsContext $g, CGSize $s) use ($favTargeted, $anyDrag): void {
                    if ($s->width <= 2 || $s->height <= 2) {
                        return;
                    }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke(
                        $p,
                        with: $favTargeted
                            ? Color::primary->opacity(0.5)
                            : ($anyDrag ? Color::primary->opacity(0.4) : Color::secondary->opacity(0.3)),
                        lineWidth: 1,
                    );
                })->allowsHitTesting(false));
        }
        // Nook PinnedGrid: live preview inserts a placeholder slot or reorders tiles in-place,
        // dynamically expanding 1 -> 2 -> 3 -> 4 columns side-by-side before drop.
        $displayItems = $this->favoriteGridItems($favorites);
        $favOrderKey = implode(',', array_column($displayItems, 'id'));
        // NookDesign.Motion.spring = Animation.snappy(duration: 0.3)
        $favSpring = new \MyPHP\UI\Animation(spring: new \MyPHP\UI\SpringOptions(0.3, 0.15));
        $width = $sidebarWidth - (2 * 8);
        $columns = min(4, count($displayItems), max(1, (int) floor(($width + 8) / (48 + 8))));
        $height = (ceil(count($displayItems) / $columns) * 48) + ((ceil(count($displayItems) / $columns) - 1) * 8);
        $fill = $spaceTheme === null
            ? Color::primary->opacity(0.045)
            : Color::rgb(\MyPHP\UI\Theme::mix($themeStops[0], $dark ? 0xffffff : 0, $dark ? 0.07 : 0.054));
        $selectedRGB = $spaceTheme === null ? 0 : \MyPHP\UI\Theme::mix($themeStops[0], 0xffffff, $dark ? 0.18 : 0.36);
        $hoverFill = $spaceTheme === null
            ? Color::primary->opacity(0.08)
            : Color::rgb(\MyPHP\UI\Theme::mix($themeStops[0], $dark ? 0xffffff : $selectedRGB, $dark ? 0.12 : 0.5));
        $focused = $this->window?->isFocused() ?? true;
        // As Arc's: the selected tile is a translucent gray, ringed in a lighter gray.
        $selected = $spaceTheme === null
            ? Color::white->opacity($dark ? 0.22 : 0.8)
            : Color::white->opacity(($dark ? 0.45 : 0.8) * ($focused ? 1 : 0.5));
        $edge = $spaceTheme === null
            ? ($dark ? Color::white->opacity(0.35) : Color::black->opacity(0.12))
            : Color::rgb(
                \MyPHP\UI\Theme::mix($selectedRGB, $dark ? 0xffffff : 0, $dark ? 0.14 : 0.2),
                $focused ? 1 : 0.2,
            );
        $grid = LazyVGrid(columns: array_fill(0, $columns, GridItem::flexible(minimum: 48)), spacing: 8)(
            Each($displayItems, id: 'id')(function (array $entry) use (
                $savedMenu,
                $rowAction,
                $fill,
                $hoverFill,
                $selected,
                $edge,
                $folderTint,
                $favSpring,
                $favOrderKey,
            ) {
                if ($entry['row'] === null) {
                    return RoundedRectangle(cornerRadius: 12)
                        ->fill(Color::primary->opacity(0.1))
                        ->frame(maxWidth: INF, height: 48)
                        ->id('fav-tile-placeholder')
                        ->transition(\MyPHP\UI\Declarative\AnyTransition::scale(0.85))
                        ->animation($favSpring, value: $favOrderKey)
                        ->allowsHitTesting(false);
                }
                /** @var BrowserSavedRecord $row */
                $row = $entry['row'];
                $id = $row->savedId;
                $title = $this->savedDisplayTitle($id);
                $active = $this->savedActive($id);
                $hover = $this->hoveredFavorite === $id;
                $icon = $this->savedDisplayIcon($id);
                $isDragging = $this->draggingRowId === $id;
                $unread = $this->savedUnreadBadge($id);
                $tileIcon = ($icon !== null
                    ? Image($icon)->resizable()->scaledToFit()
                    : Image(systemName: 'globe')->font(Font::system(14))->foregroundStyle(Color::secondary))
                    ->frame(width: 16, height: 16); // Arc's 16 pt, as measured on Arc; a tile looks the same loaded or not
                if ($unread !== null) { // Arc's unread dot, as measured on Arc: 5 pt, its center 17 pt right of the icon's and 13 pt below
                    $tileIcon->overlay(
                        Circle()
                            ->fill($unread === 'red' ? Color::red : Color::primary)
                            ->frame(width: 5, height: 5)
                            ->offset(x: 17, y: 13)
                            ->allowsHitTesting(false)
                            ->id('fav-unread-' . $id),
                        Alignment::center,
                    );
                }
                $tile = Button(action: fn() => App::later(fn() => $this->openSaved($id)), label: $tileIcon)
                    ->buttonStyle(ButtonStyle::plain)
                    ->frame(maxWidth: INF, height: 48)
                    ->background($active ? $selected : ($hover ? $hoverFill : $fill))
                    ->cornerRadius(12)
                    ->opacity($isDragging ? 0.3 : 1)
                    ->overlay(
                        RoundedRectangle(cornerRadius: 12)
                            ->stroke($active ? $edge : Color::clear, lineWidth: 2)
                            ->allowsHitTesting(false),
                    )
                    ->id('fav-tile-' . $id)
                    ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
                    ->animation($favSpring, value: $favOrderKey)
                    ->accessibilityLabel(Text(verbatim: $title))
                    ->help(Text(verbatim: $title))
                    ->contextMenu(...$savedMenu($row))
                    ->gesture(DragGesture(minimumDistance: 4)
                        ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragFavorite(
                            $id,
                            $v->translation->width,
                            $v->translation->height,
                            $v->startLocation->x,
                            $v->startLocation->y,
                        ))
                        ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->reorderFavorite(
                            $id,
                            $v->translation->width,
                            $v->translation->height,
                        )))
                    ->onHover(function (bool $inside) use ($id) {
                        if ($inside) {
                            $this->hoveredFavorite = $id;
                        } elseif ($this->hoveredFavorite === $id) {
                            $this->hoveredFavorite = null;
                            if ($this->hoveredTabAction === 'tile-reset-' . $id) {
                                $this->hoveredTabAction = null;
                            }
                        }
                    });
                if ($hover && $this->savedHasLeftHome($id)) {
                    $tile->overlay(
                        $rowAction(
                            'tile-reset-' . $id,
                            String(localized: 'Reset to Pinned URL: {title}', title: $title),
                            'arrow.uturn.backward',
                            fn() => $this->resetSavedHome($id),
                            14,
                        )->padding(2),
                        Alignment::topTrailing,
                    );
                }
                return $tile;
            }),
        )
            ->frame(height: $height)
            ->id('fav-grid')
            ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
            ->animation($favSpring, value: $favOrderKey);
        // Beyond three tile rows, scroll the dock so tabs stay reachable
        // even at the minimum window height.
        $maxHeight = (3 * 48) + (2 * 8);
        return $height > $maxHeight ? ScrollView()($grid)->frame(height: $maxHeight) : $grid;
    };
    if ($sidebarVisible) {
        $addrFill = $dark ? Color::white->opacity($this->addressHovered ? 0.15 : 0.10) : Color::black->opacity(0.08);
        $hasPinned = $allPinnedOutline !== [];
        $spaceDotColor = $spaceTheme !== null ? Color::rgb($spaceTheme->accent()) : Color::accentColor;
        $spaceLeading = $this->spaceHeaderHovered && $hasPinned
            ? Image(systemName: $pinnedCollapsed ? 'chevron.right' : 'chevron.down')
                ->font(Font::system(12, Weight::semibold))
                ->foregroundStyle(Color::secondary)
                ->frame(width: 16, height: 16)
            : (
                $this->spaceIcon() === 'circle.fill'
                    ? Circle()->fill($spaceDotColor)->frame(width: 6, height: 6)->frame(width: 16, height: 16)
                    : Image(systemName: $this->spaceIcon())
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle(Color::secondary)
                        ->frame(width: 16, height: 16)
            );
        $sidebar->safeAreaInset(Edge::top, content: fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
            HStack(spacing: 4)(
                Button(action: fn() => $this->focusAddress(), label: HStack(spacing: 6)(
                    $displayAddress['host'] === ''
                        ? Image(systemName: 'magnifyingglass')
                            ->font(Font::system(11.5, Weight::regular))
                            ->foregroundStyle(Color::secondary)
                        : null,
                    $displayAddress['insecure']
                        ? Image(systemName: 'lock.open.fill')
                            ->foregroundStyle(Color::secondary)
                            ->frame(width: 13, height: 13)
                        : null,
                    $displayAddress['host'] === ''
                        ? Text('Search or Enter URL…')->foregroundStyle(Color::secondary)->lineLimit(1)
                        : HStack(spacing: 0)(
                            Text(verbatim: $displayAddress['host'])
                                ->lineLimit(1)
                                ->truncationMode(TruncationMode::head)
                                ->layoutPriority(1),
                            $displayAddress['path'] === ''
                                ? null
                                : Text(verbatim: $displayAddress['path'])
                                    ->lineLimit(1)
                                    ->foregroundStyle(Color::secondary),
                        ),
                    Spacer(),
                ))
                    ->font(Font::system(12, Weight::medium))
                    ->buttonStyle(ButtonStyle::plain)
                    ->pointerStyle(\MyPHP\UI\Cursor::Text)
                    ->frame(maxWidth: INF, height: 32, alignment: Alignment::leading)
                    ->accessibilityLabel('Address')
                    ->help('Search or enter address'),
                !$this->addressPanelVisible()
                && ($this->addressHovered || $this->siteSettingsVisible)
                && $this->currentHost() !== ''
                    ? Button(
                        action: fn() => App::later(fn() => $this->toggleSiteSettings()),
                        label: Label('Site Settings', systemImage: 'switch.2'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Site Settings')
                    : null,
                Each(
                    array_slice(
                        array_values(array_filter(
                            $this->extensionsForCurrentProfile(),
                            static fn(array $e) => $e['enabled'],
                        )),
                        0,
                        4,
                    ),
                    id: 'id',
                )(fn(array $ext) => Button(
                    action: fn() => App::later(fn() => $this->openExtensionPopup($ext['id'])),
                    label: Label(Text(verbatim: $ext['name']), systemImage: 'puzzlepiece.extension'),
                )
                    ->labelStyle(LabelStyle::iconOnly)
                    ->buttonStyle(ButtonStyle::borderless)
                    ->help(Text(verbatim: $ext['name']))),
                !$this->addressPanelVisible() && $this->addressHovered && $displayAddress['host'] !== ''
                    ? Button(
                        action: fn() => App::later(fn() => $this->copyCurrentURL()),
                        label: Label('Copy Link', systemImage: $this->copiedLinkBadge ? 'checkmark' : 'link'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Copy Link')
                    : null,
                $trackPin('address-bar', 36.0),
            )
                ->padding(Edge::horizontal, 10)
                ->frame(height: 36)
                ->background($addrFill)
                ->cornerRadius(12)
                ->onHover(fn(bool $inside) => $this->addressHovered = $inside)
                ->id('address-bar'),
            $favoriteGrid(),
            ZStack(alignment: Alignment::topLeading)(
                HStack(spacing: 0)(
                    $trackPin('space-title', 36.0),
                    HStack(spacing: 8)(
                        $spaceLeading,
                        Text(verbatim: $this->spaceName())
                            ->font(Font::system(13, Weight::semibold))
                            ->foregroundStyle(Color::primary)
                            ->lineLimit(1),
                        Spacer(),
                    )
                        ->frame(maxWidth: INF, height: 36, alignment: Alignment::leading)
                        ->onTapGesture(fn() => $this->togglePinnedCollapsed())
                        ->help(
                            $this->isPrivate()
                                ? 'Private Browsing'
                                : (
                                    $hasPinned
                                        ? String(
                                            localized: 'Click to fold pinned tabs · Profile: {name}',
                                            name: $this->profiles->name($this->activeProfile()),
                                        )
                                        : String(
                                            localized: 'Profile: {name}',
                                            name: $this->profiles->name($this->activeProfile()),
                                        )
                                ),
                        ),
                    $this->isPrivate() || !$this->spaceHeaderHovered
                        ? null
                        : Menu('Space Actions', systemImage: 'ellipsis')(
                            Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(
                                fn() => $this->createFolder(),
                            )),
                            Button(
                                'Edit Theme Color…',
                                systemImage: 'paintpalette',
                                action: fn() => $this->openThemeEditor(),
                            ),
                            Button('Rename Space…', action: fn() => App::later(fn() => App::go(
                                $this->renameCurrentSpace(...),
                            ))),
                            Menu('Space Icon')(Each(array_keys(BrowserSpaces::ICONS))(fn(string $symbol) => Button(
                                BrowserSpaces::ICONS[$symbol],
                                systemImage: $symbol,
                                action: fn() => App::later(fn() => $this->setSpaceIcon($spaceId, $symbol)),
                            ))),
                            Button('Delete Space…', action: fn() => App::later(fn() => App::go(
                                $this->deleteCurrentSpace(...),
                            )))->disabled(count($this->spaces->items) <= 1),
                        )
                            ->labelStyle(LabelStyle::iconOnly)
                            ->help('Space Actions'),
                )
                    ->padding(Edge::horizontal, 8)
                    ->frame(height: 36)
                    ->background(
                        $this->spaceHeaderHovered || $this->dropTargetSection === 'space-title'
                            ? Color::primary->opacity(0.06)
                            : Color::clear,
                    )
                    ->cornerRadius(12)
                    ->onHover(fn(bool $inside) => $this->spaceHeaderHovered = $inside)
                    ->contextMenu(
                        $this->isPrivate()
                            ? null
                            : Button('New Folder', systemImage: 'folder.badge.plus', action: fn() => App::later(
                                fn() => $this->createFolder(),
                            )),
                        $this->isPrivate()
                            ? null
                            : Button(
                                'Edit Theme Color…',
                                systemImage: 'paintpalette',
                                action: fn() => $this->openThemeEditor(),
                            ),
                    )
                    ->id('space-header')
                    ->offset(x: $this->spaceSwipeOffset),
            )
                ->frame(maxWidth: INF, height: 36, alignment: Alignment::topLeading)
                ->clipped(),
        )
            ->padding(Edge::horizontal, 8)
            ->padding(Edge::bottom, 2));
    }
    $blockedUrl = $tab['blockedUrl'] ?? null;
    $blockedHost = $blockedUrl !== null ? (string) (parse_url($blockedUrl, PHP_URL_HOST) ?? $blockedUrl) : '';
    // Nook's PageElsewhereView: in place of a page another window holds, which this one shows too; Move Here takes it.
    $pageElsewhere = fn(string $id): mixed => VStack()(
        VStack(spacing: 8)(
            Image(systemName: 'macwindow.on.rectangle')
                ->font(Font::system(28, Weight::semibold))
                ->foregroundStyle(Color::secondary->opacity(0.6)),
            Text('Open in another window')->font(Font::system(15, Weight::semibold))->foregroundStyle(Color::secondary),
            ($t = $this->tabLabel($this->tabs->items[$id])) !== ''
                ? Text(verbatim: $t)
                    ->font(Font::system(13, Weight::medium))
                    ->foregroundStyle(Color::secondary->opacity(0.6))
                    ->lineLimit(1)
                : null,
            HStack(spacing: 6)(
                Button('Move Here', action: fn() => App::later(fn() => $this->takeControl($id)))->buttonStyle(
                    ButtonStyle::borderedProminent,
                ),
                Button('Go to Window', action: fn() => App::later(fn() => $this->goToPageWindow($id)))->buttonStyle(
                    ButtonStyle::bordered,
                ),
            ),
        )->padding(12),
    )
        ->frame(maxWidth: INF, maxHeight: INF)
        ->background(Color::background)
        ->id('page-elsewhere-' . $id);
    $blockedPageView = $blockedUrl === null
        ? null
        : VStack(spacing: 16)(
            Spacer(),
            Image(systemName: 'hand.raised.fill')
                ->font(Font::system(40, Weight::regular))
                ->foregroundStyle(Color::orange),
            VStack(spacing: 6)(
                Text('AGC Browser blocked this page')->font(Font::title2)->bold(),
                Text('{host} is on the ad & tracker blocklist.', host: $blockedHost)
                    ->font(Font::body)
                    ->foregroundStyle(Color::secondary)
                    ->multilineTextAlignment(TextAlignment::center),
            )->frame(maxWidth: 420),
            HStack(spacing: 10)(
                Button(
                    String(localized: 'Continue to {host}', host: $blockedHost),
                    action: fn() => App::later(fn() => $this->continueBlockedPage($tab['id'])),
                )->buttonStyle(ButtonStyle::bordered),
                Button(
                    ($tab['url'] ?? 'about:blank') !== 'about:blank' ? 'Go Back' : 'Close',
                    action: fn() => App::later(fn() => $this->leaveBlockedPage($tab['id'])),
                )->buttonStyle(ButtonStyle::borderedProminent),
            ),
            Spacer(),
        )
            ->padding(32)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background(Color::systemBackground)
            ->cornerRadius(14)
            ->padding(8)
            ->id('blocked-page-view');
    $loadError = $tab['loadError'] ?? null;
    $loadErrorView = $loadError === null
        ? null
        : VStack(spacing: 16)(
            Spacer(),
            Image(systemName: match ($loadError['kind']) {
                'offline' => 'wifi.slash',
                'certificate' => 'lock.slash.fill',
                'hostNotFound' => 'globe.badge.chevron.backward',
                default => 'exclamationmark.triangle',
            })
                ->font(Font::system(40, Weight::regular))
                ->foregroundStyle($loadError['kind'] === 'certificate' ? Color::red : Color::secondary),
            VStack(spacing: 6)(
                Text($loadError['title'], ...$loadError['words'])->font(Font::title2)->bold(),
                Text($loadError['message'], ...$loadError['words'])
                    ->font(Font::body)
                    ->foregroundStyle(Color::secondary)
                    ->multilineTextAlignment(TextAlignment::center),
                Text(verbatim: $loadError['name'])
                    ->font(Font::caption)
                    ->foregroundStyle(Color::secondary->opacity(0.75)),
            )->frame(maxWidth: 420),
            HStack(spacing: 10)(
                ($tab['url'] ?? 'about:blank') !== 'about:blank'
                    ? Button('Go Back', action: fn() => App::later(fn() => $this->leaveFailedLoad(
                        $tab['id'],
                    )))->buttonStyle(ButtonStyle::bordered)
                    : null,
                Button('Try Again', action: fn() => App::later(fn() => $this->retryFailedLoad(
                    $tab['id'],
                )))->buttonStyle(ButtonStyle::borderedProminent),
            ),
            Spacer(),
        )
            ->padding(32)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background(Color::systemBackground)
            ->cornerRadius(14)
            ->padding(8)
            ->id('load-error-view');
    $renderPane = function (string $paneId, string $side) use ($folderTint) {
        $pTab = $this->tabs->items[$paneId] ?? null;
        if ($pTab === null) {
            return RoundedRectangle(cornerRadius: 12)
                ->fill(Color::primary->opacity(0.05))
                ->frame(maxWidth: INF, maxHeight: INF);
        }
        $pWeb = $this->viewForTab($paneId);
        $pErr = $pTab['loadError'] ?? null;
        $focused = $this->tabs->selection === $paneId;
        $pHost = (string) (parse_url($pTab['pendingUrl'] ?? $pTab['url'], PHP_URL_HOST) ?? '');
        $body = $this->isPageShownElsewhere($paneId)
            ? $pageElsewhere($paneId)
            : (
                $pErr !== null
                    ? VStack(spacing: 12)(
                        Spacer(),
                        Text($pErr['title'], ...$pErr['words'])->font(Font::headline),
                        Text($pErr['message'], ...$pErr['words'])
                            ->font(Font::caption)
                            ->foregroundStyle(Color::secondary)
                            ->multilineTextAlignment(TextAlignment::center),
                        Button('Try Again', action: fn() => App::later(
                            fn() => $this->retryFailedLoad($paneId),
                        ))->buttonStyle(ButtonStyle::borderedProminent),
                        Spacer(),
                    )
                        ->padding(20)
                        ->frame(maxWidth: INF, maxHeight: INF)
                        ->background(Color::systemBackground)
                    : (
                        $pWeb !== null && ($pTab['showWeb'] ?? false)
                            ? WebView($pWeb)->frame(maxWidth: INF, maxHeight: INF)->id('split-web-' . $paneId)
                            : VStack(spacing: 8)(
                                Spacer(),
                                Text(verbatim: $this->tabLabel($pTab))->font(Font::headline),
                                $pHost !== ''
                                    ? Text(verbatim: $pHost)->font(Font::caption)->foregroundStyle(Color::secondary)
                                    : null,
                                Spacer(),
                            )
                                ->frame(maxWidth: INF, maxHeight: INF)
                                ->background(Color::primary->opacity(0.04))
                    )
            );
        // Arc's split pane toolbar, its measures: 32pt high over a hairline, 28pt buttons 8pt apart from 7.5pt in, the icons
        // white at 68% (25% disabled); back and forward (and reload on the pane in use), the link and the domain alone in the
        // middle (no path, no www., white at 76%), close at the end; the page's colour, no bar of its own: the colour along its top
        // edge as drawn (measured from Arc's: its bar is the page's top), the icons and text then white, or black on a light one
        // (MyPHP Theme's text on the accent).
        $pTop = $pTab['topColor'] ?? null;
        $pInk = $pTop === null
            ? Color::primary
            : ((\MyPHP\UI\Theme::luminance($pTop) & 255) > 165 ? Color::black : Color::white);
        $pDomain = str_starts_with($pHost = strtolower($pHost), 'www.') ? substr($pHost, 4) : $pHost;
        $paneButton = fn(string $label, string $symbol, Closure $action, bool $enabled = true) => Button(
            action: fn() => App::later($action),
            label: Image(systemName: $symbol)
                ->font(Font::system(14, Weight::regular))
                ->foregroundStyle($pInk->opacity($enabled ? 0.68 : 0.25))
                ->frame(width: 28, height: 28),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->disabled(!$enabled)
            ->accessibilityLabel(Text($label))
            ->help($label);
        $loading = $pTab['loading'] ?? false;
        $header = ZStack()(
            HStack(spacing: 8)(
                $paneButton('Back', 'arrow.left', fn() => $this->back($paneId), $pTab['back'] ?? false),
                $paneButton('Forward', 'arrow.right', fn() => $this->forward($paneId), $pTab['forward'] ?? false),
                $focused
                    ? $paneButton($loading ? 'Stop' : 'Reload', $loading ? 'xmark' : 'arrow.clockwise', fn() => $loading
                        ? $this->stop($paneId)
                        : $this->reload($paneId))
                    : null,
                Spacer(),
                $paneButton('Close Split Pane', 'xmark', fn() => $this->exitSplit($side === 'left' ? 'right' : 'left')),
            ),
            $pDomain !== ''
                ? HStack(spacing: 6)(
                    Button(action: fn() => App::later(
                        fn() => $this->copyCurrentURL($paneId),
                    ), label: Image(systemName: 'link')->font(Font::system(12, Weight::medium))->foregroundStyle($pInk->opacity(0.68)))
                        ->buttonStyle(ButtonStyle::plain)
                        ->help('Copy Link'),
                    Text(verbatim: $pDomain)
                        ->font(Font::system(13, Weight::medium))
                        ->foregroundStyle($pInk->opacity(0.76))
                        ->lineLimit(1),
                )->frame(maxWidth: 260)
                : null,
        )
            ->padding(Edge::horizontal, 7.5)
            ->frame(height: 32)
            ->background($pTop !== null ? Color::rgb($pTop) : Color::systemBackground)
            ->overlay(
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(height: 1)->allowsHitTesting(false),
                Alignment::bottom,
            )
            ->onTapGesture(function () use ($paneId): void {
                $this->tabs->selection = $paneId;
                $this->selectionChanged();
            })
            ->id('split-toolbar-' . $side);
        return VStack(spacing: 0)(
            $header,
            $body,
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background(Color::systemBackground)
            // Rounded, so clipped as SwiftUI's: the toolbar's own background stays inside the 6pt corners.
            ->cornerRadius(6)
            // Arc's pane in use glows with a soft light all round, white at about 20% fading over 8pt, not the accent's colour.
            ->shadow($focused ? Color::white->opacity(0.2) : Color::clear, radius: 8, y: 0)
            // And it has a 2pt ring of the accent inside its edge, the other pane none.
            ->overlay(
                RoundedRectangle(cornerRadius: 5)
                    ->stroke($focused ? $folderTint : Color::clear, 2)
                    ->padding(1)
                    ->allowsHitTesting(false),
            )
            ->id('split-pane-' . $side);
    };
    $historyPageView = $this->historyVisible ? \AgcBrowser\BrowserHistoryView::render($this, $dark) : null;
    $activeNote = $this->activeNote();
    $noteOrEaselView = $activeNote === null
        ? null
        : \AgcBrowser\BrowserEaselView::render($this, $activeNote, $folderTint);
    $showSplit = $this->isSplit() && $tab !== null && $this->isInSplit($tab['id']);
    $pageInset = 8.0; // between the page and the edges of its pane
    $detail = ($historyPageView !== null
        ? $historyPageView
        : (
            $noteOrEaselView !== null
                ? $noteOrEaselView
                : (
            $showSplit
                ? GeometryReader(function (GeometryProxy $g) use ($renderPane, $folderTint) {
                    // Arc's split: 10pt around the panes and between them (the panes had 8pt more on the right before: 24pt taken for 16).
                    $totalW = max(120.0, $g->size[0] - 20.0);
                    $leftW = max(80.0, ($totalW - 10.0) * $this->splitFraction);
                    $rightW = max(80.0, $totalW - 10.0 - $leftW);
                    return HStack(spacing: 0)(
                        $renderPane((string) $this->splitLeftId, 'left')->frame(width: $leftW, maxHeight: INF),
                        // Arc's handle, measured from its screenshot: 2 by 24pt, white at 15% over the window, in the middle of the gap.
                        Rectangle()
                            ->fill(Color::clear)
                            ->frame(width: 10, maxHeight: INF)
                            ->overlay(
                                RoundedRectangle(cornerRadius: 1)
                                    ->fill($this->splitDividerHovered ? $folderTint : Color::primary->opacity(0.15))
                                    ->frame(width: 2, height: 24)
                                    ->allowsHitTesting(false)
                                    ->id('split-handle'),
                            )
                            ->pointerStyle(\MyPHP\UI\Cursor::ResizeColumn)
                            ->onHover(fn(bool $inside) => $this->splitDividerHovered = $inside)
                            ->gesture(DragGesture(minimumDistance: 2)
                                ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->resizeSplit(
                                    $v->translation->width,
                                    $totalW,
                                ))
                                ->onEnded(fn() => $this->finishSplitResize()))
                            ->onTapGesture(fn() => $this->resetSplitFraction(), count: 2)
                            ->id('split-divider'),
                        $renderPane((string) $this->splitRightId, 'right')->frame(width: $rightW, maxHeight: INF),
                    )
                        ->padding(10)
                        ->frame(maxWidth: INF, maxHeight: INF)
                        ->id('split-view');
                })->frame(maxWidth: INF, maxHeight: INF)
                : (
                    $tab !== null && $this->isPageShownElsewhere($tab['id'])
                        ? $pageElsewhere($tab['id'])
                        : (
                            $blockedPageView !== null
                                ? $blockedPageView
                                : (
                                    $loadErrorView !== null
                                        ? $loadErrorView
                                        : (
                                            $web === null || !($tab['showWeb'] ?? false)
                                                ? (
                                                    $this->isPrivate()
                                                        ? ContentUnavailableView(
                                                            'Private Browsing',
                                                            systemImage: 'eye.slash',
                                                            description: 'Website storage is temporary and separate from regular windows. Saved downloads and external records may remain.',
                                                        )
                                                        : Rectangle()
                                                            ->fill(Color::clear)
                                                            ->frame(maxWidth: INF, maxHeight: INF)
                                                )
                                                : ZStack(alignment: Alignment::topTrailing)(
                                                    WebView($web)
                                                        ->cornerRadius(14)
                                                        ->padding($pageInset)
                                                        ->frame(maxWidth: INF, maxHeight: INF)
                                                        ->onContinuousHover(function (
                                                            \MyPHP\UI\Declarative\HoverPhase $phase,
                                                        ): void {
                                                            if ($phase->location !== null) {
                                                                $this->pointerMovedOverPage();
                                                            }
                                                        })
                                                        ->id('page'),
                                                    $this->find->visible
                                                        ? VStack(alignment: HorizontalAlignment::trailing, spacing: 6)(
                                                            HStack(spacing: 8)(
                                                                TextField(
                                                                    'Find in page',
                                                                    text: $this->find->query,
                                                                    prompt: 'Find in page',
                                                                )
                                                                    ->labelsHidden()
                                                                    ->frame(width: 190)
                                                                    ->focused($this->find->focused)
                                                                    ->onSubmit(fn() => App::later(
                                                                        fn() => $this->searchFind(true),
                                                                    ))
                                                                    ->onKeyPress(KeyEquivalent::escape, function () {
                                                                        App::later(fn() => $this->closeFind());
                                                                        return KeyPressResult::handled;
                                                                    })
                                                                    ->onChange(
                                                                        of: $this->find->query,
                                                                        action: fn() => App::later(
                                                                            fn() => $this->searchFind(),
                                                                        ),
                                                                    ),
                                                                Text(
                                                                    verbatim: $this->find->searching
                                                                        ? '…'
                                                                        : (
                                                                            $this->find->query === ''
                                                                                ? ''
                                                                                : $this->find->active
                                                                                . ' / '
                                                                                . $this->find->matches
                                                                        ),
                                                                )
                                                                    ->foregroundStyle(Color::secondary)
                                                                    ->frame(width: 58),
                                                                Toggle('Match Case', isOn: $this->find->matchCase)
                                                                    ->toggleStyle(ToggleStyle::checkbox)
                                                                    ->onChange(
                                                                        of: $this->find->matchCase,
                                                                        action: fn() => App::later(
                                                                            fn() => $this->searchFind(),
                                                                        ),
                                                                    ),
                                                                Button(
                                                                    action: fn() => App::later(
                                                                        fn() => $this->searchFind(true, true),
                                                                    ),
                                                                    label: Label(
                                                                        'Previous Match',
                                                                        systemImage: 'chevron.up',
                                                                    ),
                                                                )
                                                                    ->disabled(!$this->find->canAdvance())
                                                                    ->help('Previous Match'),
                                                                Button(
                                                                    action: fn() => App::later(
                                                                        fn() => $this->searchFind(true),
                                                                    ),
                                                                    label: Label(
                                                                        'Next Match',
                                                                        systemImage: 'chevron.down',
                                                                    ),
                                                                )
                                                                    ->disabled(!$this->find->canAdvance())
                                                                    ->help('Next Match'),
                                                                !$this->isPrivate()
                                                                && $this->aiAssistantEnabled
                                                                && trim($this->find->query) !== ''
                                                                    ? Button(
                                                                        'Ask AI',
                                                                        systemImage: 'sparkles',
                                                                        action: fn() => App::later(
                                                                            fn() => $this->askOnPage(),
                                                                        ),
                                                                    )
                                                                        ->buttonStyle(ButtonStyle::bordered)
                                                                        ->disabled($this->find->asking)
                                                                    : null,
                                                                Button(
                                                                    action: fn() => App::later(
                                                                        fn() => $this->closeFind(),
                                                                    ),
                                                                    label: Label('Close Find', systemImage: 'xmark'),
                                                                )->help('Close Find'),
                                                            )
                                                                ->padding(Edge::horizontal, 12)
                                                                ->padding(Edge::vertical, 8)
                                                                ->buttonStyle(ButtonStyle::borderless)
                                                                ->labelStyle(LabelStyle::iconOnly)
                                                                ->background(Color::secondarySystemBackground)
                                                                ->cornerRadius(12)
                                                                ->overlay(
                                                                    RoundedRectangle(cornerRadius: 12)
                                                                        ->stroke(Color::primary->opacity(0.14), 1)
                                                                        ->allowsHitTesting(false),
                                                                )
                                                                ->shadow(Color::black->opacity(0.24), radius: 14, y: 4)
                                                                ->id('find-bar'),
                                                            $this->find->askAnswer !== ''
                                                                ? HStack(spacing: 8)(
                                                                    Image(systemName: 'sparkles')
                                                                        ->font(Font::system(12, Weight::semibold))
                                                                        ->foregroundStyle($folderTint),
                                                                    Text(verbatim: $this->find->askAnswer)
                                                                        ->font(Font::system(12))
                                                                        ->frame(
                                                                            maxWidth: 340,
                                                                            alignment: Alignment::leading,
                                                                        ),
                                                                    Button(
                                                                        action: fn() => $this->find->askAnswer = '',
                                                                        label: Image(systemName: 'xmark')
                                                                            ->font(Font::system(10)),
                                                                    )->buttonStyle(ButtonStyle::borderless),
                                                                )
                                                                    ->padding(10)
                                                                    ->background(Color::secondarySystemBackground)
                                                                    ->cornerRadius(10)
                                                                    ->overlay(
                                                                        RoundedRectangle(cornerRadius: 10)
                                                                            ->stroke(Color::primary->opacity(0.12), 1)
                                                                            ->allowsHitTesting(false),
                                                                    )
                                                                    ->shadow(
                                                                        Color::black->opacity(0.2),
                                                                        radius: 12,
                                                                        y: 4,
                                                                    )
                                                                    ->id('ask-on-page-card')
                                                                : null,
                                                        )
                                                            ->padding(Edge::top, 18)
                                                            ->padding(Edge::trailing, 20)
                                                        : null,
                                                    $this->zoomBubbleVisible
                                                        ? HStack(spacing: 6)(
                                                            Button(
                                                                action: fn() => App::later(fn() => $this->zoom(-1)),
                                                                label: Label('Zoom Out', systemImage: 'minus'),
                                                            )
                                                                ->labelStyle(LabelStyle::iconOnly)
                                                                ->buttonStyle(ButtonStyle::bordered),
                                                            Text(verbatim: (int) round(($tab['zoom'] ?? 1.0) * 100)
                                                            . '%')
                                                                ->font(Font::system(12, Weight::semibold))
                                                                ->frame(width: 44),
                                                            Button(
                                                                action: fn() => App::later(fn() => $this->zoom(1)),
                                                                label: Label('Zoom In', systemImage: 'plus'),
                                                            )
                                                                ->labelStyle(LabelStyle::iconOnly)
                                                                ->buttonStyle(ButtonStyle::bordered),
                                                            Button('Reset', action: fn() => App::later(
                                                                fn() => $this->zoom(0),
                                                            ))
                                                                ->buttonStyle(ButtonStyle::borderless)
                                                                ->font(Font::system(11, Weight::medium)),
                                                        )
                                                            ->padding(Edge::horizontal, 10)
                                                            ->padding(Edge::vertical, 6)
                                                            ->background(Color::secondarySystemBackground)
                                                            ->cornerRadius(10)
                                                            ->overlay(
                                                                RoundedRectangle(cornerRadius: 10)
                                                                    ->stroke(Color::primary->opacity(0.14), 1)
                                                                    ->allowsHitTesting(false),
                                                            )
                                                            ->shadow(Color::black->opacity(0.22), radius: 12, y: 4)
                                                            ->padding(Edge::top, 18)
                                                            ->padding(Edge::trailing, 20)
                                                            ->id('zoom-bubble')
                                                        : null,
                                                    $this->hoverStatusUrl !== ''
                                                        ? VStack()(Spacer(), HStack()(
                                                            Text(verbatim: $this->hoverStatusUrl)
                                                                ->font(Font::caption)
                                                                ->foregroundStyle(Color::primary)
                                                                ->lineLimit(1)
                                                                ->padding(Edge::horizontal, 10)
                                                                ->padding(Edge::vertical, 4)
                                                                ->background(Color::secondarySystemBackground->opacity(
                                                                    0.94,
                                                                ))
                                                                ->cornerRadius(6)
                                                                ->overlay(
                                                                    RoundedRectangle(cornerRadius: 6)
                                                                        ->stroke(Color::primary->opacity(0.12), 1)
                                                                        ->allowsHitTesting(false),
                                                                )
                                                                ->frame(maxWidth: 460, alignment: Alignment::leading)
                                                                ->id('status-bubble'),
                                                            Spacer(),
                                                        ))
                                                            ->padding(14)
                                                            ->allowsHitTesting(false)
                                                        : null,
                                                    $this->isCurrentPagePdf()
                                                        ? \AgcBrowser\BrowserPdfControls::view($this)
                                                        : null,
                                                )
                                        )
                                )
                        )
                )
        )))
        ->id(
            $this->historyVisible
                ? 'history'
                : (
                    $activeNote !== null
                        ? 'note:' . $activeNote->noteId
                        : ($showSplit ? 'split:' . $this->splitLeftId . ':' . $this->splitRightId : $tab['id'] ?? 'empty')
                ),
        )
        ->overlay(\AgcBrowser\BrowserPageLoadingIndicator::view($tab, $pageInset), Alignment::top)
        // Nook's WindowBackground().backgroundDraggable(): the window moves by the frame around the page, the strip above it
        // among it, as by a title bar; the page and the controls keep their presses.
        ->gesture(WindowDragGesture())
        ->toolbarVisibility(
            $sidebarVisible ? Visibility::hidden : Visibility::visible,
            for: ToolbarPlacement::navigationBar,
        )
        ->alert($this->error, isPresented: $this->showError);
    if (!$sidebarVisible) {
        $miniAdopt = $this->miniMode
            ? [Button('Open in Space', systemImage: 'arrow.up.forward.square', action: fn() => App::later(
                fn() => $this->adoptMiniIntoSpace(),
            ))->help('Open in Space')]
            : [];
        $detail
            ->navigationTitle(Text(verbatim: $tab['title'] ?? 'AGC Browser'))
            ->toolbar(...[
                ...$navigation(),
                ...$miniAdopt,
                Button(
                    action: fn() => $this->openCommandBar(),
                    label: Label('Address', systemImage: 'magnifyingglass'),
                )->help('Search or Enter URL'),
                Button(
                    action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null,
                    label: Label('Close Tab', systemImage: 'xmark'),
                )
                    ->disabled($tab === null)
                    ->help('Close Tab'),
            ]);
    }
    $shell = NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail)
        ->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged(true))
        ->onChange(of: $this->addressFocused, action: fn() => $this->addressFocusChanged())
        ->onChange(
            of: ($this->commandPalette->isVisible ? '1:' : '0:') . $this->commandPalette->generation,
            action: fn() => $this->commandPaletteVisibilityChanged(),
        )
        ->onChange(of: $this->dialog->isVisible, action: fn() => $this->dialogVisibilityChanged())
        ->bottomAccessory(fn() => VStack(spacing: 6)(
            ($mediaTab = $this->audibleBackgroundTab()) !== null
                ? HStack(spacing: 4)(
                    Image(systemName: $mediaTab['muted'] ?? false ? 'speaker.slash.fill' : 'speaker.wave.2.fill')
                        ->font(Font::system(11, Weight::semibold))
                        ->foregroundStyle(Color::accentColor)
                        ->frame(width: 14),
                    Text(verbatim: $this->tabLabel($mediaTab))
                        ->font(Font::system(11, Weight::medium))
                        ->lineLimit(1)
                        ->frame(maxWidth: INF, alignment: Alignment::leading),
                    Button(
                        action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], -1)),
                        label: Label('Previous Track', systemImage: 'backward.end.fill'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Previous'),
                    Button(
                        action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], 0)),
                        label: Label('Play / Pause', systemImage: 'playpause.fill'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Play / Pause'),
                    Button(
                        action: fn() => App::later(fn() => $this->mediaControl($mediaTab['id'], 1)),
                        label: Label('Next Track', systemImage: 'forward.end.fill'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Next'),
                    Button(
                        action: fn() => App::later(fn() => $this->toggleTabMute($mediaTab['id'])),
                        label: Label(
                            $mediaTab['muted'] ?? false ? 'Unmute Media' : 'Mute Media',
                            systemImage: $mediaTab['muted'] ?? false ? 'speaker.slash' : 'speaker.wave.2',
                        ),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help($mediaTab['muted'] ?? false ? 'Unmute' : 'Mute'),
                    Button(
                        action: fn() => App::later(fn() => $this->returnToMediaTab($mediaTab['id'])),
                        label: Label('Return to Tab', systemImage: 'arrow.uturn.backward'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help('Return to Tab'),
                )
                    ->padding(Edge::horizontal, 8)
                    ->padding(Edge::vertical, 6)
                    ->background(Color::primary->opacity(0.08))
                    ->cornerRadius(10)
                    ->id('media-controls-bar')
                : null,
            $this->updateVersion !== '' && !$this->isPrivate()
                ? UpdateCapsule(version: $this->updateVersion, status: 'available', onAction: fn() => App::later(
                    fn() => $this->checkForUpdates(),
                ))
                : null,
            // Nook's SidebarBottomBar: the Library button (its download ring on it) and New Space at the sides, the space
            // dots on the bar's center line whatever the sides hold, the wider side (a 30 pt button) and a 2 pt gap kept clear.
            ZStack()(
                $this->isPrivate()
                    ? Text('Private')->foregroundStyle(Color::secondary)->frame(maxWidth: INF)
                    : GeometryReader(function (GeometryProxy $g) use ($spaceTheme) {
                        // Nook dock geometry: 4pt gaps, 8...24pt icons,
                        // scroll horizontally once the floor no longer fits.
                        $count = count($this->spaces->items);
                        $width = max(0.0, $g->size[0]);
                        $size = min(24.0, max(8.0, ($width - (4 * max(0, $count - 1))) / max(1, $count)));
                        $gap = $count <= 1 ? 0.0 : min(4.0, max(0.0, ($width - ($size * $count)) / ($count - 1)));
                        $row = HStack(spacing: $gap)(Each(
                            array_values($this->spaces->items),
                            id: 'spaceId',
                        )(function (BrowserSpaceRecord $space) use ($size, $spaceTheme) {
                            $selected = $this->spaces->selection === $space->spaceId;
                            $p = $this->spaceDotProgress($space->spaceId);
                            $theme = $selected ? $spaceTheme : $space->theme();
                            $color = $theme !== null
                                ? Color::rgb($theme->accent())
                                : ($selected ? Color::accentColor : Color::secondary);
                            $dot = 6.0 + (2.0 * $p);
                            $dotColor = $p > 0.5
                                ? ($theme !== null ? Color::rgb($theme->accent()) : Color::primary)
                                : Color::secondary->opacity(0.55 + (0.35 * $p));
                            return Button(
                                action: fn() => App::later(fn() => $this->switchSpace($space->spaceId)),
                                label: $size < 22 || $space->icon === 'circle.fill'
                                    ? Circle()->fill($dotColor)->frame(width: $dot, height: $dot)
                                    : Image(systemName: $space->icon)
                                        ->foregroundStyle($p > 0.5 ? $color : Color::secondary->opacity(0.65))
                                        ->frame(width: 13.0 + (2.0 * $p), height: 13.0 + (2.0 * $p)),
                            )
                                ->frame(width: $size, height: 28)
                                ->background(Color::clear)
                                ->accessibilityLabel(Text(verbatim: $space->name))
                                ->help(Text(verbatim: $space->name));
                        }))
                            ->buttonStyle(ButtonStyle::borderless);
                        return ($size * $count) > $width
                            ? ScrollView(Axis::horizontal)($row)->frame(height: 28)
                            : $row->frame(maxWidth: INF, height: 28);
                    })
                        ->frame(height: 28)
                        ->frame(maxWidth: INF)
                        ->padding(Edge::horizontal, 32),
                HStack(spacing: 2)(
                    \AgcBrowser\BrowserSidebarLibraryButton::view($this),
                    Spacer(minLength: 0),
                    $this->isPrivate() ? null : \AgcBrowser\BrowserCreateMenu::button($this),
                ),
            )
                ->frame(height: 32)
                ->buttonStyle(ButtonStyle::borderless),
        ));
    $textureView = static fn(string $kind, float $opacity) => NoiseTexture($kind, opacity: $opacity);
    // Unified window chrome across both sidebar and page gutter (like Nook/Arc): the split view draws none of its
    // own, which suppresses the 1pt split seam so the rounded page corner has no dark notch.
    $shell->background(Color::clear);
    $themePanel = fn() => \AgcBrowser\BrowserThemeEditorView::panel($this, $dark, $textureView);
    if ($this->onboardingVisible && !$this->isPrivate()) {
        return \AgcBrowser\BrowserOnboardingView::render($this, $textureView);
    }
    // Layering as in Nook's WindowView. Bottom: the window background, which never moves. Middle: the push
    // container, holding the Library and above it the browser, which shifts right to uncover it. Sheets and the
    // overlay are attached to the outer stack, so they stay in window coordinates while the browser is shifted.
    return ZStack(alignment: Alignment::topLeading)(
        \AgcBrowser\BrowserSpaceChrome::windowBackground($this, $spaceTheme, $dark)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->allowsHitTesting(false),
        \AgcBrowser\BrowserLibraryOverlay::pushContainer(
            $this,
            $shell,
            $sidebar,
            $sidebarVisible ? $sidebarWidth : 0.0,
        ),
    )
        ->overlay(
            GeometryReader(function (GeometryProxy $g) use (
                $palette,
                $address,
                $suggestions,
                $chosen,
                $sidebarVisible,
                $sidebarWidth,
                $themePanel,
                $spaceTheme,
                $folderTint,
            ) {
                [$w, $h] = $g->size;
                $this->recordDropRect('sidebar', [0.0, 0.0, $sidebarWidth, $h]);
                // Nook's DialogView, over all else in the window (WindowView's top layer): the Quit dialog.
                if (($dialog = \AgcBrowser\BrowserDialogView::host($this, $folderTint)) !== null) {
                    return $dialog;
                }
                // A download opened in place, over all else in the window.
                if (
                    $this->previewingDownload !== null
                    && ($preview = \AgcBrowser\BrowserDownloadPreviewOverlay::view($this, $w, $h)) !== null
                ) {
                    return $preview;
                }
                if ($this->peek !== null && !$this->addressPanelVisible()) {
                    return \AgcBrowser\BrowserLibraryView::peek($this, $w, $h);
                }
                if ($this->themeEditorVisible && !$this->addressPanelVisible()) {
                    $panel = $themePanel();
                    return ZStack(alignment: Alignment::topLeading)(
                        Rectangle()
                            ->fill(Color::clear)
                            ->frame(maxWidth: INF, maxHeight: INF)
                            ->onTapGesture(fn() => $this->closeThemeEditor())
                            ->id('theme-dismiss'),
                        ($h < 520 ? ScrollView()($panel)->frame(width: 300, height: max(100, $h - 20)) : $panel)
                            ->padding(Edge::leading, 8)
                            ->padding(Edge::top, $h < 520 ? 10 : 70)
                            ->id('theme-editor'),
                    )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
                }
                if (
                    ($modal = \AgcBrowser\BrowserOverlays::modalOverlay(
                        $this,
                        $w,
                        $h,
                        $folderTint,
                        $sidebarVisible,
                        $sidebarWidth,
                    )) !== null
                ) {
                    return $modal;
                }
                if ($this->siteSettingsVisible && !$this->addressPanelVisible() && $this->currentHost() !== '') {
                    return \AgcBrowser\BrowserLibraryView::siteSettings($this);
                }
                $passwordPromptView = \AgcBrowser\BrowserPasswordPromptView::overlay($this);
                $toastView = $this->toast === null
                    ? null
                    : Toast(
                        $this->toast['text'],
                        systemImage: $this->toast['icon'],
                        subtitle: $this->toast['subtitle'],
                    );
                if (!$this->addressPanelVisible()) {
                    if ($this->tabSwitcher !== null) {
                        return \AgcBrowser\BrowserLibraryView::tabSwitcher($this, $folderTint);
                    }
                    // The items below are drawn at the browser's resting position: the hover sidebar and its trigger strip,
                    // the neighbouring Space during a swipe, the drag line and card, and the sidebar resize handle. While
                    // the Library is open or being dragged the browser is elsewhere, so they are left out; the resize handle
                    // and the trigger strip would otherwise sit on top of the Library and take its pointer events.
                    $libraryOut = $this->libraryVisible || $this->libraryDrag !== null;
                    if (!$sidebarVisible && !$libraryOut) {
                        $hoverDrawer = !$this->hoverSidebarVisible
                            ? null
                            : VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                                HStack(spacing: 8)(
                                    Text(verbatim: $this->spaceName())
                                        ->font(Font::system(13, Weight::semibold))
                                        ->lineLimit(1),
                                    Spacer(),
                                    Button(
                                        action: fn() => App::later(fn() => $this->toggleSidebar()),
                                        label: Label('Pin Sidebar', systemImage: 'sidebar.left'),
                                    )
                                        ->labelStyle(LabelStyle::iconOnly)
                                        ->buttonStyle(ButtonStyle::borderless)
                                        ->help('Pin Sidebar'),
                                )
                                    ->padding(Edge::horizontal, 10)
                                    ->padding(Edge::top, 10),
                                Button(
                                    action: fn() => App::later(fn() => $this->openTab()),
                                    label: HStack(spacing: 8)(
                                        Image(systemName: 'plus')->font(Font::system(14, Weight::medium)),
                                        Text('New Tab')->font(Font::system(13, Weight::medium)),
                                        Spacer(),
                                    )
                                        ->padding(Edge::horizontal, 10)
                                        ->frame(maxWidth: INF, height: 32, alignment: Alignment::leading),
                                )
                                    ->buttonStyle(ButtonStyle::plain)
                                    ->foregroundStyle(Color::secondary),
                                ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                    Each($this->visibleTabs(), id: 'id')(
                                        fn(array $tr) => Button(
                                            action: fn() => App::later(function () use ($tr): void {
                                                $this->tabs->selection = $tr['id'];
                                                $this->selectionChanged();
                                                $this->setHoverSidebarVisible(false);
                                            }),
                                            label: HStack(spacing: 8)(
                                                $tr['favicon'] !== null
                                                    ? Image($tr['favicon'])
                                                        ->resizable()
                                                        ->scaledToFit()
                                                        ->frame(width: 14, height: 14)
                                                    : Image(systemName: 'globe')
                                                        ->font(Font::system(13))
                                                        ->foregroundStyle(Color::secondary),
                                                Text(verbatim: $this->tabLabel($tr))
                                                    ->font(Font::system(13, Weight::medium))
                                                    ->lineLimit(1),
                                                Spacer(),
                                            )
                                                ->padding(Edge::horizontal, 10)
                                                ->frame(maxWidth: INF, height: 32, alignment: Alignment::leading),
                                        )
                                            ->buttonStyle(ButtonStyle::plain)
                                            ->background(
                                                $this->tabs->selection === $tr['id']
                                                    ? Color::primary->opacity(0.1)
                                                    : Color::clear,
                                            )
                                            ->cornerRadius(8),
                                    ),
                                ))
                                    ->frame(maxHeight: INF),
                            )
                                ->padding(Edge::bottom, 10)
                                ->frame(
                                    width: $sidebarWidth,
                                    height: max(120, $h - 16),
                                    alignment: Alignment::topLeading,
                                )
                                ->background(Color::secondarySystemBackground)
                                ->cornerRadius(14)
                                ->overlay(
                                    RoundedRectangle(cornerRadius: 14)
                                        ->stroke(Color::primary->opacity(0.12), 1)
                                        ->allowsHitTesting(false),
                                )
                                ->shadow(Color::black->opacity(0.28), radius: 16, x: 4, y: 4)
                                ->padding(Edge::leading, 8)
                                ->padding(Edge::vertical, 8)
                                ->onHover(function (bool $inside): void {
                                    if (!$inside && !$this->addressPanelVisible()) {
                                        $this->setHoverSidebarVisible(false);
                                    }
                                })
                                ->id('hover-sidebar-overlay');
                        return ZStack(alignment: Alignment::topLeading)(
                            Rectangle()
                                ->fill(Color::clear)
                                ->frame(width: 10, height: max(20, $h))
                                ->onHover(function (bool $inside): void {
                                    if ($inside) {
                                        $this->setHoverSidebarVisible(true);
                                    }
                                })
                                ->id('hover-sidebar-trigger'),
                            $hoverDrawer,
                            $passwordPromptView,
                            $toastView === null
                                ? null
                                : HStack()(Spacer(), $toastView)
                                    ->padding(Edge::top, 16)
                                    ->padding(Edge::trailing, 16)
                                    ->allowsHitTesting(false),
                        )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
                    }
                    if ($h <= 20) {
                        return null;
                    }
                    $neighborOverlay = null;
                    $neighborTop = 88.0;
                    if (
                        !$this->isPrivate()
                        && $this->spaceSwipeNeighbor !== null
                        && abs($this->spaceSwipeOffset) > 0.5
                        && isset($this->spaces->items[$this->spaceSwipeNeighbor])
                    ) {
                        $nb = $this->spaces->items[$this->spaceSwipeNeighbor];
                        $nbId = $nb->spaceId;
                        $nbTheme = $nb->theme();
                        $nbAccent = $nbTheme !== null ? Color::rgb($nbTheme->accent()) : Color::accentColor;
                        $nbPinned = $this->saved->pinnedOutline($nbId);
                        $nbTabs = array_values(array_filter(
                            $this->tabs->items,
                            static fn(array $r) => $r['spaceId'] === $nbId && $r['savedId'] === null,
                        ));
                        $nbX = $this->spaceSwipeOffset + ($this->spaceSwipeSide * $sidebarWidth);
                        $neighborTop = $this->spaceTitleTop();
                        $neighborOverlay = VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                            HStack(spacing: 8)(
                                $nb->icon === 'circle.fill'
                                    ? Circle()
                                        ->fill($nbAccent)
                                        ->frame(width: 6, height: 6)
                                        ->frame(width: 16, height: 16)
                                    : Image(systemName: $nb->icon)
                                        ->font(Font::system(13, Weight::medium))
                                        ->foregroundStyle(Color::secondary)
                                        ->frame(width: 16, height: 16),
                                Text(verbatim: $nb->name)
                                    ->font(Font::system(13, Weight::semibold))
                                    ->foregroundStyle(Color::primary)
                                    ->lineLimit(1),
                                Spacer(),
                            )
                                ->padding(Edge::horizontal, 8)
                                ->frame(height: 36),
                            array_map(
                                fn(array $e) => HStack(spacing: 8)(
                                    Image(
                                        systemName: BrowserSavedItems::isFolder($e['row']->kind)
                                            ? ($e['open'] ? 'folder.fill' : 'folder')
                                            : 'globe',
                                    )
                                        ->font(Font::system(14, Weight::medium))
                                        ->foregroundStyle(
                                            BrowserSavedItems::isFolder($e['row']->kind) ? $nbAccent : Color::secondary,
                                        )
                                        ->frame(width: 16, height: 16),
                                    Text(verbatim: $e['row']->title)
                                        ->font(Font::system(13, Weight::medium))
                                        ->foregroundStyle(Color::primary)
                                        ->lineLimit(1),
                                    Spacer(),
                                )
                                    ->padding(Edge::leading, 8 + ($e['depth'] * 20))
                                    ->frame(height: 36),
                                array_slice($nbPinned, 0, 12),
                            ),
                            Rectangle()
                                ->fill(Color::primary->opacity(0.08))
                                ->frame(maxWidth: INF, height: 1)
                                ->padding(Edge::horizontal, 8),
                            HStack(spacing: 8)(
                                Image(systemName: 'plus')->font(Font::system(16, Weight::medium)),
                                Text('New Tab')->font(Font::system(13, Weight::medium)),
                                Spacer(),
                            )
                                ->foregroundStyle(Color::secondary)
                                ->padding(Edge::horizontal, 8)
                                ->frame(height: 36),
                            array_map(
                                fn(array $tr) => HStack(spacing: 8)(
                                    Image(systemName: 'globe')
                                        ->font(Font::system(14, Weight::medium))
                                        ->foregroundStyle(Color::secondary)
                                        ->frame(width: 16, height: 16),
                                    Text(verbatim: $this->tabLabel($tr))
                                        ->font(Font::system(13, Weight::medium))
                                        ->foregroundStyle(Color::primary)
                                        ->lineLimit(1),
                                    Spacer(),
                                )
                                    ->padding(Edge::horizontal, 8)
                                    ->frame(height: 36),
                                array_slice($nbTabs, 0, 8),
                            ),
                            Spacer(),
                        )
                            ->padding(Edge::horizontal, 8)
                            ->frame(
                                width: $sidebarWidth,
                                height: max(0, $h - $neighborTop - 46),
                                alignment: Alignment::topLeading,
                            )
                            ->offset(x: $nbX)
                            ->allowsHitTesting(false);
                    }
                    $dragDropLine = null;
                    if ($this->draggingRowId !== null && $this->dropLineY !== null && $sidebarVisible) {
                        $indent = $this->dropDepth * 20.0;
                        $lineW = max(24.0, $sidebarWidth - 16.0 - $indent);
                        // NookDesign.Motion.tabReorder = Animation.easeOut(duration: 0.10)
                        $dragDropLine = HStack(spacing: 0)(
                            Circle()->stroke(Color::primary->opacity(0.75), 2)->frame(width: 6, height: 6),
                            Capsule()->fill(Color::primary->opacity(0.75))->frame(maxWidth: INF, height: 2),
                        )
                            ->frame(width: $lineW, height: 6)
                            ->offset(x: 8.0 + $indent, y: $this->dropLineY - 3.0)
                            ->id('drag-drop-line')
                            ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
                            ->animation(new \MyPHP\UI\Animation(0.10), value: [$this->dropLineY, $this->dropDepth])
                            ->allowsHitTesting(false);
                    }
                    // The page, where a tab dragged from the sidebar shows Nook's split cards (SplitDropCaptureView over the web content).
                    $pageX = $sidebarVisible ? $sidebarWidth : 8.0;
                    $this->recordDropRect('page', [$pageX, 8.0, max(0.0, $w - $pageX - 8.0), max(0.0, $h - 16.0)]);
                    $dragCard = null;
                    if (
                        $this->draggingRowId !== null
                        && $this->dragCardTitle !== ''
                        && ($this->dragX > 0 || $this->dragY > 0)
                    ) {
                        // NookDragPreviewWindow: morphs from full sidebar row (W×36) into a 48×48 favorite tile over Favorites.
                        $isFavTile = $this->dropTargetSection === 'favorite';
                        $rowW = max(140.0, $sidebarWidth - 16.0);
                        $cardW = $isFavTile ? 48.0 : $rowW;
                        $cardH = $isFavTile ? 48.0 : 36.0;
                        $grabFrac = max(0.0, min(1.0, $this->dragGrabX / $rowW));
                        $cardX = max(4.0, $this->dragX - ($cardW * $grabFrac));
                        $cardY = max(4.0, $this->dragY - ($isFavTile ? 24.0 : $this->dragGrabY));
                        $cardAnim = new \MyPHP\UI\Animation(spring: new \MyPHP\UI\SpringOptions(0.22, 0.12));
                        $dragCard = HStack(spacing: $isFavTile ? 0 : 8)(
                            ($this->dragCardIcon !== null
                                ? Image($this->dragCardIcon)->resizable()->scaledToFit()
                                : Image(systemName: $this->dragCardSymbol)
                                    ->font(Font::system(14, Weight::medium))
                                    ->foregroundStyle(
                                        $this->dragCardSymbol === 'folder.fill' ? $folderTint : Color::secondary,
                                    ))
                                ->frame(width: 16, height: 16), // a Favorite tile's icon is Arc's 16 pt too
                            $isFavTile
                                ? null
                                : Text(verbatim: $this->dragCardTitle)
                                    ->font(Font::system(13, Weight::medium))
                                    ->foregroundStyle(Color::primary)
                                    ->lineLimit(1),
                            $isFavTile ? null : Spacer(),
                        )
                            ->padding(Edge::horizontal, $isFavTile ? 0 : 10)
                            ->frame(
                                width: $cardW,
                                height: $cardH,
                                alignment: $isFavTile ? Alignment::center : Alignment::leading,
                            )
                            ->background(Color::secondarySystemBackground)
                            ->cornerRadius(12)
                            ->overlay(
                                RoundedRectangle(cornerRadius: 12)
                                    ->stroke(Color::primary->opacity(0.12), 1)
                                    ->allowsHitTesting(false),
                            )
                            ->shadow(Color::black->opacity(0.28), radius: 10, y: 4)
                            ->opacity(0.95)
                            ->id('drag-floating-card')
                            ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
                            ->animation($cardAnim, value: $isFavTile)
                            ->offset(x: $cardX, y: $cardY)
                            ->allowsHitTesting(false);
                    }
                    $indicator = $spaceTheme === null ? Color::secondary : Color::rgb($spaceTheme->accent());
                    return ZStack(alignment: Alignment::topLeading)(
                        $neighborOverlay === null || $libraryOut
                            ? null
                            : ZStack(alignment: Alignment::topLeading)($neighborOverlay)
                                ->frame(
                                    width: $sidebarWidth,
                                    height: max(0, $h - $neighborTop - 46),
                                    alignment: Alignment::topLeading,
                                )
                                ->clipped()
                                ->padding(Edge::top, $neighborTop)
                                ->allowsHitTesting(false),
                        $libraryOut ? null : $dragDropLine,
                        $libraryOut || !$this->splitPreview
                            ? null
                            : \AgcBrowser\BrowserSplitPreviewOverlay::view(
                                $this,
                                [$pageX, 8.0, max(0.0, $w - $pageX - 8.0), max(0.0, $h - 16.0)],
                                $folderTint,
                            ),
                        $libraryOut ? null : $dragCard,
                        $libraryOut
                            ? null
                            : VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                                Spacer()->frame(height: 10),
                                HStack(spacing: 0)(
                                    Spacer()->frame(width: $sidebarWidth - 4),
                                    Rectangle()
                                        ->fill(Color::clear)
                                        ->frame(width: 8, height: $h - 20)
                                        ->overlay(
                                            RoundedRectangle(cornerRadius: 2)
                                                ->fill($this->sidebarResizeHovered ? $indicator : Color::clear)
                                                ->frame(width: 2, height: $h - 20)
                                                ->allowsHitTesting(false),
                                        )
                                        ->pointerStyle(\MyPHP\UI\Cursor::ResizeColumn)
                                        ->onHover(fn(bool $inside) => $this->sidebarResizeHovered = $inside)
                                        ->gesture(DragGesture(minimumDistance: 3)
                                            ->onChanged(fn(
                                                \MyPHP\UI\Declarative\DragGestureValue $v,
                                            ) => $this->resizeSidebar($v->translation->width, $v->velocity->width))
                                            ->onEnded(fn() => $this->finishSidebarResize()))
                                        ->onTapGesture(fn() => $this->resetSidebarWidth(), count: 2)
                                        ->accessibilityLabel('Resize Sidebar')
                                        ->id('sidebar-resize'),
                                    Spacer(),
                                ),
                                Spacer()->frame(height: 10),
                            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading),
                        $passwordPromptView,
                        $toastView === null
                            ? null
                            : HStack()(Spacer(), $toastView)
                                ->padding(Edge::top, 16)
                                ->padding(Edge::trailing, 16)
                                ->allowsHitTesting(false),
                    )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
                }
                $availW = $sidebarVisible ? max(240.0, $w - $sidebarWidth) : $w;
                $width = $palette ? min(680, max(240, $availW - 48)) : min(440, max(240, $w - 32));
                $radius = $palette ? 16 : 15;
                $panel = VStack(alignment: HorizontalAlignment::leading, spacing: $palette ? 6 : 0)(
                    HStack(spacing: $palette ? 12 : 12)(
                        Image(
                            systemName: $palette && NavigationInput::isAddress($this->address)
                                ? 'globe'
                                : 'magnifyingglass',
                        )
                            ->font(Font::system($palette ? 16 : 15, Weight::medium))
                            ->foregroundStyle(Color::secondary)
                            ->frame(width: 18, height: 18),
                        $address()->frame(maxWidth: INF),
                        $palette && trim($this->address) !== '' && !NavigationInput::isAddress($this->address)
                            ? Button(
                                'Look It Up',
                                systemImage: 'sparkle.magnifyingglass',
                                action: fn() => App::later(fn() => $this->runLookItUp($this->address)),
                            )
                                ->buttonStyle(ButtonStyle::bordered)
                                ->font(Font::system(11, Weight::medium))
                            : null,
                    )
                        ->padding(Edge::horizontal, $palette ? 8 : 16)
                        ->padding(Edge::vertical, $palette ? 8 : 0)
                        ->frame(height: $palette ? null : 50),
                    $suggestions === []
                        ? null
                        : Rectangle()
                            ->fill(Color::primary->opacity(0.08))
                            ->frame(height: 0.5)
                            ->padding(Edge::horizontal, $palette ? 0 : 10),
                    $suggestions === []
                        ? null
                        : VStack(spacing: $palette ? 5 : 0)(Each($suggestions, id: 'id')(function (array $row) use (
                            $chosen,
                            $palette,
                            $folderTint,
                        ) {
                            $selected = $chosen === $row['id'];
                            $typed = $row['id'] === 'typed';
                            $isHist = str_starts_with($row['id'], 'history:');
                            $fg = $palette && $selected ? Color::white : Color::primary;
                            $subFg = $palette && $selected ? Color::white->opacity(0.85) : Color::secondary;
                            $icon = $row['favicon'] !== null
                                ? Image($row['favicon'])->resizable()->scaledToFit()
                                : Image(systemName: $row['symbol'])
                                    ->font(Font::system(13, Weight::regular))
                                    ->foregroundStyle($subFg);
                            $label = $palette
                                ? HStack(spacing: 9)(
                                    $icon
                                        ->frame(width: 14, height: 14)
                                        ->frame(width: 24, height: 24)
                                        ->background(
                                            $typed
                                                ? Color::clear
                                                : (
                                                    $selected
                                                        ? Color::white->opacity(0.18)
                                                        : Color::primary->opacity(0.045)
                                                ),
                                        )
                                        ->cornerRadius(6),
                                    Text(verbatim: $row['title'])
                                        ->font(Font::system(13, Weight::semibold))
                                        ->foregroundStyle($fg)
                                        ->lineLimit(1)
                                        ->layoutPriority(1),
                                    Spacer(),
                                    $typed
                                        ? null
                                        : (
                                            $isHist
                                                ? Text(verbatim: $row['detail'])
                                                    ->font(Font::system(12, Weight::medium))
                                                    ->foregroundStyle($subFg)
                                                    ->lineLimit(1)
                                                : HStack(spacing: 10)(
                                                    Text(verbatim: $row['detail'])
                                                        ->font(Font::system(12, Weight::medium))
                                                        ->foregroundStyle($subFg)
                                                        ->lineLimit(1),
                                                    Image(systemName: 'arrow.right')
                                                        ->font(Font::system(13, Weight::semibold))
                                                        ->foregroundStyle($selected ? $folderTint : Color::secondary)
                                                        ->frame(width: 16, height: 16)
                                                        ->frame(width: 24, height: 24)
                                                        ->background(
                                                            $selected ? Color::white : Color::primary->opacity(0.045),
                                                        )
                                                        ->cornerRadius(6),
                                                )
                                        ),
                                ) : HStack(spacing: 12)(
                                    $icon->frame(width: 20, height: 20),
                                    Text(verbatim: $row['title'])
                                        ->font(Font::system(12, Weight::medium))
                                        ->lineLimit(1)
                                        ->layoutPriority(1),
                                    $row['host'] === ''
                                        ? null
                                        : Text(verbatim: '— ' . $row['host'])
                                            ->font(Font::system(11, Weight::medium))
                                            ->foregroundStyle(Color::secondary)
                                            ->lineLimit(1)
                                            ->truncationMode(TruncationMode::head),
                                    Spacer(),
                                );
                            return Button(
                                action: fn() => $this->chooseAddressSuggestion($row['id']),
                                label: $label->padding(Edge::horizontal, $palette ? 10 : 12)->frame(
                                    maxWidth: INF,
                                    height: $palette ? 46 : 45,
                                ),
                            )
                                ->buttonStyle(ButtonStyle::plain)
                                ->background(
                                    $palette && $selected
                                        ? $folderTint
                                        : Color::primary->opacity(
                                            $selected ? 0.08 : ($this->addressHoverChoice === $row['id'] ? 0.045 : 0),
                                        ),
                                )
                                ->cornerRadius($palette ? 8 : 7)
                                ->onHover(function (bool $inside) use ($row) {
                                    if ($inside) {
                                        $this->addressHoverChoice = $row['id'];
                                    } elseif ($this->addressHoverChoice === $row['id']) {
                                        $this->addressHoverChoice = null;
                                    }
                                })
                                ->accessibilityLabel(Text(verbatim: $row['title'] . ' — ' . $row['detail']));
                        }))
                            ->padding($palette ? 0 : 6),
                )
                    ->padding($palette ? 10 : 0)
                    ->frame(width: $width)
                    ->background($palette ? Color::secondarySystemBackground : Color::background)
                    ->cornerRadius($radius)
                    ->overlay(
                        RoundedRectangle(cornerRadius: $radius)
                            ->stroke(Color::primary->opacity($palette ? 0.08 : 0.2), lineWidth: $palette ? 1 : 0.5)
                            ->allowsHitTesting(false),
                    )
                    ->shadow(
                        Color::black->opacity($palette ? 0.28 : 0.32),
                        radius: $palette ? 32 : 24,
                        y: $palette ? 12 : 10,
                    )
                    ->onTapGesture(static function () {})
                    ->accessibilityLabel('Address Search Panel');
                $paletteX = $sidebarVisible
                    ? $sidebarWidth + max(16.0, ($availW - $width) / 2.0)
                    : max(10.0, ($w - $width) / 2.0);
                $dismissX = $palette && $sidebarVisible ? $sidebarWidth : 0.0;
                $panelX = $palette ? $paletteX : 8.0;
                $panelY = $palette ? max(44.0, ($h - 328.0) / 2.0) : 44.0;
                return ZStack(alignment: Alignment::topLeading)(
                    VStack(spacing: 0)(
                        Spacer()->frame(height: 38.0)->allowsHitTesting(false),
                        HStack(spacing: 0)(
                            $dismissX > 0 ? Spacer()->frame(width: $dismissX)->allowsHitTesting(false) : null,
                            Rectangle()
                                ->fill(Color::clear)
                                ->frame(maxWidth: INF, maxHeight: INF)
                                ->onTapGesture(fn() => $this->dismissAddress())
                                ->id('address-dismiss'),
                        )->frame(maxWidth: INF, maxHeight: INF),
                    )->frame(maxWidth: INF, maxHeight: INF),
                    VStack(alignment: HorizontalAlignment::leading, spacing: 0)(
                        Spacer()->frame(height: $panelY)->allowsHitTesting(false),
                        HStack(alignment: VerticalAlignment::top, spacing: 0)(
                            Spacer()->frame(width: $panelX)->allowsHitTesting(false),
                            $panel->id('address-panel'),
                        ),
                    ),
                    $toastView === null
                        ? null
                        : HStack()(Spacer(), $toastView)
                            ->padding(Edge::top, 16)
                            ->padding(Edge::trailing, 16)
                            ->allowsHitTesting(false),
                )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading);
            })->frame(maxWidth: INF, maxHeight: INF),
            Alignment::topLeading,
        );
};
