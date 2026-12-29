<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Closure;
use Color;
use Edge;
use Font;
use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;
use TextFieldStyle;
use VerticalAlignment;
use Weight;

/**
 * What the Library shows: a column of page tabs on the left and the selected page beside it.
 *
 * Follows Nook v1.7.0 (d4cc502) SidebarMenu.swift, SidebarMenuTab.swift and SidebarMenuSearchField.swift, and holds
 * the pieces its pages share. Values from NookDesign used here: a control fill of primary at 4.5% (8% while
 * pressed), a hairline of primary at 8%, the control background colour for a selected item, 0.12 s ease-out for
 * hover going away (hover coming on is immediate) and 0.22 s for a change of selection.
 */
final class BrowserSidebarMenu
{
    private const RAIL = 110.0, TAB = 80.0, GAP = 20.0;

    /** The tab rail has a fixed width; the page gets the remaining width and the full height. */
    public static function body(BrowserState $s, float $width): View
    {
        return HStack(alignment: VerticalAlignment::center, spacing: 0)(
            self::tabs($s),
            VStack(spacing: 0)(match ($s->libraryTab) {
                'history' => BrowserSidebarMenuHistoryTab::body($s),
                'downloads' => BrowserSidebarMenuDownloadsTab::body($s),
                'spaces' => BrowserSidebarMenuSpacesTab::body(
                    $s,
                    $width - self::RAIL,
                    onOpenSpace: fn(string $id) => self::openSpace($s, $id),
                    onNewSpace: fn() => self::newSpace($s),
                ),
                default => BrowserSidebarMenuArchiveTab::body($s, onRestore: fn() => $s->closeLibrary()),
            })->frame(maxWidth: INF, maxHeight: INF),
        )->frame(maxWidth: INF);
    }

    private static function openSpace(BrowserState $s, string $id): void
    {
        $s->closeLibrary();
        $s->switchSpace($id);
    }

    private static function newSpace(BrowserState $s): void
    {
        $s->closeLibrary();
        App::go(fn() => $s->createSpace(null));
    }

    /**
     * The tab column: 110 points wide with the control fill as background, the tabs centred vertically and 20 points
     * apart, the Back button in the bottom left corner. Its empty parts move the window, and a double click there
     * zooms it: in Nook a press that no control takes reaches the window background (backgroundDraggable), and with
     * the Library out the sidebar's own title band no longer takes presses.
     */
    private static function tabs(BrowserState $s): View
    {
        $pages = $s->libraryTabs();
        $buttons = VStack(spacing: self::GAP)(
            self::tab($s, 'history', 'clock', 'clock.fill', 'History'),
            in_array('archive', $pages, true)
                ? self::tab($s, 'archive', 'archivebox', 'archivebox.fill', 'Archive')
                : null,
            in_array('spaces', $pages, true)
                ? self::tab($s, 'spaces', 'square.on.square', 'square.fill.on.square.fill', 'Spaces')
                : null,
            self::tab($s, 'downloads', 'arrow.down.circle', 'arrow.down.circle.fill', 'Downloads'),
        );
        // Let the categories scroll before they push Back out of the rail.
        $ideal = (count($pages) * self::TAB) + ((count($pages) - 1) * self::GAP);
        return VStack(spacing: 0)(
            ViewThatFits(in: \Axis::vertical)(
                VStack(spacing: 0)(Spacer(), $buttons, Spacer())->frame(idealHeight: $ideal),
                ScrollView()($buttons),
            )->frame(maxHeight: INF),
            HStack(spacing: 0)(
                self::iconButton($s, 'library-back', 'Back', 'arrow.backward', fn() => $s->closeLibrary())
                    ->controlSize(\ControlSize::regular),
                Spacer(),
            )
                ->padding(Edge::leading, 8)
                ->padding(Edge::bottom, 8),
        )
            ->padding(8)
            ->frame(width: self::RAIL)
            ->frame(maxHeight: INF)
            ->background(Color::primary->opacity(0.045))
            ->gesture(WindowDragGesture())
            ->id('library-tabs');
    }

