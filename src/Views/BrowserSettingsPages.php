<?php

declare(strict_types=1);

namespace AgcBrowser;

use ButtonRole;
use ButtonStyle;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use MyPHP\App;
use MyPHP\UI\Declarative\{Binding, View};
use PickerStyle;
use ToggleStyle;
use Weight;

/** The Settings window's sidebar and pages (Nook's SettingsWindow: SettingsSidebar, SettingsSidebarRow, SettingsDetailPane). */
final class BrowserSettingsPages
{
    /** A tab in the sidebar, as System Settings' rows: its symbol in white on a rounded square of its color, its name; the
     * list draws the choice. */
    public static function row(string $tab): View
    {
        [$name, $icon, $color] = BrowserSettings::TABS[$tab];
        return HStack(spacing: 8)(
            Image(systemName: $icon)
                ->font(Font::system(13))
                ->foregroundStyle(Color::white)
                ->frame(width: 20, height: 20)
                ->background(RoundedRectangle(cornerRadius: 5)->fill($color)),
            Text($name)->lineLimit(1),
            Spacer(minLength: 0),
        )->tag($tab);
    }

    /** The tab's page, as System Settings' panes: a card of the tab's symbol, name and what it is for at the top, then its
     * settings in a grouped Form, the switches System Settings' small ones (Nook's SettingsSwitch). */
    public static function page(string $tab, BrowserState $s): View
    {
        $sections = match ($tab) {
            'general' => self::general($s),
            'appearance' => self::appearance($s),
            'ai' => self::ai($s),
            'privacy' => self::privacy($s),
            'passwords' => BrowserPasswordsSettingsView::sections($s),
            'adBlocker' => self::adBlocker($s),
            'links' => self::links($s),
            'shortcuts' => self::shortcuts($s),
            'extensions' => self::extensions($s),
            'developer' => self::developer($s),
            'tweaks' => self::tweaks($s),
        };
        return Form()(Section()(self::hero($tab, $s)), ...$sections);
    }

    /** System Settings' card atop a pane: the symbol on its color, larger, the name, and a line on what the pane holds. */
    private static function hero(string $tab, BrowserState $s): View
    {
        [$name, $icon, $color, , $about] = BrowserSettings::TABS[$tab];
        return VStack(spacing: 8)(
            Image(systemName: $icon)
                ->font(Font::system(28))
                ->foregroundStyle(Color::white)
                ->frame(width: 48, height: 48)
                ->background(RoundedRectangle(cornerRadius: 11)->fill($color)),
            Text($name)->font(Font::system(20, Weight::bold)),
            ($s->profiles->webKitWorkspace && $tab === 'general'
                ? Text(verbatim: implode(' · ', array_map(static fn($item) => String(
                    localized: $item,
                ), [
                    'Language',
                    'Restore tabs on startup',
                    'Search Engine',
                ])))
                : Text($about))
                ->font(Font::system(13))
                ->foregroundStyle(Color::secondary)
                ->multilineTextAlignment(\TextAlignment::center),
        )
            ->frame(maxWidth: INF)
            ->padding(Edge::vertical, 16);
    }

    /** A setting's switch, as Nook's SettingsSwitch makes the Form's: System Settings' small one. */
    private static function toggle(string $title, Binding $on): View
    {
        return Toggle($title, isOn: $on)->toggleStyle(ToggleStyle::switch)->controlSize(\ControlSize::small);
    }

    /** The same General pane in a sheet when settings are not a separate window. */
    public static function sheet(BrowserState $s): View
    {
        return VStack(spacing: 0)(
            HStack()(
                Text('Settings')->font(Font::headline),
                Spacer(),
                Button('Done', action: fn() => $s->settingsPresented = false)->controlSize(\ControlSize::regular),
            )->padding(Edge::horizontal, 16),
            self::page('general', $s),
        )->frame(maxWidth: INF, maxHeight: INF);
    }

    public static function websiteRetention(BrowserState $s): Binding
    {
        return new Binding($s->keepsWebsiteData(...), static function (bool $on) use ($s): void {
            $s->moreMenuVisible = $s->settingsPresented = false;
            $s->libraryHover = '';
            App::later(static function () use ($s, $on): void {
                if (!$s->canStartPrivateBrowsing() || !$s->profiles->webKitWorkspace) {
                    return;
                }
                if ($on) {
                    $s->confirmKeepWebKit = true;
                } else {
                    $s->confirmClearWebKit = true;
                }
            });
        });
    }

