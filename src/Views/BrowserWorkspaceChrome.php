<?php

declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSpaceRecord, NavigationInput};
use MyPHP\App;

return function ($shell, $sidebar, $sidebarVisible, $sidebarWidth, $spaceTheme, $dark, $folderTint, float $target) {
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
            ->keyboardType(KeyboardType::webSearch)
            ->textInputAutocapitalization(TextInputAutocapitalization::never)
            ->autocorrectionDisabled()
            ->submitLabel(SubmitLabel::go)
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
    $shell
        ->onAppear(function (): void {
            // On a cold external launch the draft can precede the first frame.
            if ($this->preview && $this->commandPalette->isVisible) {
                $this->commandPaletteVisibilityChanged();
            }
        })
        ->onChange(of: $this->tabs->selection, action: fn() => $this->selectionChanged(true))
        ->onChange(of: $this->addressFocused, action: fn() => $this->addressFocusChanged())
        ->onChange(
            of: ($this->commandPalette->isVisible ? '1:' : '0:') . $this->commandPalette->generation,
            action: fn() => $this->commandPaletteVisibilityChanged(),
        )
        ->onChange(of: $this->dialog->isVisible, action: fn() => $this->dialogVisibilityChanged());
    // Preserve the same gutter centers as targets grow around their artwork.
    $spaceHeight = max(28.0, $target);
    $dockHeight = max(32.0, $target);
    $buttonSide = max(30.0, $target);
    $gutter = $buttonSide + 2;
    $desktopDock = $this->preview === null;
    $dock = fn() => VStack(spacing: 6)(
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
        // Keep the dots centered between equal gutters. On touch, expand the
        // targets, not the symbols, and scroll instead of shrinking below 44 pt.
        ZStack()(
            $this->isPrivate()
                ? (
                    $this->privateOwner !== null
                        ? Button('Close Private Tabs', action: fn() => App::later(
                            fn() => $this->endPrivateBrowsing(),
                        ))
                            ->frame(maxWidth: INF)
                            ->padding(Edge::horizontal, $gutter)
                            ->accessibilityLabel('Close Private Tabs')
                        : Text('Private')->foregroundStyle(Color::secondary)->frame(maxWidth: INF)
                )
                : GeometryReader(function (GeometryProxy $g) use (
                    $spaceTheme,
                    $target,
                    $spaceHeight,
                    $desktopDock,
                    $dark,
                ) {
                    // Keep the shared sizing and scroll path; the desktop
                    // reference has about 26.5 pt between full-size marks.
                    $count = count($this->spaces->items);
                    $width = max(0.0, $g->size[0]);
                    $size = max($target, min(
                        $desktopDock ? 22.5 : 24.0,
                        max(8.0, ($width - (4 * max(0, $count - 1))) / max(1, $count)),
                    ));
                    $gap = $count <= 1 ? 0.0 : min(4.0, max(0.0, ($width - ($size * $count)) / ($count - 1)));
                    $row = HStack(spacing: $gap)(Each(
                        array_values($this->spaces->items),
                        id: 'spaceId',
                    )(function (BrowserSpaceRecord $space) use ($size, $spaceTheme, $spaceHeight, $desktopDock, $dark) {
                        $selected = $this->spaces->selection === $space->spaceId;
                        $p = $this->spaceDotProgress($space->spaceId);
                        $theme = $selected ? $spaceTheme : $space->theme();
                        $color = $theme !== null
                            ? Color::rgb($theme->accent())
                            : ($selected ? Color::accentColor : Color::secondary);
                        $squeezed = $size < 22;
                        $icon = $space->displayIcon();
                        $dot = $icon === 'circle.fill' || $squeezed && (!$desktopDock || !$selected);
                        $faint = $dark ? 0.18 : 0.25;
                        $desktopInk = Color::primary->opacity($faint + ((0.50 - $faint) * $p));
                        $dotColor = $desktopDock
                            ? $desktopInk
                            : (
                                $p > 0.5
                                    ? ($theme !== null ? Color::rgb($theme->accent()) : Color::primary)
                                    : Color::secondary->opacity(0.55 + (0.35 * $p))
                            );
                        $iconColor = $desktopDock ? $desktopInk : ($p > 0.5 ? $color : Color::secondary->opacity(0.65));
                        $dotSize = $desktopDock ? 7.5 : 8.0;
                        $mark = $dot
                            ? Circle()->fill($dotColor)->frame(width: $dotSize, height: $dotSize)
                            : ($desktopDock || $icon === \AgcBrowser\BrowserSpaces::SATURN_ICON
                                ? \AgcBrowser\BrowserDockGlyphs::space($icon, min(15.0, $size), $iconColor)
                                : Image(systemName: $icon)->foregroundStyle($iconColor))
                                ->frame(width: min(15.0, $size), height: 15);
                        // Scale the indicator alone; its button never moves during selection.
                        $dotScale = $desktopDock ? ($squeezed ? 0.5 + (0.5 * $p) : 1.0) : (6 + (2 * $p)) / 8;
                        $mark
                            ->scaleEffect($dot ? $dotScale : (13 + (2 * $p)) / 15)
                            ->animation(\MyPHP\UI\Animation::easeInOut(0.18), value: $selected)
                            ->id('space-mark-' . $space->spaceId);
                        return Button(
                            action: fn() => App::later(fn() => $this->switchSpace($space->spaceId)),
                            label: $mark->frame(width: $size, height: $spaceHeight),
                        )
                            ->frame(width: $size, height: $spaceHeight)
                            ->background(Color::clear)
                            ->accessibilityLabel(Text(verbatim: $space->name))
                            ->help(Text(verbatim: $space->name));
                    }))
                        ->buttonStyle(ButtonStyle::borderless);
                    if (($size * $count) <= $width) {
                        return $row->frame(maxWidth: INF, height: $spaceHeight);
                    }
                    $strip = ScrollView(Axis::horizontal)($row)->frame(height: $spaceHeight);
                    // Each supplies the Space IDs. Reveal only on entry or a
                    // selection/layout change, never while browsing the strip.
                    $active = $this->spaces->active();
                    $id = $active->spaceId;
                    // Center a whole number of buttons, not a clipped sliver
                    // of the fourth dot at either end of the strip.
                    $viewport = min($width, max(1, floor($width / $size)) * $size);
                    $slot = [$id, $active->position, $count, $viewport];
                    return ScrollViewReader(fn(ScrollViewProxy $proxy) => $strip
                        ->onAppear(fn() => $proxy->scrollTo($id))
                        ->onChange(of: $slot, action: fn() => $proxy->scrollTo($id)))
                        ->frame(width: $viewport, height: $spaceHeight)
                        ->frame(maxWidth: INF);
                })
                    ->frame(height: $spaceHeight)
                    ->frame(maxWidth: INF)
                    ->padding(Edge::horizontal, $gutter),
            HStack(spacing: 2)(
                \AgcBrowser\BrowserSidebarLibraryButton::view($this, $desktopDock),
                Spacer(minLength: 0),
                $this->isPrivate() ? null : \AgcBrowser\BrowserCreateMenu::button($this, $desktopDock),
            ),
        )
            ->frame(height: $dockHeight)
            ->buttonStyle(ButtonStyle::borderless),
    );
    // Keep the dock on the source column, including when the split becomes a stack.
    // Arc reference: centers 23 pt from each side and 24 pt above the base.
    $sidebar->safeAreaInset(Edge::bottom, content: fn() => $dock()
        ->padding(Edge::horizontal, max(0, 23 - ($buttonSide / 2)))
        ->padding(Edge::top, 4)
        ->padding(Edge::bottom, max(0, 24 - ($dockHeight / 2))));
    $textureView = static fn(string $kind, float $opacity) => NoiseTexture($kind, opacity: $opacity);
    // Unified window chrome across both sidebar and page gutter (like Nook/Arc): the split view draws none of its
    // own, which suppresses the 1pt split seam so the rounded page corner has no dark notch.
    $shell->background(Color::clear);
    $themePanel = fn(float $height) => \AgcBrowser\BrowserThemeEditorView::panel($this, $dark, $textureView, $height);
    if ($this->onboardingVisible && !$this->isPrivate()) {
        return \AgcBrowser\BrowserOnboardingView::render($this, $textureView);
    }
    // Layering as in Nook's WindowView. Bottom: the window background, which never moves. Middle: the push
    // container, holding the Library and above it the browser, which shifts right to uncover it. Sheets and the
    // overlay are attached to the outer stack, so they stay in window coordinates while the browser is shifted.
    return ZStack(alignment: Alignment::topLeading)(
        \AgcBrowser\BrowserSpaceChrome::windowBackground($this, $spaceTheme, $dark)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->ignoresSafeArea(SafeAreaRegions::container)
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
                if ($this->themeEditorVisible && !$this->addressPanelVisible()) {
                    return ZStack(alignment: Alignment::topLeading)(
                        Rectangle()
                            ->fill(Color::clear)
                            ->frame(maxWidth: INF, maxHeight: INF)
                            ->onTapGesture(fn() => $this->closeThemeEditor())
                            ->id('theme-dismiss'),
                        $themePanel($h)
                            ->padding(Edge::leading, 8)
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
                                    action: fn() => App::later(fn() => $this->requestNewTab()),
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
                                $nb->displayIcon() === 'circle.fill'
                                    ? Circle()
                                        ->fill($nbAccent)
                                        ->frame(width: 6, height: 6)
                                        ->frame(width: 16, height: 16)
                                    : \AgcBrowser\BrowserDockGlyphs::space(
                                        $nb->displayIcon(),
                                        13,
                                        Color::secondary,
                                        Weight::medium,
                                    )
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
                        $cardH = $isFavTile ? 48.0 : \AgcBrowser\BrowserState::SIDEBAR_ROW_HEIGHT;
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
                // In a regular split the palette is centered over the document.
                $besideSidebar = $sidebarVisible;
                $availW = $besideSidebar ? max(240.0, $w - $sidebarWidth) : $w;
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
                        $palette
                        && $this->allowsWebNavigation()
                        && trim($this->address) !== ''
                        && !NavigationInput::isAddress($this->address)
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
                $paletteX = $besideSidebar
                    ? $sidebarWidth + max(16.0, ($availW - $width) / 2.0)
                    : max(10.0, ($w - $width) / 2.0);
                $dismissX = $palette && $besideSidebar ? $sidebarWidth : 0.0;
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