    /**
     * SidebarMenuTab. A button 80 points high and as wide as the column: a 20-point semibold symbol above a
     * 12-point medium title. The selected tab uses the filled symbol in green and the selection background; the
     * hover fill is for the other tabs only.
     */
    private static function tab(BrowserState $s, string $key, string $image, string $activeImage, string $title): View
    {
        $isActive = $s->libraryTab === $key;
        $id = 'library-tab-' . $key;
        return Button(
            action: function () use ($s, $key, $isActive): void {
                if (!$isActive) {
                    $s->selectLibraryTab($key);
                }
            },
            label: VStack(spacing: 8)(
                Image(systemName: $isActive ? $activeImage : $image)
                    ->font(Font::system(20, Weight::semibold))
                    ->foregroundStyle($isActive ? Color::green : Color::primary),
                Text($title)->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary),
            )
                ->frame(height: self::TAB)
                ->frame(maxWidth: INF)
                ->background(self::hoverFill(!$isActive && $s->libraryHover === $id, 16))
                ->background(self::rowSelection($isActive, 16)),
        )
            ->buttonStyle(ButtonStyle::plain)
            ->onHover(self::hovers($s, $id))
            ->accessibilityLabel($title)
            ->id($id);
    }

    /** SidebarMenuSearchField. 36 points high with 8-point corners and the control fill. A click anywhere inside focuses the text field. The clear button shows while there is text. */
    public static function searchField(BrowserState $s, string $prompt): View
    {
        return HStack(spacing: 6)(
            Image(systemName: 'magnifyingglass')
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::secondary),
            TextField($prompt, text: $s->libraryQuery, prompt: $prompt)
                ->labelsHidden()
                ->textFieldStyle(TextFieldStyle::plain)
                ->font(Font::system(12, Weight::medium))
                ->foregroundStyle(Color::primary)
                ->focused($s->libraryQueryFocused)
                ->id('library-search'),
            $s->libraryQuery !== ''
                ? Button(
                    action: fn() => $s->libraryQuery = '',
                    label: Image(systemName: 'xmark.circle.fill')
                        ->font(Font::system(12, Weight::medium))
                        ->foregroundStyle(Color::secondary),
                )
                    ->buttonStyle(ButtonStyle::plain)
                    ->accessibilityLabel('Clear')
                    ->id('library-search-clear')
                : null,
        )
            ->padding(Edge::horizontal, 12)
            ->frame(height: 36)
            ->frame(maxWidth: INF)
            ->background(Color::primary->opacity(0.045))
            ->cornerRadius(8)
            ->onTapGesture(fn() => $s->libraryQueryFocused = true);
    }

    /**
     * NookIconButtonStyle. A $size-point square button around a symbol. The background is clear at rest, the control
     * fill on hover and the stronger fill while pressed, when the button also scales to 95%. $symbol replaces the
     * default image where a page needs its own font or colour.
     */
    public static function iconButton(
        BrowserState $s,
        string $id,
        string $title,
        string $systemImage,
        Closure $action,
        float $size = 28.0,
        float $radius = 8.0,
        ?View $symbol = null,
    ): View {
        $hovered = $s->libraryHover === $id;
        return Button(action: $action, label: ($symbol ?? Image(systemName: $systemImage)->foregroundStyle(
            Color::primary,
        ))->frame(width: $size, height: $size))
            ->buttonStyle(static fn(\ButtonStyleConfiguration $c): View => $c
                ->label
                ->background(self::hoverFill($hovered, $radius, $c->isPressed ? 0.08 : 0.045))
                ->scaleEffect($c->isPressed ? 0.95 : 1.0)
                ->animation(Animation::easeOut(0.12), value: $c->isPressed))
            ->onHover(self::hovers($s, $id))
            ->help($title)
            ->accessibilityLabel($title)
            ->id($id);
    }

    /** Hover background for rows and buttons (NookDesign.Motion.hover): it appears without animation and fades out in 0.12 s. */
    public static function hoverFill(bool $hovered, float $radius, float $opacity = 0.045): View
    {
        return self::fill($hovered, $radius, $hovered ? null : Animation::easeOut(0.12), $opacity);
    }

    /** A rounded rectangle in the control fill whose opacity follows $shown, animated by $animation; null switches it without animation. */
    public static function fill(bool $shown, float $radius, ?Animation $animation, float $opacity = 0.045): View
    {
        return RoundedRectangle(cornerRadius: $radius)
            ->fill(Color::primary->opacity($opacity))
            ->opacity($shown ? 1.0 : 0.0)
            ->animation($animation, value: $shown);
    }

    /**
     * Prepares rows for a page's LazyVStack: 8 points of horizontal padding on each row and a spacer after the last.
     * Nook pads the stack itself; MyPHP's LazyVStack is the scrolling list and does not take padding, so the rows carry it.
     * @param list<View> $rows
     * @return list<View>
     */
    public static function inset(array $rows): array
    {
        $rows = array_map(static fn(View $row): View => $row->padding(Edge::horizontal, 8), $rows);
        $rows[] = Color(Color::clear)->frame(height: 6)->id('library-list-end');
        return $rows;
    }

    /** Section heading of the History and Archive lists: 11-point semibold, secondary colour, aligned with the row content. */
    public static function sectionTitle(string $title): View
    {
        return Text(verbatim: $title)
            ->font(Font::system(11, Weight::semibold))
            ->foregroundStyle(Color::secondary)
            ->frame(maxWidth: INF, alignment: Alignment::leading)
            ->padding(Edge::horizontal, 8)
            ->padding(Edge::top, 8)
            ->padding(Edge::bottom, 4);
    }

    /** HistoryFavicon. A 16-point favicon, or the globe symbol when $icon is null. */
    public static function favicon(mixed $icon): View
    {
        return ($icon !== null
            ? Image($icon)->resizable()->scaledToFit()
            : Image(systemName: 'globe')->foregroundStyle(Color::secondary))
            ->frame(width: 16, height: 16);
    }

    /** nookRowSelection. Background of the selected item of a group: the control background colour with a 1-point hairline border, cross-faded in 0.22 s. */
    public static function rowSelection(bool $isSelected, float $radius = 8.0): View
    {
        return RoundedRectangle(cornerRadius: $radius)
            ->fill(Color::background)
            ->overlay(RoundedRectangle(cornerRadius: $radius)->stroke(Color::primary->opacity(0.08), lineWidth: 1))
            ->opacity($isSelected ? 1.0 : 0.0)
            ->animation(Animation::spring(duration: 0.22), value: $isSelected);
    }

    /** Short time of day in the region's 12- or 24-hour format and the language's way of writing it, for example 3:45 PM, 15:45 or 下午3:45. */
    public static function time(int $at): string
    {
        return \MyPHP\I18n::formatDate(
            App::locale(),
            new \DateTimeImmutable()->setTimestamp($at),
            new \MyPHP\DateOptions(skeleton: 'jmm', hourCycle: App::region()->hourCycle === 24 ? 24 : 12),
        );
    }

    /** Returns an onHover() callback that records $id in $s->libraryHover on entry and clears it on exit, unless another element has taken over meanwhile. */
    public static function hovers(BrowserState $s, string $id): Closure
    {
        return static function (bool $inside) use ($s, $id): void {
            if ($inside) {
                $s->libraryHover = $id;
            } elseif ($s->libraryHover === $id) {
                $s->libraryHover = '';
            }
        };
    }
}
