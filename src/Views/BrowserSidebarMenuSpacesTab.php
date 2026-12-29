<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use Axis;
use Closure;
use Color;
use ColorScheme;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\App;
use MyPHP\UI\Animation;
use MyPHP\UI\Declarative\View;
use ScrollIndicatorVisibility;
use VerticalAlignment;
use Weight;

/**
 * Spaces page of the Library. One column per Space, drawn in that Space's theme, listing its profile and the top
 * level of its pinned and open tabs, with a button for the theme editor. Clicking a column switches to the Space.
 *
 * Follows Nook v1.7.0 (d4cc502) SidebarMenuSpacesTab.swift.
 */
final class BrowserSidebarMenuSpacesTab
{
    private const COLUMN_WIDTH = 300.0, ADD_SIZE = 32.0;

    /** A horizontal scroller of columns up to 300 points wide, each as tall as the page, 12 points apart, followed by a 32-point round button that creates a Space. */
    public static function body(BrowserState $s, float $available, Closure $onOpenSpace, Closure $onNewSpace): View
    {
        return ScrollView(Axis::horizontal)(
            HStack(alignment: VerticalAlignment::center, spacing: 12)(
                Each(self::spaces($s), id: 'id')(fn(array $space) => self::column(
                    $s,
                    $space,
                    fn() => App::later(fn() => $onOpenSpace($space['id'])),
                )
                    ->frame(width: min(self::COLUMN_WIDTH, max(1, $available - 24)))
                    ->frame(maxHeight: INF)),
                Button(
                    action: fn() => App::later($onNewSpace),
                    label: Image(systemName: 'plus')
                        ->font(Font::system(14, Weight::semibold))
                        ->foregroundStyle(Color::white)
                        ->frame(width: self::ADD_SIZE, height: self::ADD_SIZE)
                        ->background(Color::black)
                        ->clipShape(Circle()),
                )
                    ->buttonStyle(static fn(\ButtonStyleConfiguration $c): View => $c->label->scaleEffect(
                        $c->isPressed ? 0.96 : 1.0,
                    )->animation(Animation::easeOut(0.12), value: $c->isPressed))
                    ->onHover(BrowserSidebarMenu::hovers($s, 'library-new-space'))
                    ->help('New Space')
                    ->accessibilityLabel('New Space')
                    ->id('library-new-space'),
            )->padding(12),
        )
            ->scrollIndicators(ScrollIndicatorVisibility::hidden, Axis::horizontal);
    }

    /**
     * The data for the columns, one entry per Space in dock order. 'accent', 'scheme' and 'background' come from the
     * Space's theme (the unsaved draft for the selected Space while its editor previews one). 'pinned' and 'open'
     * are the depth-0 rows of the sidebar's two sections in sidebar order; a folder is listed as one row.
     * @return list<array{id: string, name: string, icon: string, accent: mixed, profile: string, current: bool, scheme: ColorScheme, background: View, pinned: list<array>, open: list<array>}>
     */
    public static function spaces(BrowserState $s): array
    {
        $spaces = [];
        foreach ($s->spaces->items as $space) {
            $id = $space->spaceId;
            $current = $id === $s->spaces->selection;
            $theme = $current ? $s->activeTheme() : $space->theme();
            $dark = $theme !== null ? $theme->effectiveDark(App::theme()->dark) : App::theme()->dark;
            $saved = static fn(array $entry): array => (
                BrowserSavedItems::isFolder($entry['row']->kind)
                    ? [
                        'id' => $entry['row']->savedId,
                        'title' => $entry['row']->title,
                        'icon' => null,
                        'folder' => true,
                    ]
                    : [
                        'id' => $entry['row']->savedId,
                        'title' => $s->savedDisplayTitle($entry['row']->savedId),
                        'icon' => $s->savedDisplayIcon($entry['row']->savedId),
                        'folder' => false,
                    ]
            );
            $pinned = [];
            foreach ($s->saved->pinnedOutline($id) as $entry) {
                if ($entry['depth'] === 0) {
                    $pinned[] = $saved($entry);
                }
            }
            $open = [];
            foreach ($s->ordinaryOutline($id) as $item) {
                if ($item['depth'] !== 0) {
                    continue;
                }
                $open[] = $item['type'] === 'saved'
                    ? $saved($item['entry'])
                    : [
                        'id' => $item['tab']['id'],
                        'title' => $s->tabLabel($item['tab']),
                        'icon' => $item['tab']['favicon'],
                        'folder' => false,
                    ];
            }
            $spaces[] = [
                'id' => $id,
                'name' => $space->name,
                'icon' => $space->icon,
                'accent' => $theme !== null ? Color::rgb($theme->accent()) : Color::accentColor,
                'profile' => $s->profiles->name($space->profileId),
                'current' => $current,
                'scheme' => $dark ? ColorScheme::dark : ColorScheme::light,
                'background' => BrowserSpaceChrome::background(
                    $theme,
                    $theme?->accent() ?? App::theme()->accent,
                    $dark,
                ),
                'pinned' => $pinned,
                'open' => $open,
            ];
        }
        return $spaces;
    }

