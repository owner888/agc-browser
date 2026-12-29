<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use Color;
use Edge;
use Font;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use MyPHP\UI\DrawnMenu;
use Weight;

/**
 * The sidebar's + and Arc's create menu above it: a popover pointing at the button, which shows × while it is open; New Space,
 * New Folder; New Easel, New Boost; New Split, New Tab, each with its icon and, where it has one, the shortcut that does the
 * same (Arc's: ⌃⇧E, ⌃⇧=, ⌘T). New Space asks which profile, in a menu, when there are profiles besides the default.
 */
final class BrowserCreateMenu
{
    /** NookDesign.SidebarChrome.button and .icon; the rows as measured on Arc's: 40 pt high, a 22 pt icon, 15 pt titles. */
    private const BUTTON = 30.0, ICON = 15.0, ROW = 40.0, ROW_ICON = 22.0, WIDTH = 230.0;

    public static function button(BrowserState $s): View
    {
        $open = $s->createMenuVisible;
        $button = BrowserSidebarMenu::iconButton(
            $s,
            'sidebar-create',
            'Actions',
            $open ? 'xmark' : 'plus',
            fn() => $s->createMenuVisible = !$s->createMenuVisible,
            \MyPHP\Device::isTouch() ? 44.0 : self::BUTTON,
            8.0,
            Image(systemName: $open ? 'xmark' : 'plus')
                ->font(Font::system(self::ICON))
                ->foregroundStyle(Color::primary),
        )
            ->popover(isPresented: $s->createMenuVisible, content: fn() => self::menu($s), arrowEdge: Edge::top);
        if ($s->webKitDisplaySite !== null) {
            $button->onChange(of: $s->webKitDisplayVisible, action: static function () use ($s): void {
                if (!$s->webKitDisplayVisible) {
                    $s->webKitDisplaySite = null;
                }
            });
        }
        if ($s->canStartPrivateBrowsing()) {
            $button->sheet(isPresented: $s->overviewVisible, content: fn() => BrowserTabOverview::view($s));
            $button->sheet(isPresented: $s->readerVisible, content: fn() => BrowserReader::view($s))
                ->onChange(of: $s->readerVisible, action: static function () use ($s): void {
                    if (!$s->readerVisible && $s->readerText !== []) {
                        $s->closeReader();
                    }
                });
            $button->sheet(isPresented: $s->websiteData->visible, content: fn() => BrowserWebsiteDataSheet::view($s))
                ->onChange(of: $s->websiteData->visible, action: function () use ($s): void {
                    if (!$s->websiteData->visible) {
                        $s->websiteData->dismiss();
                    }
                });
            $button->sheet(isPresented: $s->webKitMediaVisible, content: fn() => BrowserMediaPermissions::view($s));
        }
        if ($s->webKitDisplayVisible && ($site = $s->webKitDisplaySite) !== null) {
            $action = fn(string $title, string $mode) => Button(
                $title,
                action: fn() => $s->setWebKitSiteDisplay($site, $mode),
            );
            return $button->confirmationDialog(
                $site['host'] . ' · '
                    . String(localized: match ($site['mode']) {
                        'desktop' => 'Request Desktop Site',
                        'mobile' => 'Request Mobile Site',
                        default => 'System Default',
                    }),
                isPresented: $s->webKitDisplayVisible,
                actions: [
                    $action('System Default', 'default'),
                    $action('Request Desktop Site', 'desktop'),
                    $action('Request Mobile Site', 'mobile'),
                    ...(
                        ($site['popup'] ?? 0) > 0
                            ? [Button('Allow One Same-Site Pop-Up (20s)', action: fn() => $s->allowWebKitPopup($site))]
                            : []
                    ),
                    Button('Cancel', role: \ButtonRole::cancel),
                ],
            );
        }
        if ($s->confirmKeepWebKit) {
            return $button->alert(
                'Keep website data',
                isPresented: $s->confirmKeepWebKit,
                actions: [
                    Button('Cancel', role: \ButtonRole::cancel),
                    Button('Save', action: fn() => $s->clearWebKitData(enable: true)),
                ],
                message: String(
                    localized: 'All regular tabs will close. From now on, cookies and website data can stay on this iPad after you quit. Clear Site Data turns this off.',
                ),
            );
        }
        if (!$s->confirmClearWebKit) {
            return $button;
        }
        return $button->alert(
            'Clear Site Data',
            isPresented: $s->confirmClearWebKit,
            actions: [
                Button('Cancel', role: \ButtonRole::cancel),
                Button('Clear', action: fn() => App::go($s->clearWebKitData(...)), role: \ButtonRole::destructive),
            ],
            message: String(
                localized: 'All regular tabs will close. Cookies and website data will be removed. You’ll need to sign in again.',
            ),
        );
    }

    private static function separator(): View
    {
        // Keep the touch group's breathing room outside the painted rule.
        $rule = Divider();
        return (\MyPHP\Device::isTouch() ? VStack(spacing: 0)($rule) : $rule)
            ->padding(Edge::vertical, 6)
            ->padding(Edge::horizontal, 10);
    }

