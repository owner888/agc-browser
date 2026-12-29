<?php

declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSavedRecord, BrowserSpaceRecord, BrowserSpaces};
use MyPHP\App;

$tabRows = require __DIR__ . '/BrowserTabRows.php';
$workspacePage = require __DIR__ . '/BrowserWorkspacePage.php';
$chrome = require __DIR__ . '/BrowserWorkspaceChrome.php';

return function ($sidebar, $tab, $page, $tabRow, $openTab, $closeTab, $compact) use (
    $tabRows,
    $workspacePage,
    $chrome,
) {
    $this->reconcileDrag();
    // Reference Nook's sidebar-first chrome: navigation beside the lights,
    // address below it, space heading/New Tab, tabs, then the space dock.
    $sidebarVisible = $this->visibility !== NavigationSplitViewVisibility::detailOnly;
    $spaceId = $this->spaces->selection;
    $favorites = $this->profileFavorites();
    $allPinnedOutline = $this->isPrivate() ? [] : $this->saved->pinnedOutline($spaceId);
    $pinnedCollapsed = $this->isPinnedCollapsed($spaceId);
    $displayAddress = $this->addressDisplay();
    $addressTarget = function (\MyPHP\UI\Declarative\View $button) {
        if (!$this->preview || !$this->canUsePadCommands() || !$this->canOpenTab()) {
            return $button;
        }
        $owner = $this->tabs->selection;
        if (App::isIOS() && $this->acceptsPadDrop()) {
            $button = ZStack()($button)->dropDestination(
                for: \AgcBrowser\BrowserPadDrag::class,
                action: fn(\AgcBrowser\BrowserPadDrag $drag) => App::later(
                    fn() => $this->receivePadDrag($drag, $owner),
                ),
            );
        }
        return $button->dropDestination(
            for: new \MyPHP\Transfer\DropOptions([\MyPHP\Transfer\Format::URI_LIST, \MyPHP\Transfer\Format::TEXT]),
            action: function (\MyPHP\Transfer\Drop $drop) use ($owner): void {
                $draft = \AgcBrowser\BrowserState::droppedDraft($drop->data);
                if ($draft !== null) {
                    App::later(function () use ($draft, $owner): void {
                        if ($this->tabs->selection === $owner && $this->canUsePadCommands()) {
                            $this->reviewWebKitAddress($draft, true);
                        }
                    });
                }
            },
        );
    };
    $find = fn() => (
        \MyPHP\Device::isTouch()
        && $page !== null
        && ($tab['showWeb'] ?? false)
        && (!$this->preview?->browsing() || $tab['url'] !== 'about:blank')
                ? [
                    Button(
                        'Find in page',
                        action: fn() => App::later(fn() => $this->showFind()),
                        systemImage: 'doc.text.magnifyingglass',
                    )->help('Find in page'),
                ] : []
    );
    $navigation = fn(bool $inSidebar = false) => [
        Button('Back', action: fn() => App::later(fn() => $this->back()), systemImage: 'arrow.left')
            ->disabled(!($tab['back'] ?? false))
            ->help('Back'),
        Button(
            'Forward',
            action: fn() => App::later(fn() => $this->forward()),
            systemImage: 'arrow.right',
        )
            ->disabled(!($tab['forward'] ?? false))
            ->help('Forward'),
        Button(
            $tab['loading'] ?? false ? 'Stop' : 'Reload',
            action: fn() => $tab !== null
                ? App::later(fn() => $tab['loading'] ?? false
                    ? $this->stop($tab['id'])
                    : $this->reload(
                        $tab['id'],
                    )) : null,
            systemImage: $tab['loading'] ?? false ? 'xmark' : 'arrow.clockwise',
        )
            ->disabled($page === null && !($tab['loading'] ?? false))
            ->help($tab['loading'] ?? false ? 'Stop Loading' : 'Reload'),
        ...($inSidebar ? [] : $find()),
    ];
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
    // UIKit's secondary gray nearly disappears over the active blue Space.
    // Use the desktop hint ink, not a different font or a darker Space.
    $hintColor = Color::secondary;
    if (\MyPHP\Device::isTouch()) {
        static $lightHint = Color::rgb(\MyPHP\UI\Theme::light()->textMuted);
        static $darkHint = Color::rgb(\MyPHP\UI\Theme::dark()->textMuted);
        $hintColor = $dark ? $darkHint : $lightHint;
    }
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
    $besidePage = $sidebarVisible && !$compact;
    $sidebar = $tabRows($sidebar, $tabRow, $openTab, $savedMenu, $rowAction, $folderTint, $trackPin, $hintColor);
    if ($besidePage) {
        $items = $navigation(inSidebar: true);
        if (\MyPHP\Device::isTouch()) {
            // Keep the right-hand navigation cluster fixed as a page loads.
            // Match the Mac's default symbol (13 pt × 1.2) and 32 pt slot.
            foreach ($items as $item) {
                $item->font(Font::system(15.6))->frame(width: 32, height: 36);
            }
            if ($tab !== null) {
                $items = [$closeTab(), ...$find(), Spacer(minLength: 0), ...$items];
            }
        }
        $sidebar->toolbar(...$items);
    }
    $favoriteGrid = function () use (
        $favorites,
        $hintColor,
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
            $candidate = \MyPHP\Device::isTouch() ? $this->firstFavoriteCandidate() : null;
            $hint = VStack(spacing: 8)(
                Image(systemName: 'star.circle.fill')
                    ->font(Font::system(20, Weight::regular))
                    ->foregroundStyle($favTargeted ? Color::primary : $hintColor),
                VStack(spacing: 2)(
                    Text($candidate === null ? 'Drag to add Favorites' : 'Add to Favorites')
                        ->font(Font::system(13, Weight::semibold))
                        ->foregroundStyle($favTargeted ? Color::primary : $hintColor),
                    Text("Favorites keep your most\nused sites and apps close")
                        ->font(Font::system(12, Weight::medium))
                        ->foregroundStyle($hintColor->opacity(0.65))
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
                ->overlay(Canvas(static function (GraphicsContext $g, CGSize $s) use (
                    $favTargeted,
                    $anyDrag,
                    $hintColor,
                ): void {
                    if ($s->width <= 2 || $s->height <= 2) {
                        return;
                    }
                    $p = \MyPHP\UI\Path::rect(0.5, 0.5, $s->width - 1, $s->height - 1, 12)->dash(0, 6, 4);
                    $g->stroke(
                        $p,
                        with: $favTargeted
                            ? Color::primary->opacity(0.5)
                            : ($anyDrag ? Color::primary->opacity(0.4) : $hintColor->opacity(0.3)),
                        lineWidth: 1,
                    );
                })->allowsHitTesting(false));
            if ($candidate === null) {
                return $hint;
            }
            return Button(
                action: fn() => App::later(function () use ($candidate): void {
                    if ($candidate === $this->firstFavoriteCandidate() && $this->profileFavorites() === []) {
                        $this->pinTab($candidate[0], BrowserSavedItems::FAVORITE);
                    }
                }),
                label: $hint,
            )
                ->buttonStyle(ButtonStyle::plain)
                ->accessibilityLabel('Add to Favorites')
                ->id('first-favorite');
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
        $maxHeight = (3 * 48) + (2 * 8);
        $scrollable = \MyPHP\Device::isTouch() && $height > $maxHeight;
        $order = $scrollable ? array_column($favorites, 'savedId') : [];
        $grid = fn(array $items) => LazyVGrid(
            columns: array_fill(0, $columns, GridItem::flexible(minimum: 48)),
            spacing: 8,
        )(
            Each($items, id: 'id')(function (array $entry) use (
                $scrollable,
                $order,
                $savedMenu,
                $rowAction,
                $fill,
                $hoverFill,
                $selected,
                $edge,
                $folderTint,
                $favSpring,
                $favOrderKey,
                $columns,
                $width,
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
                if ($scrollable) {
                    $drag = null;
                } elseif (\MyPHP\Device::isTouch()) {
                    $move = fn(\MyPHP\UI\Declarative\DragGestureValue $v, bool $ended) => $this->dragFavoriteTile(
                        $id,
                        $columns,
                        ($width + 8) / $columns,
                        $v->translation->width,
                        $v->translation->height,
                        $ended,
                    );
                    $drag = DragGesture(minimumDistance: 6)
                        ->onChanged(fn($v) => $move($v, false))
                        ->onEnded(fn($v) => $move($v, true));
                } else {
                    $drag = DragGesture(minimumDistance: 4)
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
                        ));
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
                    ->contextMenu(...$savedMenu($row));
                if ($drag === null) {
                    // Let a swipe scroll. A held tile lifts locally, and the
                    // visible destination owns the drop even after scrolling.
                    return $tile
                        ->draggable(value: ['source' => $id, 'order' => $order])
                        ->dropDestination(for: 'array', action: fn(array $payload) => App::later(
                            fn() => $this->dropFavoriteTile($payload, $id),
                        ));
                }
                $tile->gesture($drag);
                if (\MyPHP\Device::isTouch()) {
                    return $tile;
                }
                $tile->onHover(function (bool $inside) use ($id) {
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
        );
        if ($scrollable) {
            $rows = array_chunk($displayItems, $columns);
            return ScrollView()(LazyVStack(spacing: 8)(
                Each($rows, id: static fn(array $row) => $row[0]['id'])(
                    static fn(array $row) => $grid($row)->frame(maxWidth: INF, height: 48),
                ),
            ))
                ->frame(height: $maxHeight)
                ->id('fav-grid-scroll');
        }
        $grid = $grid($displayItems)
            ->frame(height: $height)
            ->id('fav-grid')
            ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
            ->animation($favSpring, value: $favOrderKey);
        // Beyond three tile rows, scroll the dock so tabs stay reachable
        // even at the minimum window height.
        return $height > $maxHeight ? ScrollView()($grid)->frame(height: $maxHeight) : $grid;
    };
    if ($sidebarVisible) {
        // Keep the painted bar and the native touch target independent.
        $touch = \MyPHP\Device::isTouch();
        $addressHint = $hintColor;
        $addressHeight = 36.0;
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
                $addressTarget(
                    Button(action: fn() => $this->focusAddress(), label: HStack(spacing: 6)(
                        $displayAddress['host'] === ''
                            ? Image(systemName: 'magnifyingglass')
                                ->font(Font::system(11.5, Weight::regular))
                                ->foregroundStyle($addressHint)
                            : null,
                        ($security = $this->webKitSecuritySymbol()) !== null || $displayAddress['insecure']
                            ? Image(systemName: $security ?? 'lock.open.fill')
                                ->foregroundStyle($addressHint)
                                ->frame(width: 13, height: 13)
                            : null,
                        $displayAddress['host'] === ''
                            ? Text('Search or Enter URL…')->foregroundStyle($addressHint)->lineLimit(1)
                            : HStack(spacing: 0)(
                                Text(verbatim: $displayAddress['host'])
                                    ->lineLimit(1)
                                    ->truncationMode(TruncationMode::head)
                                    ->layoutPriority(1),
                                $displayAddress['path'] === ''
                                    ? null
                                    : Text(verbatim: $displayAddress['path'])
                                        ->lineLimit(1)
                                        ->foregroundStyle($addressHint),
                            ),
                        Spacer(),
                    ))
                        ->font(Font::system(12, Weight::medium))
                        ->buttonStyle(ButtonStyle::plain)
                        ->pointerStyle(\MyPHP\UI\Cursor::Text)
                        ->frame(maxWidth: INF, height: $touch ? 44 : 32, alignment: Alignment::leading)
                        ->accessibilityLabel('Address')
                        ->accessibilityValue($displayAddress['host'])
                        ->help('Search or enter address'),
                ),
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
                $touch && $this->canStartPrivateBrowsing()
                    ? \AgcBrowser\BrowserCreateMenu::more($this)
                    : null,
                $trackPin('address-bar', $addressHeight),
            )
                ->padding(Edge::horizontal, 10)
                ->frame(height: $addressHeight)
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
                    $this->isPrivate() || !$this->spaceHeaderHovered && !\MyPHP\Device::isTouch()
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
                            count($this->spaces->items) > 1
                                ? Menu('Move to')(Each(array_values($this->spaces->items), id: 'spaceId')(
                                    fn(BrowserSpaceRecord $target) => Button(
                                        $target->name,
                                        action: fn() => App::later(fn() => $this->moveCurrentSpace(
                                            $spaceId,
                                            $target->spaceId,
                                        )),
                                    )->disabled($target->spaceId === $spaceId),
                                ))
                                : null,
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
            ->padding(Edge::top, $touch && !$compact ? 8 : 0)
            ->padding(Edge::bottom, 2));
    }
    $detail = $workspacePage($tab, $page, $closeTab, $navigation, $besidePage, $dark, $folderTint);
    return [
        $sidebar,
        $detail,
        fn($shell) => $chrome(
            $shell,
            $sidebar,
            $besidePage,
            $sidebarWidth,
            $spaceTheme,
            $dark,
            $folderTint,
        ),
    ];
};
