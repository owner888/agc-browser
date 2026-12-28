<?php

declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSavedRecord};
use MyPHP\App;

return function ($sidebar, $tabRow, $openTab, $savedMenu, $rowAction, $folderTint, $trackPin) {
    $sidebarWidth = $this->sidebarWidth;
    $touch = \MyPHP\Device::isTouch();
    $rowHeight = $touch ? 44.0 : 36.0;
    $rowFont = static fn(bool $active) => Font::system(
        $touch ? 15 : 13,
        $touch && $active ? Weight::semibold : Weight::medium,
    );
    // On touch the title is a scroll surface. Only the trailing grip
    // owns a drag; the rest of the row keeps its tap and context menu.
    $grip = function (string $id, bool $pinned) {
        $value = !$pinned && App::isIOS() ? $this->padGrip($id) : $id;
        $move = fn(\MyPHP\UI\Declarative\DragGestureValue $v, bool $ended) => $this->dragTabGrip(
            $id,
            $pinned,
            $v->translation->width,
            $v->translation->height,
            $ended,
            $v->startLocation->y,
        );
        $drag = DragGesture(minimumDistance: 6)
            ->onChanged(fn($v) => $move($v, false))
            ->onEnded(fn($v) => $move($v, true));
        return ZStack()(
            Image(systemName: 'line.3.horizontal')
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::primary->opacity(0.56))
                ->allowsHitTesting(false),
            // Local value drag: let the enclosing list scroll near its edges
            // without exporting a tab URL or starting a system data transfer.
            Representable(static function (\MyPHP\UI\Context $c) use ($value) {
                $hit = $c->box(44, 44, 0);
                $hit->color = null;
                return $c->drag($hit, $value);
            })->gesture($drag),
        )->accessibilityHidden(true);
    };
    $withDrag = static fn(
        string $id,
        bool $pinned,
        \MyPHP\UI\Declarative\Label $row,
        \MyPHP\UI\Declarative\DragGesture $drag,
    ) => $touch ? $row->sidebarTrailing(static fn() => $grip($id, $pinned)) : $row->gesture($drag);
    // A folded pinned section still shows its selected tab, as Nook/Arc do; the split pair is one row.
    $pinnedOutline = $this->shownPinnedOutline();
    $folders = $this->isPrivate() ? [] : $this->saved->foldersInSpace($this->spaces->selection);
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
    $folderMenu = function (BrowserSavedRecord $folder) use ($folders) {
        $id = $folder->savedId;
        $depth = $this->saved->folderDepth($id);
        return [
            Button('Rename Folder', systemImage: 'pencil', action: fn() => App::later(fn() => $this->startRename(
                $id,
                $folder->title,
            ))),
            Button('Add Tab to Folder', systemImage: 'plus', action: fn() => App::later(
                fn() => $this->requestNewTab($id),
            ))->disabled(!$this->allowsWebNavigation() || !$this->canOpenTab()),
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
                fn() => $this->preview === null
                    ? $this->removeSaved($id)
                    : App::go(fn() => $this->requestFolderRemoval($id)),
            )),
        ];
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
        ->frame(maxWidth: INF, height: $rowHeight)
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
                // With no selection (launch or compact Back), open the half actually tapped.
                $last = $this->tabs->selection === '' ? null : $this->splitLastActive;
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
        $grip,
        $withDrag,
        $touch,
        $rowHeight,
        $rowFont,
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
            $label = HStack(spacing: 8)(
                Image(systemName: $open ? 'chevron.down' : 'chevron.right')
                    ->font(Font::system(11, Weight::semibold))
                    ->foregroundStyle(Color::secondary->opacity(0.65))
                    ->frame(width: 10, height: 10),
                Image(systemName: $open ? 'folder.fill' : 'folder')
                    ->font(Font::system(14, Weight::medium))
                    ->foregroundStyle($folderTint)
                    ->frame(width: 16, height: 16),
                Text(verbatim: $row->title)
                    ->font($rowFont(false))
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
                ->frame(maxWidth: INF, height: $rowHeight, alignment: Alignment::leading);
            if ($touch) {
                return HStack(spacing: 0)(
                    Button(action: fn() => $this->openSaved($id), label: $label)
                        ->buttonStyle(ButtonStyle::plain)
                        ->accessibilityLabel(Text(verbatim: $row->title))
                        ->contextMenu(...$folderMenu($row)),
                    $row->kind === BrowserSavedItems::FOLDER ? $grip($id, true) : null,
                )
                    ->frame(maxWidth: INF, height: $rowHeight)
                    ->background($targeted ? Color::primary->opacity(0.14) : Color::clear)
                    ->cornerRadius(12)
                    ->padding(Edge::leading, $indent)
                    ->opacity($isDragging ? 0.3 : 1)
                    ->id('saved-row-' . $id);
            }
            return $label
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
        return $withDrag(
            $id,
            true,
            Label(
                Text(verbatim: $title),
                systemImage: $icon === null ? ($touch ? 'pin.fill' : 'globe') : null,
                image: $icon,
            )
                ->id('saved-row-' . $id)
                ->tag($this->savedTag($id))
                ->font($rowFont($touch && $this->savedActive($id)))
                ->tint($touch ? Color::primary : Color::secondary)
                ->frame(height: $rowHeight)
                ->cornerRadius(12)
                ->padding(Edge::leading, $indent)
                ->opacity($isDragging ? 0.3 : ($loaded ? 1 : ($touch ? 0.78 : 0.55)))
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
                }),
            DragGesture(minimumDistance: 4)
                ->onChanged(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->dragPinnedRow(
                    $id,
                    $v->translation->height,
                    $v->startLocation->x,
                    $v->startLocation->y,
                ))
                ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $this->endDragPinnedRow(
                    $id,
                    $v->translation->height,
                )),
        )
            ->contextMenu(...$savedMenu($row));
    };
    $sidebarHovered =
        $this->separatorHovered
        || $this->window?->runtime !== null
        && $this->window->runtime->input->mouseInside
        && $this->window->runtime->input->mouseX >= 0
        && $this->window->runtime->input->mouseX <= $sidebarWidth;
    return $sidebar(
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
        !$touch && $pinnedOutline === [] && !$this->isPrivate() && $this->draggingRowId !== null
            ? HStack(spacing: 0)(
                Canvas(static function (GraphicsContext $g, CGSize $s): void {
                    if ($s->width <= 2 || $s->height <= 2) {
                        return;
                    }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke($p, with: Color::primary->opacity(0.4), lineWidth: 1);
                })->frame(maxWidth: INF, height: $rowHeight),
                $trackPin('new-tab', $rowHeight),
            )
                ->background($this->dropTargetSection === 'pinned' ? Color::primary->opacity(0.08) : Color::clear)
                ->cornerRadius(12)
                ->padding(Edge::vertical, 2)
                ->allowsHitTesting(false)
            : Button(
                action: $openTab,
                label: HStack(spacing: 8)(
                    Image(systemName: 'plus')->font(Font::system(16, Weight::medium)),
                    Text('New Tab')->font($rowFont(false)),
                    Spacer(),
                    $this->newTabHovered
                        ? Text('⌘T')->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary)
                        : null,
                    $trackPin('new-tab', $rowHeight),
                )
                    ->padding(Edge::horizontal, 8)
                    ->frame(maxWidth: INF, height: $rowHeight, alignment: Alignment::leading),
            )
                ->foregroundStyle(
                    $this->draftNewTab ? Color::primary : ($touch ? Color::primary->opacity(0.82) : Color::secondary),
                )
                ->buttonStyle(ButtonStyle::plain)
                ->background(Color::primary->opacity($this->draftNewTab ? 0.12 : ($this->newTabHovered ? 0.045 : 0)))
                ->cornerRadius(10)
                ->padding(Edge::vertical, 2)
                ->onHover(fn(bool $inside) => $this->newTabHovered = $inside)
                ->disabled(!$this->canOpenTab())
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
            $withDrag,
            $renderSavedRow,
            $rowAction,
            $addToFolderMenu,
            $inlineRename,
            $folderTint,
            $touch,
            $rowHeight,
            $rowFont,
            $ordAboveMap,
            $ordSelCount,
            $splitAnchor,
            $splitTabRow,
            $tabRow,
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
            $rowView = $withDrag(
                $id,
                false,
                $tabRow($row)
                    ->font($rowFont($id === $this->tabs->selection))
                    ->tint($touch ? Color::primary : Color::secondary)
                    ->frame(height: $rowHeight)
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
                    }),
                DragGesture(minimumDistance: 4)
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
};