    public static function idleInterval(BrowserState $s): View
    {
        $idleBinding = new Binding(fn() => $s->idleUnloadMinutes, fn(int $v) => $s->setIdleUnloadMinutes($v));
        return Picker('Unload inactive tabs after', selection: $idleBinding)(
            ...array_map(
                static fn(int $mins, string $label) => Text($label)->tag($mins),
                array_keys(BrowserPreferences::IDLE_UNLOAD_OPTIONS),
                BrowserPreferences::IDLE_UNLOAD_OPTIONS,
            ),
        );
    }

    /** @return list<View> */
    private static function general(BrowserState $s): array
    {
        $languageBinding = new Binding(fn() => $s->language, fn(string $v) => $s->setLanguage($v));
        $engineBinding = new Binding(fn() => $s->searchEngine, fn(string $v) => $s->setSearchEngine($v));
        $restoreBinding = new Binding(fn() => $s->restoreSession, fn(bool $v) => $s->setRestoreSession($v));
        $language = Section()(
            // A language is listed by the name it calls itself, whatever language the browser shows.
            Picker('Language', selection: $languageBinding)(
                Text('System Default')->tag(''),
                ...array_map(
                    static fn(string $tag, string $name) => Text(verbatim: $name)->tag($tag),
                    array_keys(BrowserPreferences::languages()),
                    BrowserPreferences::languages(),
                ),
            ),
        );
        $engine = Section()(
            Picker('Search Engine', selection: $engineBinding)(
                ...array_map(
                    static fn(string $id, array $info) => Text($info['label'])->tag($id),
                    array_keys(BrowserPreferences::SEARCH_ENGINES),
                    BrowserPreferences::SEARCH_ENGINES,
                ),
            ),
        );
        $lifecycle = $startup = $archive = [];
        if ($s->profiles->webKitWorkspace) {
            $keep = self::websiteRetention($s);
            $extras = [
                Section('Appearance')(
                    Button('Edit Theme Color…', action: function () use ($s): void {
                        $s->settingsPresented = false;
                        App::later($s->openThemeEditor(...));
                    }),
                ),
                Section('Privacy')(
                    Toggle('Keep website data', isOn: $keep)->accessibilityLabel(
                        'Keep website data',
                    ),
                ),
            ];
        } else {
            $startupBinding = new Binding(fn() => $s->startupLoadMode, fn(string $v) => $s->setStartupLoadMode($v));
            $warnQuitBinding = new Binding(
                fn() => $s->warnBeforeQuitting,
                fn(bool $v) => $s->setWarnBeforeQuitting($v),
            );
            $autoPipBinding = new Binding(fn() => $s->autoPiP, fn(bool $v) => $s->setAutoPiP($v));
            $archiveBinding = new Binding(fn() => $s->autoArchiveHours, fn(int $v) => $s->setAutoArchiveHours($v));
            $lifecycle = [
                // Nook's first group: quitting and updates.
                Section()(
                    self::toggle('Warn before quitting AGC Browser', $warnQuitBinding),
                    Button('Check for Updates…', action: fn() => App::later(fn() => $s->checkForUpdates())),
                    Button('Make AGC Browser Default Browser', action: fn() => App::later(
                        fn() => $s->makeDefaultBrowser(),
                    )),
                ),
                Section()(
                    self::toggle('Auto Picture-in-Picture when leaving playing video', $autoPipBinding),
                ),
            ];
            $startup = [
                // Nook's Settings › General › On Startup, its description under it.
                Picker('On Startup', selection: $startupBinding)(
                    ...array_map(
                        static fn(string $id, array $mode) => Text($mode[0])->tag($id),
                        array_keys(BrowserState::STARTUP_LOAD_MODES),
                        BrowserState::STARTUP_LOAD_MODES,
                    ),
                ),
                Text(BrowserState::STARTUP_LOAD_MODES[$s->startupLoadMode][1])
                    ->font(Font::caption)
                    ->foregroundStyle(Color::secondary),
            ];
            $archive = [
                Section()(
                    Picker('Auto-archive tabs after', selection: $archiveBinding)(
                        ...array_map(
                            static fn(int $hrs, string $label) => Text($label)->tag($hrs),
                            array_keys(BrowserPreferences::AUTO_ARCHIVE_OPTIONS),
                            BrowserPreferences::AUTO_ARCHIVE_OPTIONS,
                        ),
                    ),
                ),
            ];
            $extras = [
                Section('Site Search')(
                    Each($s->siteSearches(), id: 'id')(fn(array $e) => HStack(spacing: 8)(
                        Text(verbatim: $e['keyword'])->font(Font::system(12, Weight::semibold)),
                        Text(verbatim: $e['name'])->font(Font::system(12))->foregroundStyle(Color::secondary),
                        Spacer(),
                        Button(action: fn() => $s->deleteSiteSearch(
                            $e['id'],
                        ), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                    )),
                    HStack(spacing: 6)(
                        TextField('Key', text: $s->newSearchKeyword)->labelsHidden()->frame(width: 56),
                        TextField('Name', text: $s->newSearchName)->labelsHidden()->frame(width: 90),
                        TextField('https://site/search?q={q}', text: $s->newSearchTemplate)
                            ->labelsHidden()
                            ->frame(maxWidth: INF),
                        Button('Add', action: fn() => $s->addSiteSearch(
                            $s->newSearchKeyword,
                            $s->newSearchName,
                            $s->newSearchTemplate,
                        ))->buttonStyle(ButtonStyle::bordered),
                    ),
                ),
                Section()(
                    LabeledContent('Sidebar Width', (int) round($s->sidebarWidth) . ' pt'),
                    Button('Reset Sidebar Width to 260 pt', action: fn() => $s->resetSidebarWidth()),
                ),
            ];
        }
        return [
            $language,
            ...$lifecycle,
            Section()(
                self::toggle('Restore tabs on startup', $restoreBinding)->accessibilityLabel('Restore tabs on startup'),
                $startup,
                self::idleInterval($s),
            ),
            ...$archive,
            $engine,
            ...$extras,
        ];
    }

    /** Arc's Settings › Icon: a row for each, its radio button, the icon at 52pt and its name, Current Icon under the one in use. */
    /** @return list<View> */
    private static function appearance(BrowserState $s): array
    {
        $appIconBinding = new Binding(fn() => $s->appIcon, fn(string $v) => $s->setAppIcon($v));
        return [
            Section('App Icon')(
                Picker('App Icon', selection: $appIconBinding)(
                    Each(array_keys(BrowserAppIcons::CATALOG))(function (string $iconId) use ($s) {
                        $img = BrowserAppIcons::previewImage($iconId);
                        return HStack(spacing: 16)(
                            // The PNG is a macOS app icon: its square is 824 of the 1024 points, so 64pt shows it at Arc's 52.
                            $img !== null
                                ? Image($img)->resizable()->scaledToFit()->frame(width: 64, height: 64)
                                : RoundedRectangle(cornerRadius: 12)
                                    ->fill(Color::primary->opacity(0.1))
                                    ->frame(width: 52, height: 52)
                                    ->padding(6),
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(BrowserAppIcons::CATALOG[$iconId])->font(Font::system(15, Weight::semibold)),
                                $s->appIcon === $iconId
                                    ? Text(verbatim: mb_strtoupper(String(localized: 'Current Icon')))
                                        ->font(Font::system(11, Weight::bold))
                                        ->foregroundStyle(Color::accentColor)
                                    : null,
                            ),
                            Spacer(),
                        )
                            ->padding(Edge::vertical, 4)
                            ->tag($iconId)
                            ->accessibilityLabel(String(
                                localized: 'App Icon: {name}',
                                name: BrowserAppIcons::CATALOG[$iconId],
                            ));
                    }),
                )
                    ->pickerStyle(PickerStyle::radioGroup)
                    ->labelsHidden(),
            ),
        ];
    }

