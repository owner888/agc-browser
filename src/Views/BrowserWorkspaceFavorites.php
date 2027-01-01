<?php

declare(strict_types=1);

use AgcBrowser\{BrowserSavedItems, BrowserSavedRecord, BrowserSidebarDrag, BrowserState};
use MyPHP\App;

return function (
    bool $touch,
    array $favorites,
    $hintColor,
    Closure $savedMenu,
    float $sidebarWidth,
    $spaceTheme,
    array $themeStops,
    bool $dark,
) {
    $anyDrag = $this->draggingRowId !== null;
    $favTargeted = $this->dropTargetSection === 'favorite';
    if ($favorites === []) {
        $this->favoriteOffset = 0.0;
        if ($this->isPrivate()) {
            return null;
        }
        $candidate = $touch ? $this->firstFavoriteCandidate() : null;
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
    [$columns, $pitch] = BrowserState::favoriteGridMetrics(count($displayItems), $width);
    $height = (ceil(count($displayItems) / $columns) * BrowserState::FAVORITE_PITCH) - BrowserState::FAVORITE_GAP;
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
    $maxHeight = (3 * BrowserState::FAVORITE_PITCH) - BrowserState::FAVORITE_GAP;
    $scrollable = $height > $maxHeight;
    $order = $touch && $scrollable ? array_column($favorites, 'savedId') : null;
    $grid = fn(array $items) => LazyVGrid(
        columns: array_fill(0, $columns, GridItem::flexible(minimum: BrowserState::FAVORITE_TILE)),
        spacing: BrowserState::FAVORITE_GAP,
    )(
        Each($items, id: 'id')(function (array $entry) use (
            $touch,
            $scrollable,
            $order,
            $savedMenu,
            $fill,
            $hoverFill,
            $selected,
            $edge,
            $favSpring,
            $favOrderKey,
            $columns,
            $pitch,
        ) {
            if ($entry['row'] === null) {
                return RoundedRectangle(cornerRadius: 12)
                    ->fill(Color::primary->opacity(0.1))
                    ->frame(maxWidth: INF, height: BrowserState::FAVORITE_TILE)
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
            $hover = !$scrollable && $this->hoveredFavorite === $id;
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
                ->frame(maxWidth: INF, height: BrowserState::FAVORITE_TILE)
                ->background($active ? $selected : ($hover ? $hoverFill : $fill))
                ->cornerRadius(12)
                ->opacity($isDragging ? 0.3 : 1)
                ->overlay(
                    RoundedRectangle(cornerRadius: 12)
                        ->stroke($active ? $edge : Color::clear, lineWidth: 2)
                        ->allowsHitTesting(false),
                )
                ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
                ->animation($favSpring, value: $favOrderKey)
                ->accessibilityLabel(Text(verbatim: $title))
                ->help(Text(verbatim: $title))
                ->contextMenu(...$savedMenu($row));
            $tile = BrowserSidebarDrag::favorite($tile, $this, $id, $touch, $columns, $pitch, $order);
            if ($scrollable) {
                return new \AgcBrowser\BrowserFavoriteTile(
                    static fn(bool $inside) => $inside && !$active ? $tile->background($hoverFill) : $tile,
                )->id('fav-tile-' . $id);
            }
            $tile->id('fav-tile-' . $id)->onHover(function (bool $inside) use ($id) {
                if ($inside) {
                    $this->hoveredFavorite = $id;
                } elseif ($this->hoveredFavorite === $id) {
                    $this->hoveredFavorite = null;
                }
            });
            return $tile;
        }),
    );
    if ($scrollable) {
        $rows = array_chunk($displayItems, $columns);
        return ScrollView()(LazyVStack(spacing: BrowserState::FAVORITE_GAP)(
            Each($rows, id: static fn(array $row) => $row[0]['id'])(
                static fn(array $row) => $grid($row)->frame(maxWidth: INF, height: BrowserState::FAVORITE_TILE),
            ),
        ))
            ->onScrollGeometryChange(
                for: static fn($geometry) => $geometry->contentOffset[1],
                action: function ($old, $offset): void {
                    $this->favoriteOffset = $offset;
                },
            )
            ->frame(height: $maxHeight)
            ->id('fav-grid-scroll');
    }
    $this->favoriteOffset = 0.0;
    return $grid($displayItems)
        ->frame(height: $height)
        ->id('fav-grid')
        ->transition(\MyPHP\UI\Declarative\AnyTransition::opacity())
        ->animation($favSpring, value: $favOrderKey);
};