    private static function menu(BrowserState $s): View
    {
        $shortcut = fn(string $action): string => DrawnMenu::shortcutText(str_replace(
            'CmdOrCtrl',
            PHP_OS_FAMILY === 'Darwin' ? 'Super' : 'Ctrl',
            $s->shortcutFor($action),
        ));
        $profiles = $s->namedProfiles();
        // A touch popover adds a panel inset outside its content. The Mac
        // popover is a separate 230 x 280 pt window with no such inset.
        $inset = \MyPHP\Device::isTouch() ? App::theme()->space(1) : 0.0;
        return VStack(spacing: 0)(
            $profiles === []
                ? self::row($s, 'new-space', 'New Space', 'plus.square.on.square', '', fn() => App::go(
                    fn() => $s->createSpace(null),
                ))
                : Menu('New Space', label: self::rowLabel($s, 'new-space', 'New Space', 'plus.square.on.square', ''))(
                    Button('Use Default Profile', action: fn() => self::run($s, fn() => App::go(
                        fn() => $s->createSpace(null),
                    ))),
                    ...array_map(fn($profile) => Button(
                        String(localized: 'Use {name}', name: $profile->name),
                        action: fn() => self::run($s, fn() => App::go(fn() => $s->createSpace($profile->storeId))),
                    ), $profiles),
                ),
            self::row($s, 'new-folder', 'New Folder', 'folder', '', fn() => $s->createFolder()),
            self::separator(),
            self::row($s, 'new-easel', 'New Easel', 'scribble', $shortcut('new_easel'), fn() => $s->createEasel()),
            self::row(
                $s,
                'new-boost',
                'New Boost',
                'wand.and.stars',
                '',
                fn() => $s->openBoostEditor(),
                $s->currentHost() === '',
            ),
            self::separator(),
            self::row(
                $s,
                'new-split',
                'New Split',
                'rectangle.split.2x1',
                $shortcut('split_add'),
                fn() => $s->openNewTabInSplit(),
                $s->tabs->selection === '' || $s->isSplit() || !$s->canOpenTab(),
            ),
            self::row(
                $s,
                'new-tab',
                'New Tab',
                'plus.square',
                $shortcut('new_tab'),
                fn() => $s->requestNewTab(),
                !$s->canOpenTab(),
            ),
        )
            ->padding(Edge::horizontal, 8 - $inset)
            ->padding(Edge::vertical, $inset > 0 ? 7 - $inset : 8)
            ->frame(width: self::WIDTH - (2 * $inset))
            ->id('create-menu');
    }

    /** Page and window commands that desktop exposes outside its + popover. */
    public static function more(BrowserState $s): View
    {
        return BrowserSidebarMenu::iconButton(
            $s,
            'sidebar-more',
            'More',
            'ellipsis.circle',
            fn() => $s->moreMenuVisible = !$s->moreMenuVisible,
            36,
            symbol: Image(systemName: 'ellipsis.circle')->font(Font::system(14))->foregroundStyle(Color::secondary),
        )->popover(isPresented: $s->moreMenuVisible, content: fn() => self::tools($s), arrowEdge: Edge::bottom);
    }