    /** @return list<View> */
    private static function ai(BrowserState $s): array
    {
        $aiOnBinding = new Binding(fn() => $s->aiAssistantEnabled, fn(bool $v) => $s->setAiAssistantEnabled($v));
        $aiProvBinding = new Binding(
            fn() => $s->aiProvider,
            fn(string $v) => $s->setAiConfig(
                $v,
                BrowserAIAssistant::PROVIDERS[$v]['endpoint'] ?? $s->aiEndpoint,
                BrowserAIAssistant::PROVIDERS[$v]['model'] ?? $s->aiModel,
            ),
        );
        return [
            Section()(
                self::toggle('Enable AI Sidebar Assistant (⇧⌘A) & Ask on Page', $aiOnBinding),
                Picker('AI Provider', selection: $aiProvBinding)(
                    ...array_map(
                        static fn(string $k, array $info) => Text($info['label'])->tag($k),
                        array_keys(BrowserAIAssistant::PROVIDERS),
                        BrowserAIAssistant::PROVIDERS,
                    ),
                ),
                HStack(spacing: 6)(
                    TextField('Model', text: $s->aiModel)->labelsHidden()->frame(width: 130),
                    TextField('Endpoint URL', text: $s->aiEndpoint)->labelsHidden()->frame(maxWidth: INF),
                    Button('Save', action: fn() => $s->setAiConfig(
                        $s->aiProvider,
                        $s->aiEndpoint,
                        $s->aiModel,
                    ))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
            Section('External MCP Servers (AI Tools)')(
                Each($s->mcpServers(), id: 'id')(fn(array $srv) => HStack(spacing: 6)(
                    Text(verbatim: $srv['name'])->font(Font::system(12, Weight::medium)),
                    Text(verbatim: $srv['url'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                    Spacer(),
                    Button(action: fn() => $s->deleteMcpServer(
                        $srv['id'],
                    ), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('Name', text: $s->newMcpName)->labelsHidden()->frame(width: 90),
                    TextField('http://127.0.0.1:47823/mcp', text: $s->newMcpUrl)->labelsHidden()->frame(maxWidth: INF),
                    Button('Add MCP', action: fn() => $s->addMcpServer($s->newMcpName, $s->newMcpUrl))->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                ),
            ),
        ];
    }

    /** The data a profile keeps; Privacy Cleanup opens in the browser window, which comes forward. */
    /** @return list<View> */
    private static function privacy(BrowserState $s): array
    {
        return [
            Section('Data')(
                Button('Clear Browsing History…', action: fn() => App::later(fn() => App::go(
                    $s->confirmClearHistory(...),
                ))),
                Button('Clear Tab Archive', action: fn() => $s->clearArchive()),
                Button('Clear Download History', action: fn() => $s->clearDownloadHistory()),
                Button('Privacy Cleanup…', action: fn() => App::later(function () use ($s): void {
                    $s->window?->focus();
                    $s->openPrivacyCleanup();
                })),
            ),
        ];
    }

    /** @return list<View> */
    private static function adBlocker(BrowserState $s): array
    {
        $adBlockBinding = new Binding(fn() => $s->adBlockerEnabled(), fn(bool $v) => $s->setAdBlockerEnabled($v));
        $stripBinding = new Binding(fn() => $s->stripTrackingParams, fn(bool $v) => $s->setStripTrackingParams($v));
        return [
            Section('Ad & Tracker Blocker')(
                self::toggle('Block ads and trackers', $adBlockBinding),
                self::toggle('Strip tracking parameters & skip redirects', $stripBinding),
                HStack(spacing: 8)(
                    Text('{rules} filter rules loaded', rules: (string) $s->filterLists->ruleCount())
                        ->font(Font::caption)
                        ->foregroundStyle(Color::secondary),
                    Spacer(),
                    Button($s->filterLists->updating ? 'Updating…' : 'Update Filter Lists', action: fn() => App::later(
                        fn() => $s->updateFilterLists(),
                    ))->buttonStyle(ButtonStyle::bordered)->disabled($s->filterLists->updating),
                ),
                Each(array_keys(BrowserFilterLists::CATALOG))(function (string $id) use ($s) {
                    $meta = BrowserFilterLists::CATALOG[$id];
                    $b = new Binding(
                        fn() => in_array($id, $s->enabledFilterLists(), true),
                        fn(bool $v) => $s->toggleFilterList($id, $v),
                    );
                    return self::toggle($meta['name'] . ' (' . String(localized: $meta['category']) . ')', $b);
                }),
                Each($s->adBlockerAllowlist())(fn(string $dom) => HStack(spacing: 8)(
                    Text(verbatim: $dom)->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button('Remove', action: fn() => $s->removeAdBlockerAllowlist($dom))->buttonStyle(
                        ButtonStyle::borderless,
                    ),
                )),
            ),
        ];
    }

    /** @return list<View> */
    private static function links(BrowserState $s): array
    {
        $launcherBinding = new Binding(fn() => $s->allowLauncherUrls, fn(bool $v) => $s->setAllowLauncherUrls($v));
        $miniLinkBinding = new Binding(
            fn() => $s->externalLinksInMiniWindow,
            fn(bool $v) => $s->setExternalLinksInMiniWindow($v),
        );
        $ruleSpaceBinding = new Binding(
            fn() => $s->newRuleSpaceId !== '' && isset($s->spaces->items[$s->newRuleSpaceId])
                ? $s->newRuleSpaceId
                : $s->spaces->selection,
            fn(string $v) => $s->newRuleSpaceId = $v,
        );
        return [
            Section('Links & Air Traffic Control')(
                self::toggle('Allow agc-browser:// launcher links', $launcherBinding),
                self::toggle('Open external links in Mini Window', $miniLinkBinding),
                Each($s->routingRules(), id: 'id')(fn(array $r) => HStack(spacing: 8)(
                    Text(verbatim: $r['domain'])->font(Font::system(12, Weight::medium)),
                    Text('→ ' . ($s->spaces->items[$r['spaceId']]->name ?? 'Space'))
                        ->font(Font::caption)
                        ->foregroundStyle(Color::secondary),
                    Spacer(),
                    Button($r['enabled'] ? 'On' : 'Off', action: fn() => $s->toggleRoutingRule(
                        $r['id'],
                    ))->buttonStyle(ButtonStyle::borderless),
                    Button(action: fn() => $s->deleteRoutingRule(
                        $r['id'],
                    ), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('Domain (e.g. github.com)', text: $s->newRuleDomain)
                        ->labelsHidden()
                        ->frame(maxWidth: INF),
                    Picker('Space', selection: $ruleSpaceBinding)(
                        ...array_map(
                            static fn(BrowserSpaceRecord $sp) => Text(verbatim: $sp->name)->tag($sp->spaceId),
                            array_values($s->spaces->items),
                        ),
                    )
                        ->labelsHidden()
                        ->frame(width: 120),
                    Button('Add Rule', action: fn() => $s->addRoutingRule(
                        $s->newRuleDomain,
                        $s->newRuleSpaceId !== '' ? $s->newRuleSpaceId : $s->spaces->selection,
                    ))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
        ];
    }

    /** @return list<View> */
    private static function shortcuts(BrowserState $s): array
    {
        return [
            Section('Keyboard Shortcuts')(
                Each(array_keys(BrowserShortcuts::ACTIONS))(function (string $actId) use ($s) {
                    $meta = BrowserShortcuts::ACTIONS[$actId];
                    $editing = $s->shortcutEditId === $actId;
                    return HStack(spacing: 8)(
                        Text($meta['label'])->font(Font::system(12)),
                        Spacer(),
                        $editing
                            ? TextField('CmdOrCtrl+Shift+K', text: $s->shortcutDraft)->labelsHidden()->frame(width: 140)
                            : Text(verbatim: $s->shortcutFor($actId))
                                ->font(Font::system(11, Weight::medium))
                                ->foregroundStyle(Color::secondary),
                        $editing
                            ? Button('Save', action: fn() => $s->saveShortcutDraft())->buttonStyle(
                                ButtonStyle::borderedProminent,
                            )
                            : Button('Edit', action: fn() => $s->startEditShortcut($actId))->buttonStyle(
                                ButtonStyle::borderless,
                            ),
                    );
                }),
                $s->shortcutError !== ''
                    ? Text(verbatim: $s->shortcutError)->font(Font::caption)->foregroundStyle(Color::red)
                    : null,
                Button('Reset All Shortcuts', action: fn() => $s->resetAllShortcuts())->buttonStyle(
                    ButtonStyle::borderless,
                ),
            ),
        ];
    }

    /** @return list<View> */
    private static function storeSections(BrowserState $s): array
    {
        $rows = $s->webStoreRows();
        if ($rows === []) {
            return [];
        }
        $profile = $s->activeProfile();
        return [Section('Chrome Web Store')(
            ListView($rows, id: 'id')(static function (array $item) use ($s, $profile) {
                $id = $item['id'];
                $act = static fn(string $action) => App::later(fn() => App::go(
                    fn() => $s->actOnWebStoreItem($profile, $id, $action),
                ));
                return HStack(spacing: 8)(
                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                        Text(verbatim: trim($item['name'] . ' ' . ($item['version'] ?? '')))->lineLimit(1),
                        Text(verbatim: $id)->font(Font::caption)->foregroundStyle(Color::secondary),
                    ),
                    Spacer(),
                    isset($item['enabled'])
                        ? HStack(spacing: 8)(
                            self::toggle(
                                'Enabled',
                                new Binding(fn() => $item['enabled'], fn(bool $on) => $act($on ? 'enable' : 'disable')),
                            )
                                ->labelsHidden(),
                            Button('Remove', role: ButtonRole::destructive, action: fn() => $act(
                                'remove',
                            ))->buttonStyle(ButtonStyle::borderless),
                        )
                        : Button('Chrome Web Store', action: fn() => $act('review'))->buttonStyle(
                            ButtonStyle::bordered,
                        ),
                )->frame(height: 44);
            })->frame(height: min(240, 56 * count($rows))),
        )];
    }

    /** @return list<View> */
    private static function extensions(BrowserState $s): array
    {
        return [
            ...self::storeSections($s),
            Section('Extensions')(
                Each($s->extensionsForCurrentProfile(), id: 'id')(function (array $ext) use ($s) {
                    $enBind = new Binding(
                        fn() => $ext['enabled'],
                        fn(bool $v) => $s->setExtensionEnabled($ext['id'], $v),
                    );
                    $prBind = new Binding(
                        fn() => $ext['allowInPrivate'],
                        fn(bool $v) => $s->setExtensionAllowInPrivate($ext['id'], $v),
                    );
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        HStack(spacing: 8)(
                            Image(systemName: 'puzzlepiece.extension')->font(Font::system(13)),
                            VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                Text(verbatim: $ext['name'] . ' ' . $ext['version'])
                                    ->font(Font::system(12, Weight::semibold)),
                                ($ext['shared']
                                    ? Text('MV{manifest} · All Profiles', manifest: (string) $ext['manifestVersion'])
                                    : Text(
                                        'MV{manifest} · Current Profile',
                                        manifest: (string) $ext['manifestVersion'],
                                    ))
                                    ->font(Font::caption)
                                    ->foregroundStyle(Color::secondary),
                            ),
                            Spacer(),
                            self::toggle('Enabled', $enBind)->labelsHidden(),
                            Button('Remove', role: ButtonRole::destructive, action: fn() => $s->uninstallExtension(
                                $ext['id'],
                            ))->buttonStyle(ButtonStyle::borderless),
                        ),
                        self::toggle('Allow in Private Windows', $prBind)->font(Font::caption),
                    );
                }),
                Button(
                    'Install Unpacked Extension…',
                    systemImage: 'plus.circle',
                    action: fn() => App::later(fn() => App::go($s->pickUnpackedExtension(...))),
                )->buttonStyle(ButtonStyle::bordered),
            ),
        ];
    }

    /** @return list<View> */
    private static function developer(BrowserState $s): array
    {
        $mcpOnBinding = new Binding(fn() => $s->devMcpEnabled, fn(bool $v) => $s->setDevMcpEnabled($v));
        return [
            Section()(
                self::toggle('Enable local DevMCP Server (127.0.0.1:47823)', $mcpOnBinding),
            ),
        ];
    }

    /** @return list<View> */
    private static function tweaks(BrowserState $s): array
    {
        $tidyTitleBinding = new Binding(fn() => $s->tidyTabTitles, fn(bool $v) => $s->setTidyTabTitles($v));
        $tidyDlBinding = new Binding(fn() => $s->tidyDownloads, fn(bool $v) => $s->setTidyDownloads($v));
        return [
            Section('Site Tweaks, Boosts & Live Folders')(
                HStack(spacing: 6)(
                    TextField('GitHub repo (owner/repo)', text: $s->liveGithubRepoDraft)
                        ->labelsHidden()
                        ->frame(maxWidth: INF),
                    Button('Set Live PRs', action: fn() => $s->setLiveGithubRepo($s->liveGithubRepoDraft))->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                ),
                ...array_map(
                    function (string $k, string $label) use ($s) {
                        $b = new Binding(fn() => !empty($s->siteTweaks()[$k]), fn(bool $v) => $s->setSiteTweak($k, $v));
                        return self::toggle($label, $b);
                    },
                    array_keys(BrowserBoosts::SITE_TWEAKS),
                    BrowserBoosts::SITE_TWEAKS,
                ),
            ),
            Section()(
                self::toggle('Tidy Tab Titles (auto-shorten verbose titles)', $tidyTitleBinding),
                self::toggle('Tidy Downloads (rename cryptic downloads from page title)', $tidyDlBinding),
            ),
        ];
    }
}
