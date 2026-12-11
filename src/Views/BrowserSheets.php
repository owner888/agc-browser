<?php
declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonRole;
use ButtonStyle;
use CGSize;
use Closure;
use Color;
use Edge;
use Font;
use GraphicsContext;
use HorizontalAlignment;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\{App, DownloadStatus};
use MyPHP\UI\Declarative\View;
use TextAlignment;
use UnitPoint;
use Weight;

final class BrowserSheets
{
    public static function downloads(BrowserState $s): View
    {
            $past = $s->pastDownloads();
            $empty = $s->downloads->items === [] && $past === [];
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack()(
                    Text('Downloads')->font(Font::title2)->bold(),
                    Spacer(),
                    $s->isPrivate() ? null : Button('Clear History', action: fn() => App::later(fn() => $s->clearDownloadHistory()))->disabled($past === []),
                ),
                $empty ? ContentUnavailableView('No Downloads', systemImage: 'arrow.down.circle', description: 'Saved files appear here.')
                    : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                        Each(array_values(array_reverse($s->downloads->items, true)), id: 'id')(fn(array $row) => HStack(spacing: 12)(
                            VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                Text(verbatim: $row['name'])->lineLimit(1),
                                Text(verbatim: match ($row['status']) {
                                    DownloadStatus::AwaitingDestination => 'Choose destination', DownloadStatus::Downloading => 'Downloading', DownloadStatus::Paused => 'Paused',
                                    DownloadStatus::Completed => $row['quarantined'] ? 'Completed' : 'Completed — quarantine unverified', DownloadStatus::Canceled => 'Canceled', DownloadStatus::Interrupted => 'Interrupted (' . $row['reason'] . ')',
                                } . ' · ' . DownloadStore::bytes($row['received']) . ($row['total'] > 0 ? ' / ' . DownloadStore::bytes($row['total']) : ''))->foregroundStyle(Color::secondary),
                                $row['status']->active() && $row['status'] !== DownloadStatus::AwaitingDestination
                                    ? ProgressView(value: $row['total'] > 0 ? min(1, $row['received'] / $row['total']) : null)->id('progress') : null,
                            )->frame(maxWidth: INF, alignment: Alignment::leading),
                            $row['status'] === DownloadStatus::Downloading ? Button('Pause', action: fn() => App::later(fn() => $s->downloadControl($row['id'], 'pause')))->id('pause') : null,
                            $row['status'] === DownloadStatus::Paused ? Button('Resume', action: fn() => App::later(fn() => $s->downloadControl($row['id'], 'resume')))->id('resume') : null,
                            $row['status']->active() ? Button('Cancel', action: fn() => App::later(fn() => $s->downloadControl($row['id'], 'cancel')))->id('cancel') : null,
                            $row['status'] === DownloadStatus::Completed ? Button('Show in Finder', action: fn() => App::later(fn() => $s->revealDownload($row['id'])))->disabled(!$row['quarantined'])->id('reveal') : null,
                        )->padding(Edge::vertical, 6)),
                        $past === [] ? null : Divider(),
                        Each($past, id: 'recordId')(fn(\AgcBrowser\BrowserDownloadRecord $rec) => HStack(spacing: 12)(
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(verbatim: $rec->name)->lineLimit(1),
                                Text(verbatim: ucfirst($rec->status) . ' · ' . DownloadStore::bytes($rec->size))->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                            )->frame(maxWidth: INF, alignment: Alignment::leading),
                            $rec->status === 'completed' ? Button('Show in Finder', action: fn() => App::later(fn() => $s->revealPastDownload($rec->recordId)))->disabled(!$rec->quarantined || !is_file($rec->path)) : null,
                            Button(action: fn() => App::later(fn() => $s->removeDownloadHistory($rec->recordId)), label: Image(systemName: 'xmark')->font(Font::system(12, Weight::medium)))->buttonStyle(ButtonStyle::borderless)->accessibilityLabel('Remove download: ' . $rec->name),
                        )->padding(Edge::vertical, 4)),
                    ))->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $s->downloads->visible = false)),
            )->padding(16)->frame(width: 560, height: 380);
    }

    public static function history(BrowserState $s): View
    {
            $entries = $s->historyEntries();
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack()(
                    Text('History')->font(Font::title2)->bold(),
                    Spacer(),
                    $s->isPrivate() ? null : Button('Clear History', action: fn() => App::later(fn() => App::go($s->confirmClearHistory(...))))->disabled($entries === []),
                ),
                $s->isPrivate()
                    ? ContentUnavailableView('Private Browsing', systemImage: 'eye.slash', description: 'Browsing history is not recorded in private windows.')
                    : VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        TextField('Search history', text: $s->historyQuery, prompt: 'Search history…')->labelsHidden(),
                        $entries === [] ? ContentUnavailableView('No History', systemImage: 'clock', description: 'Visited pages in this profile appear here.')
                            : ListView($entries, id: 'entryId')(fn(\AgcBrowser\BrowserHistoryRecord $entry) => HStack(spacing: 10)(
                                Button(action: fn() => App::later(fn() => $s->openHistoryEntry($entry->entryId)), label: VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                    Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                    Text(verbatim: $entry->url)->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary)->lineLimit(1),
                                )->frame(maxWidth: INF, alignment: Alignment::leading))->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, alignment: Alignment::leading),
                                Button(action: fn() => App::later(fn() => $s->deleteHistoryEntry($entry->entryId)), label: Image(systemName: 'xmark')->font(Font::system(12, Weight::medium)))->buttonStyle(ButtonStyle::borderless)->accessibilityLabel('Delete history: ' . $entry->title)->help('Remove from History'),
                            )->padding(Edge::vertical, 4)),
                    )->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $s->historyVisible = false)),
            )->padding(16)->frame(width: 600, height: 420);
    }

    public static function settings(BrowserState $s): View
    {
            $engineBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->searchEngine, fn(string $v) => $s->setSearchEngine($v));
            $restoreBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->restoreSession, fn(bool $v) => $s->setRestoreSession($v));
            $warnQuitBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->warnBeforeQuitting, fn(bool $v) => $s->setWarnBeforeQuitting($v));
            $idleBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->idleUnloadMinutes, fn(int $v) => $s->setIdleUnloadMinutes($v));
            $archiveBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->autoArchiveHours, fn(int $v) => $s->setAutoArchiveHours($v));
            $launcherBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->allowLauncherUrls, fn(bool $v) => $s->setAllowLauncherUrls($v));
            $miniLinkBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->externalLinksInMiniWindow, fn(bool $v) => $s->setExternalLinksInMiniWindow($v));
            $adBlockBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->adBlockerEnabled, fn(bool $v) => $s->setAdBlockerEnabled($v));
            $stripBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->stripTrackingParams, fn(bool $v) => $s->setStripTrackingParams($v));
            $aiOnBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->aiAssistantEnabled, fn(bool $v) => $s->setAiAssistantEnabled($v));
            $tidyTitleBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->tidyTabTitles, fn(bool $v) => $s->setTidyTabTitles($v));
            $tidyDlBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->tidyDownloads, fn(bool $v) => $s->setTidyDownloads($v));
            $autoPipBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->autoPiP, fn(bool $v) => $s->setAutoPiP($v));
            $aiProvBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->aiProvider, fn(string $v) => $s->setAiConfig($v, \AgcBrowser\BrowserAIAssistant::PROVIDERS[$v]['endpoint'] ?? $s->aiEndpoint, \AgcBrowser\BrowserAIAssistant::PROVIDERS[$v]['model'] ?? $s->aiModel));
            $mcpOnBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->devMcpEnabled, fn(bool $v) => $s->setDevMcpEnabled($v));
            $ruleSpaceBinding = new \MyPHP\UI\Declarative\Binding(fn() => $s->newRuleSpaceId !== '' && isset($s->spaces->items[$s->newRuleSpaceId]) ? $s->newRuleSpaceId : $s->spaces->selection, fn(string $v) => $s->newRuleSpaceId = $v);
            $rules = $s->routingRules();
            $searches = $s->siteSearches();
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                Text('Settings')->font(Font::title2)->bold(),
                Form()(
                    Section('General')(
                        Picker('Search Engine', selection: $engineBinding)(
                            ...array_map(static fn(string $id, array $info) => Text($info['label'])->tag($id), array_keys(\AgcBrowser\BrowserPreferences::SEARCH_ENGINES), \AgcBrowser\BrowserPreferences::SEARCH_ENGINES),
                        ),
                        Toggle('Restore tabs on startup', isOn: $restoreBinding),
                        Toggle('Warn before quitting (Hold ⌘Q)', isOn: $warnQuitBinding),
                        Picker('Unload inactive tabs after', selection: $idleBinding)(
                            ...array_map(static fn(int $mins, string $label) => Text($label)->tag($mins), array_keys(\AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS), \AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS),
                        ),
                        Picker('Auto-archive tabs after', selection: $archiveBinding)(
                            ...array_map(static fn(int $hrs, string $label) => Text($label)->tag($hrs), array_keys(\AgcBrowser\BrowserPreferences::AUTO_ARCHIVE_OPTIONS), \AgcBrowser\BrowserPreferences::AUTO_ARCHIVE_OPTIONS),
                        ),
                        LabeledContent('Sidebar Width', (int)round($s->sidebarWidth) . ' pt'),
                    ),
                    $s->isPrivate() ? null : Section('App Icon')(
                        HStack(spacing: 10)(
                            Each(array_keys(\AgcBrowser\BrowserAppIcons::CATALOG))(function (string $iconId) use ($s) {
                                $img = \AgcBrowser\BrowserAppIcons::previewImage($iconId);
                                $sel = $s->appIcon === $iconId;
                                return Button(
                                    action: fn() => App::later(fn() => $s->setAppIcon($iconId)),
                                    label: VStack(spacing: 4)(
                                        ($img !== null
                                            ? Image($img)->resizable()->scaledToFit()->frame(width: 48, height: 48)
                                            : RoundedRectangle(cornerRadius: 12)->fill(Color::primary->opacity(0.1))->frame(width: 48, height: 48))
                                            ->cornerRadius(12)
                                            ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($sel ? Color::accentColor : Color::clear, 2.5)->allowsHitTesting(false)),
                                        Text(\AgcBrowser\BrowserAppIcons::CATALOG[$iconId])->font(Font::caption)
                                            ->foregroundStyle($sel ? Color::primary : Color::secondary),
                                    ),
                                )->buttonStyle(ButtonStyle::plain)->accessibilityLabel('App Icon: ' . \AgcBrowser\BrowserAppIcons::CATALOG[$iconId]);
                            }),
                        ),
                    ),
                    $s->isPrivate() ? null : Section('Links & Air Traffic Control')(
                        Toggle('Allow agc-browser:// launcher links', isOn: $launcherBinding),
                        Toggle('Open external links in Mini Window', isOn: $miniLinkBinding),
                        Each($rules, id: 'id')(fn(array $r) => HStack(spacing: 8)(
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
                    $s->isPrivate() ? null : Section('Site Search')(
                        Each($searches, id: 'id')(fn(array $s) => HStack(spacing: 8)(
                            Text(verbatim: $s['keyword'])->font(Font::system(12, Weight::semibold)),
                            Text(verbatim: $s['name'])->font(Font::system(12))->foregroundStyle(Color::secondary),
                            Spacer(),
                            Button(action: fn() => $s->deleteSiteSearch($s['id']), label: Image(systemName: 'trash')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless),
                        )),
                        HStack(spacing: 6)(
                            TextField('Key', text: $s->newSearchKeyword)->labelsHidden()->frame(width: 56),
                            TextField('Name', text: $s->newSearchName)->labelsHidden()->frame(width: 90),
                            TextField('https://site/search?q={q}', text: $s->newSearchTemplate)->labelsHidden()->frame(maxWidth: INF),
                            Button('Add', action: fn() => $s->addSiteSearch($s->newSearchKeyword, $s->newSearchName, $s->newSearchTemplate))->buttonStyle(ButtonStyle::bordered),
                        ),
                    ),
                    $s->isPrivate() ? null : Section('Ad & Tracker Blocker')(
                        Toggle('Block ads and trackers', isOn: $adBlockBinding),
                        Toggle('Strip tracking parameters & skip redirects', isOn: $stripBinding),
                        HStack(spacing: 8)(
                            Text(verbatim: $s->filterLists->ruleCount() . ' filter rules loaded')->font(Font::caption)->foregroundStyle(Color::secondary),
                            Spacer(),
                            Button($s->updatingFilterLists ? 'Updating…' : 'Update Filter Lists', action: fn() => App::later(fn() => $s->updateFilterLists()))
                                ->buttonStyle(ButtonStyle::bordered)->disabled($s->updatingFilterLists),
                        ),
                        Each(array_keys(\AgcBrowser\BrowserFilterLists::CATALOG))(function (string $id) use ($s){
                            $meta = \AgcBrowser\BrowserFilterLists::CATALOG[$id];
                            $b = new \MyPHP\UI\Declarative\Binding(
                                fn() => in_array($id, $s->enabledFilterLists(), true),
                                fn(bool $v) => $s->toggleFilterList($id, $v),
                            );
                            return Toggle($meta['name'] . ' (' . $meta['category'] . ')', isOn: $b);
                        }),
                        Each($s->adBlockerAllowlist())(fn(string $dom) => HStack(spacing: 8)(
                            Text(verbatim: $dom)->font(Font::system(12, Weight::medium)),
                            Spacer(),
                            Button('Remove', action: fn() => $s->removeAdBlockerAllowlist($dom))->buttonStyle(ButtonStyle::borderless),
                        )),
                    ),
                    $s->isPrivate() ? null : Section('Site Tweaks, Boosts & Live Folders')(
                        HStack(spacing: 6)(
                            TextField('GitHub repo (owner/repo)', text: $s->liveGithubRepoDraft)->labelsHidden()->frame(maxWidth: INF),
                            Button('Set Live PRs', action: fn() => $s->setLiveGithubRepo($s->liveGithubRepoDraft))->buttonStyle(ButtonStyle::bordered),
                        ),
                        ...array_map(function (string $k, string $label) use ($s){
                            $b = new \MyPHP\UI\Declarative\Binding(fn() => !empty($s->siteTweaks()[$k]), fn(bool $v) => $s->setSiteTweak($k, $v));
                            return Toggle($label, isOn: $b);
                        }, array_keys(\AgcBrowser\BrowserBoosts::SITE_TWEAKS), \AgcBrowser\BrowserBoosts::SITE_TWEAKS),
                    ),
                    $s->isPrivate() ? null : Section('Extensions')(
                        Each($s->extensionsForCurrentProfile(), id: 'id')(function (array $ext) use ($s){
                            $enBind = new \MyPHP\UI\Declarative\Binding(fn() => $ext['enabled'], fn(bool $v) => $s->setExtensionEnabled($ext['id'], $v));
                            $prBind = new \MyPHP\UI\Declarative\Binding(fn() => $ext['allowInPrivate'], fn(bool $v) => $s->setExtensionAllowInPrivate($ext['id'], $v));
                            return VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                HStack(spacing: 8)(
                                    Image(systemName: 'puzzlepiece.extension')->font(Font::system(13)),
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                        Text(verbatim: $ext['name'] . ' ' . $ext['version'])->font(Font::system(12, Weight::semibold)),
                                        Text(verbatim: 'MV' . $ext['manifestVersion'] . ($ext['shared'] ? ' · All Profiles' : ' · Current Profile'))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    ),
                                    Spacer(),
                                    Toggle('Enabled', isOn: $enBind)->labelsHidden(),
                                    Button('Remove', role: ButtonRole::destructive, action: fn() => $s->uninstallExtension($ext['id']))->buttonStyle(ButtonStyle::borderless),
                                ),
                                Toggle('Allow in Private Windows', isOn: $prBind)->font(Font::caption),
                            );
                        }),
                        Button('Install Unpacked Extension…', systemImage: 'plus.circle', action: fn() => App::later(fn() => App::go($s->pickUnpackedExtension(...))))->buttonStyle(ButtonStyle::bordered),
                    ),
                    $s->isPrivate() ? null : Section('Keyboard Shortcuts')(
                        Each(array_keys(\AgcBrowser\BrowserShortcuts::ACTIONS))(function (string $actId) use ($s){
                            $meta = \AgcBrowser\BrowserShortcuts::ACTIONS[$actId];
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
                    $s->isPrivate() ? null : Section('AI & Developer')(
                        Toggle('Enable AI Sidebar Assistant (⇧⌘A) & Ask on Page', isOn: $aiOnBinding),
                        Toggle('Tidy Tab Titles (auto-shorten verbose titles)', isOn: $tidyTitleBinding),
                        Toggle('Tidy Downloads (rename cryptic downloads from page title)', isOn: $tidyDlBinding),
                        Toggle('Auto Picture-in-Picture when leaving playing video', isOn: $autoPipBinding),
                        Picker('AI Provider', selection: $aiProvBinding)(
                            ...array_map(static fn(string $k, array $info) => Text($info['label'])->tag($k), array_keys(\AgcBrowser\BrowserAIAssistant::PROVIDERS), \AgcBrowser\BrowserAIAssistant::PROVIDERS),
                        ),
                        HStack(spacing: 6)(
                            TextField('Model', text: $s->aiModel)->labelsHidden()->frame(width: 130),
                            TextField('Endpoint URL', text: $s->aiEndpoint)->labelsHidden()->frame(maxWidth: INF),
                            Button('Save', action: fn() => $s->setAiConfig($s->aiProvider, $s->aiEndpoint, $s->aiModel))->buttonStyle(ButtonStyle::bordered),
                        ),
                        Toggle('Enable local DevMCP Server (127.0.0.1:47823)', isOn: $mcpOnBinding),
                        Text('External MCP Servers (AI Tools)')->font(Font::caption)->foregroundStyle(Color::secondary),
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
                    $s->isPrivate() ? null : Section('Data')(
                        Button('Reset Sidebar Width to 260 pt', action: fn() => $s->resetSidebarWidth()),
                        Button('Clear Browsing History…', action: fn() => App::later(fn() => App::go($s->confirmClearHistory(...)))),
                        Button('Clear Tab Archive', action: fn() => $s->clearArchive()),
                        Button('Clear Download History', action: fn() => $s->clearDownloadHistory()),
                        Button('Privacy Cleanup…', action: fn() => App::later(function () use ($s): void { $s->settingsVisible = false; $s->openPrivacyCleanup(); })),
                        Button('Make AGC Browser Default Browser', action: fn() => App::later(fn() => $s->makeDefaultBrowser())),
                        Button('Check for Updates…', action: fn() => App::later(fn() => $s->checkForUpdates())),
                    ),
                )->frame(maxWidth: INF, maxHeight: INF),
                HStack()(Spacer(), Button('Done', action: fn() => $s->settingsVisible = false)),
            )->padding(16)->frame(width: 600, height: 520);
    }
}