    /**
     * SpaceColumn. Header, then the pinned rows and the open rows with a hairline between the two groups, and two
     * decorative glyphs at the bottom. The background is the Space's chrome under 12% black, which keeps differently
     * themed columns visually together. The selected Space gets a 1.5-point white border at 35%. Hover scales it to 100.5%.
     * @param array{id: string, name: string, icon: string, accent: mixed, profile: string, current: bool, scheme: ColorScheme, background: View, pinned: list<array>, open: list<array>} $space one of spaces()
     */
    private static function column(BrowserState $s, array $space, Closure $onOpen): View
    {
        $id = 'library-space-' . $space['id'];
        $isHovering = $s->libraryHover === $id || $s->libraryHover === $id . '-theme';
        $column = VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            self::header($s, $space, $id)->padding(Edge::bottom, 8),
            ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                Each($space['pinned'], id: 'id')(fn(array $item) => self::row($item)),
                $space['pinned'] !== [] && $space['open'] !== []
                    ? Rectangle()
                        ->fill(Color::primary->opacity(0.08))
                        ->frame(height: 1)
                        ->frame(maxWidth: INF)
                        ->padding(Edge::vertical, 6)
                    : null,
                Each($space['open'], id: 'id')(fn(array $item) => self::row($item)),
            )->frame(maxWidth: INF, alignment: Alignment::leading))
                ->scrollIndicators(ScrollIndicatorVisibility::hidden),
            Spacer(minLength: 0),
            HStack(spacing: 0)(
                Image(systemName: 'arrow.up.and.down.and.arrow.left.and.right'),
                Spacer(),
                Image(systemName: 'ellipsis'),
            )
                ->font(Font::system(13, Weight::medium))
                ->foregroundStyle(Color::secondary)
                ->padding(Edge::horizontal, 4)
                ->accessibilityHidden(true),
        )
            ->padding(12)
            ->frame(maxHeight: INF, alignment: Alignment::top)
            ->background(ZStack()($space['background'], Color(Color::black->opacity(0.12)))->clipShape(RoundedRectangle(
                cornerRadius: 12,
            )))
            ->overlay(
                RoundedRectangle(cornerRadius: 12)
                    ->stroke($space['current'] ? Color::white->opacity(0.35) : Color::clear, lineWidth: 1.5)
                    ->allowsHitTesting(false),
            )
            ->scaleEffect($isHovering ? 1.005 : 1.0)
            ->animation($isHovering ? null : Animation::easeOut(0.12), value: $isHovering)
            ->onTapGesture($onOpen)
            ->onHover(BrowserSidebarMenu::hovers($s, $id))
            ->accessibilityLabel(Text(verbatim: $space['name']))
            ->id($id);
        // A preview column is not a second scene owner.
        $dark = $space['scheme'] === ColorScheme::dark;
        return $dark === App::theme()->dark ? $column : $column->foregroundStyle($dark ? Color::white : Color::black);
    }

    /**
     * Column header: an 8-point dot in the accent colour, the Space's name, its profile, and the brush button.
     * Not in Nook: a Space with a custom icon shows that icon instead of the dot, as AGC Browser's sidebar and dock do.
     */
    private static function header(BrowserState $s, array $space, string $id): View
    {
        return HStack(spacing: 6)(
            $space['icon'] === 'circle.fill'
                ? Circle()->fill($space['accent'])->frame(width: 8, height: 8)
                : Image(systemName: $space['icon'])
                    ->font(Font::system(11, Weight::medium))
                    ->foregroundStyle($space['accent'])
                    ->frame(width: 14, height: 14),
            Text(verbatim: $space['name'])->font(Font::system(15, Weight::semibold))->lineLimit(1),
            Spacer(minLength: 0),
            HStack(spacing: 4)(Image(systemName: 'person.crop.circle'), Text(verbatim: $space['profile'])->lineLimit(1))
                ->font(Font::system(11, Weight::medium))
                ->foregroundStyle(Color::secondary),
            BrowserSidebarMenu::iconButton(
                $s,
                $id . '-theme',
                'Edit Theme Color…',
                'paintbrush.pointed',
                fn() => App::later(fn() => $s->editLibrarySpaceTheme($space['id'])),
                size: 20.0,
                symbol: Image(systemName: 'paintbrush.pointed')->foregroundStyle(Color::secondary),
            ),
        );
    }

    /** One 32-point row: a folder symbol or a 16-point favicon, then the title on a single line, semibold for a folder. */
    private static function row(array $item): View
    {
        return HStack(spacing: 8)(
            $item['folder']
                ? Image(systemName: 'folder.fill')
                    ->font(Font::system(14))
                    ->foregroundStyle(Color::primary)
                    ->frame(width: 16, height: 16)
                : BrowserSidebarMenu::favicon($item['icon'])->cornerRadius(4),
            Text(verbatim: $item['title'])
                ->font(Font::system(13, $item['folder'] ? Weight::semibold : Weight::regular))
                ->lineLimit(1),
        )->frame(height: 32);
    }
}
