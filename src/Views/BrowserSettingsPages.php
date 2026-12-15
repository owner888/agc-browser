<?php
declare(strict_types=1);

namespace AgcBrowser;

use ButtonRole;
use ButtonStyle;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use PickerStyle;
use ToggleStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\{Binding, View};
use Weight;

/** The Settings window's sidebar and pages (Nook's SettingsWindow: SettingsSidebar, SettingsSidebarRow, SettingsDetailPane). */
final class BrowserSettingsPages
{
    /** Nook's SettingsSidebar: the search field over the tabs, each group set apart by space, the tabs a search does not find left out. */
    public static function sidebar(BrowserSettings $w): View
    {
        $groups = [];
        foreach (BrowserSettings::GROUPS as $group) {
            $rows = array_values(array_filter($group, $w->matches(...)));
            if ($rows === []) { continue; }
            $groups[] = VStack(alignment: HorizontalAlignment::leading, spacing: 2)(...array_map(fn(string $tab) => self::row($w, $tab), $rows))
                ->padding(Edge::top, $groups === [] ? 0 : 10);
        }
        return VStack(spacing: 8)(
            TextField('Search', text: $w->query)->labelsHidden(),
            ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 0)(...$groups)),
        )->padding(8)->frame(width: BrowserSettings::SIDEBAR);
    }

    /** Nook's SettingsSidebarRow: the tab's symbol in white on a chip of its color, its name; raised when chosen, filled under the pointer. */
    private static function row(BrowserSettings $w, string $tab): View
    {
        [$name, $icon, $color] = BrowserSettings::TABS[$tab];
        $chosen = $w->tab === $tab;
        $hovered = !$chosen && $w->hovered === $tab;
        return Button(action: fn() => $w->select($tab), label: HStack(spacing: 8)(
            Image(systemName: $icon)->font(Font::system(11))->foregroundStyle(Color::white)
                ->frame(width: 22, height: 22)->background(RoundedRectangle(cornerRadius: 6)->fill($color)),
            Text($name)->font(Font::system(13, Weight::medium))->foregroundStyle(Color::primary)->lineLimit(1),
            Spacer(minLength: 0),
        )->padding(Edge::horizontal, 8)->frame(height: 32)
            ->background(RoundedRectangle(cornerRadius: 8)->fill($chosen ? Color::controlBackgroundColor : ($hovered ? Color::primary->opacity(0.045) : Color::clear)))
            ->overlay(RoundedRectangle(cornerRadius: 8)->stroke(Color::primary->opacity($chosen ? 0.08 : 0), lineWidth: 1))
            ->shadow(color: Color::black->opacity($chosen ? 0.05 : 0), radius: $chosen ? 2 : 0, y: $chosen ? 1 : 0),
        )->buttonStyle(ButtonStyle::plain)->onHover(function (bool $on) use ($w, $tab): void {
            if ($on) { $w->hovered = $tab; } elseif ($w->hovered === $tab) { $w->hovered = ''; }
        });
    }

    /** Nook's SettingsDetailPane: the tab's page, a grouped Form, its switches small as System Settings' (Nook's SettingsSwitch). */
    public static function page(string $tab, BrowserState $s): View
    {
        return match ($tab) {
            'general' => self::general($s),
            'appearance' => self::appearance($s),
            'ai' => self::ai($s),
            'privacy' => self::privacy($s),
            'adBlocker' => self::adBlocker($s),
            'links' => self::links($s),
            'shortcuts' => self::shortcuts($s),
            'extensions' => self::extensions($s),
            'developer' => self::developer($s),
            'tweaks' => self::tweaks($s),
        };
    }

    /** A setting's switch, as Nook's SettingsSwitch makes the Form's: System Settings' small one. */
    private static function toggle(string $title, Binding $on): View
    {
        return Toggle($title, isOn: $on)->toggleStyle(ToggleStyle::switch)->controlSize(\ControlSize::small);
    }

    private static function general(BrowserState $s): View
    {
        $languageBinding = new Binding(fn() => $s->language, fn(string $v) => $s->setLanguage($v));
        $engineBinding = new Binding(fn() => $s->searchEngine, fn(string $v) => $s->setSearchEngine($v));
        $restoreBinding = new Binding(fn() => $s->restoreSession, fn(bool $v) => $s->setRestoreSession($v));
        $startupBinding = new Binding(fn() => $s->startupLoadMode, fn(string $v) => $s->setStartupLoadMode($v));
        $warnQuitBinding = new Binding(fn() => $s->warnBeforeQuitting, fn(bool $v) => $s->setWarnBeforeQuitting($v));
        $autoPipBinding = new Binding(fn() => $s->autoPiP, fn(bool $v) => $s->setAutoPiP($v));
        $idleBinding = new Binding(fn() => $s->idleUnloadMinutes, fn(int $v) => $s->setIdleUnloadMinutes($v));
        $archiveBinding = new Binding(fn() => $s->autoArchiveHours, fn(int $v) => $s->setAutoArchiveHours($v));
        return Form()(
            Section()(
                // A language is listed by the name it calls itself, whatever language the browser shows.
                Picker('Language', selection: $languageBinding)(
                    Text('System Default')->tag(''),
                    ...array_map(static fn(string $tag, string $name) => Text(verbatim: $name)->tag($tag), array_keys(BrowserPreferences::languages()), BrowserPreferences::languages()),
                ),
            ),
            // Nook's first group: quitting and updates.
            Section()(
                self::toggle('Warn before quitting AGC Browser', $warnQuitBinding),
                Button('Check for Updates…', action: fn() => App::later(fn() => $s->checkForUpdates())),
                Button('Make AGC Browser Default Browser', action: fn() => App::later(fn() => $s->makeDefaultBrowser())),
            ),
            Section()(
                self::toggle('Auto Picture-in-Picture when leaving playing video', $autoPipBinding),
            ),
            Section()(
                self::toggle('Restore tabs on startup', $restoreBinding),
                // Nook's Settings › General › On Startup, its description under it.
                Picker('On Startup', selection: $startupBinding)(
                    ...array_map(static fn(string $id, array $mode) => Text($mode[0])->tag($id), array_keys(BrowserState::STARTUP_LOAD_MODES), BrowserState::STARTUP_LOAD_MODES),
                ),
                Text(BrowserState::STARTUP_LOAD_MODES[$s->startupLoadMode][1])->font(Font::caption)->foregroundStyle(Color::secondary),
                Picker('Unload inactive tabs after', selection: $idleBinding)(
                    ...array_map(static fn(int $mins, string $label) => Text($label)->tag($mins), array_keys(BrowserPreferences::IDLE_UNLOAD_OPTIONS), BrowserPreferences::IDLE_UNLOAD_OPTIONS),
                ),
            ),
            Section()(
                Picker('Auto-archive tabs after', selection: $archiveBinding)(
                    ...array_map(static fn(int $hrs, string $label) => Text($label)->tag($hrs), array_keys(BrowserPreferences::AUTO_ARCHIVE_OPTIONS), BrowserPreferences::AUTO_ARCHIVE_OPTIONS),
                ),
            ),
            Section()(
                Picker('Search Engine', selection: $engineBinding)(
                    ...array_map(static fn(string $id, array $info) => Text($info['label'])->tag($id), array_keys(BrowserPreferences::SEARCH_ENGINES), BrowserPreferences::SEARCH_ENGINES),
                ),
            ),
            Section('Site Search')(
                Each($s->siteSearches(), id: 'id')(fn(array $e) => HStack(spacing: 8)(
                    Text(verbatim: $e['keyword'])->font(Font::system(12, Weight::semibold)),
                    Text(verbatim: $e['name'])->font(Font::system(12))->foregroundStyle(Color::secondary),
                    Spacer(),
                    Button(action: fn() => $s->deleteSiteSearch($e['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('Key', text: $s->newSearchKeyword)->labelsHidden()->frame(width: 56),
                    TextField('Name', text: $s->newSearchName)->labelsHidden()->frame(width: 90),
                    TextField('https://site/search?q={q}', text: $s->newSearchTemplate)->labelsHidden()->frame(maxWidth: INF),
                    Button('Add', action: fn() => $s->addSiteSearch($s->newSearchKeyword, $s->newSearchName, $s->newSearchTemplate))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
            Section()(
                LabeledContent('Sidebar Width', (int)round($s->sidebarWidth) . ' pt'),
                Button('Reset Sidebar Width to 260 pt', action: fn() => $s->resetSidebarWidth()),
            ),
        );
    }

    /** Arc's Settings › Icon: a row for each, its radio button, the icon at 52pt and its name, Current Icon under the one in use. */
    private static function appearance(BrowserState $s): View
    {
        $appIconBinding = new Binding(fn() => $s->appIcon, fn(string $v) => $s->setAppIcon($v));
        return Form()(
            Section('App Icon')(
                Picker('App Icon', selection: $appIconBinding)(
                    Each(array_keys(BrowserAppIcons::CATALOG))(function (string $iconId) use ($s) {
                        $img = BrowserAppIcons::previewImage($iconId);
                        return HStack(spacing: 16)(
                            // The PNG is a macOS app icon: its square is 824 of the 1024 points, so 64pt shows it at Arc's 52.
                            $img !== null ? Image($img)->resizable()->scaledToFit()->frame(width: 64, height: 64)
                                : RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.1))->frame(width: 52, height: 52)->padding(6),
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(BrowserAppIcons::CATALOG[$iconId])->font(Font::system(15, Weight::semibold)),
                                $s->appIcon === $iconId ? Text(verbatim: mb_strtoupper(String(localized: 'Current Icon')))->font(Font::system(11, Weight::bold))->foregroundStyle(Color::accentColor) : null,
                            ),
                            Spacer(),
                        )->padding(Edge::vertical, 4)->tag($iconId)->accessibilityLabel(String(localized: 'App Icon: {name}', name: BrowserAppIcons::CATALOG[$iconId]));
                    }),
                )->pickerStyle(PickerStyle::radioGroup)->labelsHidden(),
            ),
        );
    }

    private static function ai(BrowserState $s): View
    {
        $aiOnBinding = new Binding(fn() => $s->aiAssistantEnabled, fn(bool $v) => $s->setAiAssistantEnabled($v));
        $aiProvBinding = new Binding(fn() => $s->aiProvider, fn(string $v) => $s->setAiConfig($v, BrowserAIAssistant::PROVIDERS[$v]['endpoint'] ?? $s->aiEndpoint, BrowserAIAssistant::PROVIDERS[$v]['model'] ?? $s->aiModel));
        return Form()(
            Section()(
                self::toggle('Enable AI Sidebar Assistant (⇧⌘A) & Ask on Page', $aiOnBinding),
                Picker('AI Provider', selection: $aiProvBinding)(
                    ...array_map(static fn(string $k, array $info) => Text($info['label'])->tag($k), array_keys(BrowserAIAssistant::PROVIDERS), BrowserAIAssistant::PROVIDERS),
                ),
                HStack(spacing: 6)(
                    TextField('Model', text: $s->aiModel)->labelsHidden()->frame(width: 130),
                    TextField('Endpoint URL', text: $s->aiEndpoint)->labelsHidden()->frame(maxWidth: INF),
                    Button('Save', action: fn() => $s->setAiConfig($s->aiProvider, $s->aiEndpoint, $s->aiModel))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
            Section('External MCP Servers (AI Tools)')(
                Each($s->mcpServers(), id: 'id')(fn(array $srv) => HStack(spacing: 6)(
                    Text(verbatim: $srv['name'])->font(Font::system(12, Weight::medium)),
                    Text(verbatim: $srv['url'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                    Spacer(),
                    Button(action: fn() => $s->deleteMcpServer($srv['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('Name', text: $s->newMcpName)->labelsHidden()->frame(width: 90),
                    TextField('http://127.0.0.1:47823/mcp', text: $s->newMcpUrl)->labelsHidden()->frame(maxWidth: INF),
                    Button('Add MCP', action: fn() => $s->addMcpServer($s->newMcpName, $s->newMcpUrl))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
        );
    }

    /** The data a profile keeps; Privacy Cleanup opens in the browser window, which comes forward. */
    private static function privacy(BrowserState $s): View
    {
        return Form()(
            Section('Data')(
                Button('Clear Browsing History…', action: fn() => App::later(fn() => App::go($s->confirmClearHistory(...)))),
                Button('Clear Tab Archive', action: fn() => $s->clearArchive()),
                Button('Clear Download History', action: fn() => $s->clearDownloadHistory()),
                Button('Privacy Cleanup…', action: fn() => App::later(function () use ($s): void { $s->window?->focus(); $s->openPrivacyCleanup(); })),
            ),
        );
    }

    private static function adBlocker(BrowserState $s): View
    {
        $adBlockBinding = new Binding(fn() => $s->adBlockerEnabled, fn(bool $v) => $s->setAdBlockerEnabled($v));
        $stripBinding = new Binding(fn() => $s->stripTrackingParams, fn(bool $v) => $s->setStripTrackingParams($v));
        return Form()(
            Section('Ad & Tracker Blocker')(
                self::toggle('Block ads and trackers', $adBlockBinding),
                self::toggle('Strip tracking parameters & skip redirects', $stripBinding),
                HStack(spacing: 8)(
                    Text('{rules} filter rules loaded', rules: (string)$s->filterLists->ruleCount())->font(Font::caption)->foregroundStyle(Color::secondary),
                    Spacer(),
                    Button($s->updatingFilterLists ? 'Updating…' : 'Update Filter Lists', action: fn() => App::later(fn() => $s->updateFilterLists()))
                        ->buttonStyle(ButtonStyle::bordered)->disabled($s->updatingFilterLists),
                ),
                Each(array_keys(BrowserFilterLists::CATALOG))(function (string $id) use ($s) {
                    $meta = BrowserFilterLists::CATALOG[$id];
                    $b = new Binding(fn() => in_array($id, $s->enabledFilterLists(), true), fn(bool $v) => $s->toggleFilterList($id, $v));
                    return self::toggle($meta['name'] . ' (' . String(localized: $meta['category']) . ')', $b);
                }),
                Each($s->adBlockerAllowlist())(fn(string $dom) => HStack(spacing: 8)(
                    Text(verbatim: $dom)->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button('Remove', action: fn() => $s->removeAdBlockerAllowlist($dom))->buttonStyle(ButtonStyle::borderless),
                )),
            ),
        );
    }

    private static function links(BrowserState $s): View
    {
        $launcherBinding = new Binding(fn() => $s->allowLauncherUrls, fn(bool $v) => $s->setAllowLauncherUrls($v));
        $miniLinkBinding = new Binding(fn() => $s->externalLinksInMiniWindow, fn(bool $v) => $s->setExternalLinksInMiniWindow($v));
        $ruleSpaceBinding = new Binding(fn() => $s->newRuleSpaceId !== '' && isset($s->spaces->items[$s->newRuleSpaceId]) ? $s->newRuleSpaceId : $s->spaces->selection, fn(string $v) => $s->newRuleSpaceId = $v);
        return Form()(
            Section('Links & Air Traffic Control')(
                self::toggle('Allow agc-browser:// launcher links', $launcherBinding),
                self::toggle('Open external links in Mini Window', $miniLinkBinding),
                Each($s->routingRules(), id: 'id')(fn(array $r) => HStack(spacing: 8)(
                    Text(verbatim: $r['domain'])->font(Font::system(12, Weight::medium)),
                    Text('→ ' . ($s->spaces->items[$r['spaceId']]->name ?? 'Space'))->font(Font::caption)->foregroundStyle(Color::secondary),
                    Spacer(),
                    Button($r['enabled'] ? 'On' : 'Off', action: fn() => $s->toggleRoutingRule($r['id']))->buttonStyle(ButtonStyle::borderless),
                    Button(action: fn() => $s->deleteRoutingRule($r['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('Domain (e.g. github.com)', text: $s->newRuleDomain)->labelsHidden()->frame(maxWidth: INF),
                    Picker('Space', selection: $ruleSpaceBinding)(
                        ...array_map(static fn(BrowserSpaceRecord $sp) => Text(verbatim: $sp->name)->tag($sp->spaceId), array_values($s->spaces->items)),
                    )->labelsHidden()->frame(width: 120),
                    Button('Add Rule', action: fn() => $s->addRoutingRule($s->newRuleDomain, $s->newRuleSpaceId !== '' ? $s->newRuleSpaceId : $s->spaces->selection))->buttonStyle(ButtonStyle::bordered),
                ),
            ),
        );
    }

    private static function shortcuts(BrowserState $s): View
    {
        return Form()(
            Section('Keyboard Shortcuts')(
                Each(array_keys(BrowserShortcuts::ACTIONS))(function (string $actId) use ($s) {
                    $meta = BrowserShortcuts::ACTIONS[$actId];
                    $editing = $s->shortcutEditId === $actId;
                    return HStack(spacing: 8)(
                        Text($meta['label'])->font(Font::system(12)),
                        Spacer(),
                        $editing
                            ? TextField('CmdOrCtrl+Shift+K', text: $s->shortcutDraft)->labelsHidden()->frame(width: 140)
                            : Text(verbatim: $s->shortcutFor($actId))->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                        $editing
                            ? Button('Save', action: fn() => $s->saveShortcutDraft())->buttonStyle(ButtonStyle::borderedProminent)
                            : Button('Edit', action: fn() => $s->startEditShortcut($actId))->buttonStyle(ButtonStyle::borderless),
                    );
                }),
                $s->shortcutError !== '' ? Text(verbatim: $s->shortcutError)->font(Font::caption)->foregroundStyle(Color::red) : null,
                Button('Reset All Shortcuts', action: fn() => $s->resetAllShortcuts())->buttonStyle(ButtonStyle::borderless),
            ),
        );
    }

    private static function extensions(BrowserState $s): View
    {
        return Form()(
            Section('Extensions')(
                Each($s->extensionsForCurrentProfile(), id: 'id')(function (array $ext) use ($s) {
                    $enBind = new Binding(fn() => $ext['enabled'], fn(bool $v) => $s->setExtensionEnabled($ext['id'], $v));
                    $prBind = new Binding(fn() => $ext['allowInPrivate'], fn(bool $v) => $s->setExtensionAllowInPrivate($ext['id'], $v));
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        HStack(spacing: 8)(
                            Image(systemName: 'puzzlepiece.extension')->font(Font::system(13)),
                            VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                Text(verbatim: $ext['name'] . ' ' . $ext['version'])->font(Font::system(12, Weight::semibold)),
                                ($ext['shared'] ? Text('MV{manifest} · All Profiles', manifest: (string)$ext['manifestVersion']) : Text('MV{manifest} · Current Profile', manifest: (string)$ext['manifestVersion']))->font(Font::caption)->foregroundStyle(Color::secondary),
                            ),
                            Spacer(),
                            self::toggle('Enabled', $enBind)->labelsHidden(),
                            Button('Remove', role: ButtonRole::destructive, action: fn() => $s->uninstallExtension($ext['id']))->buttonStyle(ButtonStyle::borderless),
                        ),
                        self::toggle('Allow in Private Windows', $prBind)->font(Font::caption),
                    );
                }),
                Button('Install Unpacked Extension…', systemImage: 'plus.circle', action: fn() => App::later(fn() => App::go($s->pickUnpackedExtension(...))))->buttonStyle(ButtonStyle::bordered),
            ),
        );
    }

    private static function developer(BrowserState $s): View
    {
        $mcpOnBinding = new Binding(fn() => $s->devMcpEnabled, fn(bool $v) => $s->setDevMcpEnabled($v));
        return Form()(
            Section()(
                self::toggle('Enable local DevMCP Server (127.0.0.1:47823)', $mcpOnBinding),
            ),
        );
    }

    private static function tweaks(BrowserState $s): View
    {
        $tidyTitleBinding = new Binding(fn() => $s->tidyTabTitles, fn(bool $v) => $s->setTidyTabTitles($v));
        $tidyDlBinding = new Binding(fn() => $s->tidyDownloads, fn(bool $v) => $s->setTidyDownloads($v));
        return Form()(
            Section('Site Tweaks, Boosts & Live Folders')(
                HStack(spacing: 6)(
                    TextField('GitHub repo (owner/repo)', text: $s->liveGithubRepoDraft)->labelsHidden()->frame(maxWidth: INF),
                    Button('Set Live PRs', action: fn() => $s->setLiveGithubRepo($s->liveGithubRepoDraft))->buttonStyle(ButtonStyle::bordered),
                ),
                ...array_map(function (string $k, string $label) use ($s) {
                    $b = new Binding(fn() => !empty($s->siteTweaks()[$k]), fn(bool $v) => $s->setSiteTweak($k, $v));
                    return self::toggle($label, $b);
                }, array_keys(BrowserBoosts::SITE_TWEAKS), BrowserBoosts::SITE_TWEAKS),
            ),
            Section()(
                self::toggle('Tidy Tab Titles (auto-shorten verbose titles)', $tidyTitleBinding),
                self::toggle('Tidy Downloads (rename cryptic downloads from page title)', $tidyDlBinding),
            ),
        );
    }
}
