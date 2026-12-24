<?php

declare(strict_types=1);

use MyPHP\App;

return function ($tab, $page, $closeTab, $navigation, $sidebarVisible, $dark, $folderTint) {
    // Hover-only row actions are unavailable on touch. Keep the existing detail
    // toolbar there, including the stack's Back button when MyPHP collapses.
    $showToolbar = !$sidebarVisible || \MyPHP\Device::isTouch();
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
                                            ->fill(
                                                $this->splitDividerHovered
                                                    ? $folderTint
                                                    : Color::primary->opacity(0.15),
                                            )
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
                                $renderPane((string) $this->splitRightId, 'right')->frame(
                                    width: $rightW,
                                    maxHeight: INF,
                                ),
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
                                                    $page === null || !($tab['showWeb'] ?? false)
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
                                                            $page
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
                                                                ? VStack(
                                                                    alignment: HorizontalAlignment::trailing,
                                                                    spacing: 6,
                                                                )(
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
                                                                        Toggle(
                                                                            'Match Case',
                                                                            isOn: $this->find->matchCase,
                                                                        )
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
                                                                            label: Label(
                                                                                'Close Find',
                                                                                systemImage: 'xmark',
                                                                            ),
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
                                                                                ->stroke(
                                                                                    Color::primary->opacity(0.14),
                                                                                    1,
                                                                                )
                                                                                ->allowsHitTesting(false),
                                                                        )
                                                                        ->shadow(
                                                                            Color::black->opacity(0.24),
                                                                            radius: 14,
                                                                            y: 4,
                                                                        )
                                                                        ->id('find-bar'),
                                                                    $this->find->askAnswer !== ''
                                                                        ? HStack(spacing: 8)(
                                                                            Image(systemName: 'sparkles')
                                                                                ->font(Font::system(
                                                                                    12,
                                                                                    Weight::semibold,
                                                                                ))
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
                                                                            ->background(
                                                                                Color::secondarySystemBackground,
                                                                            )
                                                                            ->cornerRadius(10)
                                                                            ->overlay(
                                                                                RoundedRectangle(cornerRadius: 10)
                                                                                    ->stroke(
                                                                                        Color::primary->opacity(0.12),
                                                                                        1,
                                                                                    )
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
                                                                        action: fn() => App::later(
                                                                            fn() => $this->zoom(-1),
                                                                        ),
                                                                        label: Label('Zoom Out', systemImage: 'minus'),
                                                                    )
                                                                        ->labelStyle(LabelStyle::iconOnly)
                                                                        ->buttonStyle(ButtonStyle::bordered),
                                                                    Text(verbatim: (int) round(
                                                                        ($tab['zoom'] ?? 1.0) * 100,
                                                                    ) . '%')
                                                                        ->font(Font::system(12, Weight::semibold))
                                                                        ->frame(width: 44),
                                                                    Button(
                                                                        action: fn() => App::later(
                                                                            fn() => $this->zoom(1),
                                                                        ),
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
                                                                    ->shadow(
                                                                        Color::black->opacity(0.22),
                                                                        radius: 12,
                                                                        y: 4,
                                                                    )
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
                                                                                ->stroke(
                                                                                    Color::primary->opacity(0.12),
                                                                                    1,
                                                                                )
                                                                                ->allowsHitTesting(false),
                                                                        )
                                                                        ->frame(
                                                                            maxWidth: 460,
                                                                            alignment: Alignment::leading,
                                                                        )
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
                )
        ))
        ->id(
            $this->historyVisible
                ? 'history'
                : (
                    $activeNote !== null
                        ? 'note:' . $activeNote->noteId
                        : (
                            $showSplit
                                ? 'split:' . $this->splitLeftId . ':' . $this->splitRightId
                                : $tab['id'] ?? 'empty'
                        )
                ),
        )
        ->overlay(\AgcBrowser\BrowserPageLoadingIndicator::view($tab, $pageInset), Alignment::top)
        // Nook's WindowBackground().backgroundDraggable(): the window moves by the frame around the page, the strip above it
        // among it, as by a title bar; the page and the controls keep their presses.
        ->gesture(WindowDragGesture())
        ->toolbarVisibility(
            $showToolbar ? Visibility::visible : Visibility::hidden,
            for: ToolbarPlacement::navigationBar,
        )
        ->alert($this->error, isPresented: $this->showError);
    if ($showToolbar) {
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
                $closeTab(),
            ]);
    }
    return $detail;
};