    private static function tools(BrowserState $s): View
    {
        $site = $s->webKitSiteDisplay();
        $restore = new \Binding(fn() => $s->restoreSession, fn(bool $on) => $s->setRestoreSession($on));
        $keep = BrowserSettingsPages::websiteRetention($s);
        return VStack(spacing: 0)(
            $s->canStartPrivateBrowsing()
                ? self::row($s, 'private', 'Private Browsing', 'eye.slash', '', fn() => $s->startPrivateBrowsing())
                : null,
            $s->profiles->webKitWorkspace && $s->canStartPrivateBrowsing() && App::isIOS()
                ? self::row(
                    $s,
                    'new-window',
                    'New Temporary Window',
                    'macwindow.badge.plus',
                    '⌘N',
                    fn() => $s->openPadWindow(),
                )
                : null,
            $site && App::isIOS() && $s->canMovePadTab()
                ? self::row(
                    $s,
                    'move-window',
                    'Move Tab to Temporary Window',
                    'rectangle.portrait.and.arrow.right',
                    '',
                    fn() => $s->requestPadMove($site['tab']),
                )
                : null,
            $s->profiles->webKitWorkspace && $s->canStartPrivateBrowsing()
                ? self::row($s, 'settings', 'Settings', 'gearshape', '⌘,', $s->presentSettings(...))
                : null,
            $s->canRestorePadTabs()
                ? Toggle('Restore tabs on startup', isOn: $restore)
                    ->accessibilityLabel('Restore tabs on startup')
                    ->frame(height: self::ROW)
                    ->padding(Edge::horizontal, 10)
                : null,
            $s->profiles->webKitWorkspace && $s->canStartPrivateBrowsing()
                ? Toggle('Keep website data', isOn: $keep)
                    ->accessibilityLabel('Keep website data')
                    ->frame(height: self::ROW)
                    ->padding(Edge::horizontal, 10)
                : null,
            $s->profiles->webKitWorkspace && $s->visibleTabs()
                ? self::row($s, 'overview', 'Switch Tab', 'square.on.square', '', fn() => App::go(
                    $s->showTabOverview(...),
                ))
                : null,
            $s->profiles->webKitWorkspace && count($s->tabs->items) > 1
                ? self::row($s, 'idle-tabs', 'Unload Inactive Tabs', 'moon.zzz', '', fn() => $s->unloadInactiveTabs())
                : null,
            $site !== null && $s->canTranslateWebKitSite($site)
                ? self::row($s, 'translation', 'Translate Page', 'translate', '', fn() => App::go(
                    fn() => $s->translateWebKitSite($site),
                ))
                : null,
            $site !== null && $s->webKitShareURL() !== null && !$s->isCurrentPagePdf()
                ? self::row($s, 'reader', 'Reading', 'text.book.closed', '', fn() => App::go(
                    fn() => $s->openReader($site),
                ))
                : null,
            $site !== null && $s->webKitShareURL() !== null
                ? self::row($s, 'print', 'Print…', 'printer', '', fn() => $s->printWebKitSite($site))
                : null,
            $site !== null && $s->isCurrentPagePdf() && $s->webKitShareURL() !== null
                ? self::row($s, 'save-pdf', 'Save PDF', 'arrow.down.doc', '', fn() => $s->saveWebKitPDF($site))
                : null,
            $site !== null && $s->webKitShareURL() !== null
                ? self::row($s, 'share', 'Share', 'square.and.arrow.up', '', fn() => $s->shareWebKitSite($site))
                : null,
            $site === null
                ? null
                : self::row($s, 'site-view', 'Site Settings', 'display', '', fn() => $s->openWebKitSiteSettings($site)),
            $s->canStartPrivateBrowsing() && $s->canRestorePadTabs() && App::isIOS()
                ? self::row($s, 'autofill', 'Password AutoFill…', 'key', '', $s->openAutoFillSettings(...))
                : null,
            $s->canStartPrivateBrowsing()
                ? self::row($s, 'media', 'Site Permissions…', 'hand.raised', '', $s->showWebKitMedia(...))
                : null,
            $s->canStartPrivateBrowsing()
                ? self::row(
                    $s,
                    'website-data',
                    'Website Data',
                    'externaldrive',
                    '',
                    fn() => App::go(fn() => $s->websiteData->open($s)),
                    $s->tabs->selection === '',
                )
                : null,
            $s->canStartPrivateBrowsing()
                ? self::row($s, 'clear-sites', 'Clear Site Data…', 'trash', '', fn() => $s->confirmClearWebKit = true)
                : null,
        )
            ->padding(8)
            ->frame(width: 284)
            ->id('browser-tools');
    }

    /** The popover closes, then the row's action runs, on the next turn as a menu's does. */
    private static function run(BrowserState $s, Closure $action): void
    {
        $s->createMenuVisible = $s->moreMenuVisible = false;
        $s->libraryHover = '';
        App::later($action);
    }

    private static function row(
        BrowserState $s,
        string $id,
        string $title,
        string $symbol,
        string $shortcut,
        Closure $action,
        bool $disabled = false,
    ): View {
        return Button(
            action: fn() => $disabled ? null : self::run($s, $action),
            label: self::rowLabel($s, $id, $title, $symbol, $shortcut, $disabled),
        )
            ->buttonStyle(\ButtonStyle::plain)
            ->disabled($disabled)
            ->accessibilityLabel($title)
            ->id('create-' . $id);
    }

    private static function rowLabel(
        BrowserState $s,
        string $id,
        string $title,
        string $symbol,
        string $shortcut,
        bool $disabled = false,
    ): View {
        $hovered = !$disabled && $s->libraryHover === 'create-' . $id;
        return HStack(spacing: 12)(
            Image(systemName: $symbol)
                ->font(Font::system(17))
                ->foregroundStyle(Color::primary)
                ->frame(width: self::ROW_ICON, height: self::ROW_ICON),
            Text($title)->font(Font::system(15, Weight::semibold))->foregroundStyle(Color::primary),
            Spacer(minLength: 8),
            $shortcut === ''
                ? null
                : Text(verbatim: $shortcut)->font(Font::system(13))->foregroundStyle(Color::secondary),
        )
            ->padding(Edge::horizontal, 10)
            ->frame(maxWidth: INF, height: self::ROW)
            ->background($hovered ? Color::accentColor->opacity(0.55) : Color::clear)
            ->cornerRadius(8)
            ->opacity($disabled ? 0.4 : 1)
            ->onHover(BrowserSidebarMenu::hovers($s, 'create-' . $id));
    }
}
