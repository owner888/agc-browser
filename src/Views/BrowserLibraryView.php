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

final class BrowserLibraryView
{
    public static function peek(BrowserState $s, float $w, float $h): View
    {
            $pkW = min(1040.0, max(360.0, $w * 0.86));
            $pkH = min(700.0, max(280.0, $h * 0.84));
            $pkUrl = $s->peek['url'];
            $pkTitle = $s->peek['title'];
            $pkHost = (string)(parse_url($pkUrl, PHP_URL_HOST) ?? $pkUrl);
            $pkView = $s->peek['view'];
            return ZStack(alignment: Alignment::center)(
                Rectangle()->fill(Color::black->opacity(0.32))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $s->dismissPeek())->id('peek-dismiss'),
                VStack(spacing: 0)(
                    HStack(spacing: 8)(
                        Image(systemName: 'eye')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary),
                        Text(verbatim: $pkTitle)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                        Text(verbatim: $pkHost)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                        Spacer(),
                        !$s->isSplit() && $s->tabs->selection !== ''
                            ? Button('Open in Split', systemImage: 'rectangle.split.2x1', action: fn() => App::later(fn() => $s->expandPeekToSplit()))->buttonStyle(ButtonStyle::bordered)
                            : null,
                        Button('Expand to Tab', systemImage: 'arrow.up.left.and.arrow.down.right', action: fn() => App::later(fn() => $s->expandPeekToTab()))->buttonStyle(ButtonStyle::borderedProminent),
                        Button(action: fn() => App::later(fn() => $s->dismissPeek()), label: Label('Close Peek', systemImage: 'xmark'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close Peek (Esc)'),
                    )->padding(Edge::horizontal, 12)->frame(height: 40)->background(Color::secondarySystemBackground),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                    $pkView !== null
                        ? WebView($pkView)->frame(maxWidth: INF, maxHeight: INF)->id('peek-web')
                        : VStack(spacing: 8)(Spacer(), Text(verbatim: $pkUrl)->font(Font::caption)->foregroundStyle(Color::secondary), Spacer())->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground),
                )->frame(width: $pkW, height: $pkH)->background(Color::systemBackground)->cornerRadius(16)
                    ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.4), radius: 24, y: 12)->id('peek-overlay'),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->onKeyPress(KeyEquivalent::escape, function () use ($s){ $s->dismissPeek(); return KeyPressResult::handled; });
    }

    public static function library(BrowserState $s, float $w, float $h): View
    {
            $libW = min(520.0, max(340.0, $w - 48.0));
            $railBtn = fn(string $tabKey, string $label, string $icon, string $activeIcon) => Button(
                action: fn() => App::later(function () use ($s, $tabKey): void { $s->libraryTab = $tabKey; $s->libraryQuery = ''; }),
                label: VStack(spacing: 4)(
                    Image(systemName: $s->libraryTab === $tabKey ? $activeIcon : $icon)->font(Font::system(16, Weight::medium)),
                    Text($label)->font(Font::system(11, Weight::medium)),
                )->frame(width: 82, height: 48)->background($s->libraryTab === $tabKey ? Color::primary->opacity(0.1) : Color::clear)->cornerRadius(10),
            )->buttonStyle(ButtonStyle::plain)->foregroundStyle($s->libraryTab === $tabKey ? Color::primary : Color::secondary);

            $libContent = match ($s->libraryTab) {
                'archive' => (function () use ($s){
                    $entries = $s->archiveEntries();
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        HStack(spacing: 8)(
                            TextField('Search Archive', text: $s->libraryQuery, prompt: 'Search Archive')->labelsHidden()->frame(maxWidth: INF),
                            $entries !== [] ? Button('Clear', action: fn() => App::later(fn() => $s->clearArchive()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(12)) : null,
                        ),
                        $entries === []
                            ? ContentUnavailableView('No Archived Tabs', systemImage: 'archivebox', description: 'Tabs you close show up here for 30 days.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                Each($entries, id: 'archiveId')(fn(\AgcBrowser\BrowserArchiveRecord $entry) => HStack(spacing: 8)(
                                    Button(action: fn() => App::later(fn() => $s->restoreArchivedTab($entry->archiveId)), label: HStack(spacing: 8)(
                                        Image(systemName: 'globe')->font(Font::system(13))->foregroundStyle(Color::secondary)->frame(width: 16, height: 16),
                                        VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                            Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                            Text(verbatim: $entry->host() !== '' ? $entry->host() : $entry->url)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                                        )->frame(maxWidth: INF, alignment: Alignment::leading),
                                        Text(verbatim: date('M j', $entry->archivedAt))->font(Font::caption)->foregroundStyle(Color::secondary->opacity(0.75)),
                                    ))->buttonStyle(ButtonStyle::plain)->frame(maxWidth: INF, alignment: Alignment::leading),
                                    Button(action: fn() => App::later(fn() => $s->removeArchivedTab($entry->archiveId)),
                                        label: Image(systemName: 'xmark')->font(Font::system(11)))->buttonStyle(ButtonStyle::borderless)->help('Remove from Archive'),
                                )->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)->background(Color::primary->opacity(0.03))->cornerRadius(8)
                                    ->contextMenu(
                                        Button('Restore', action: fn() => App::later(fn() => $s->restoreArchivedTab($entry->archiveId))),
                                        Button('Remove from Archive', role: ButtonRole::destructive, action: fn() => App::later(fn() => $s->removeArchivedTab($entry->archiveId))),
                                    )),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
                'history' => (function () use ($s){
                    $entries = $s->isPrivate() ? [] : $s->history->search($s->activeProfile(), $s->libraryQuery);
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        TextField('Search History', text: $s->libraryQuery, prompt: 'Search History')->labelsHidden()->frame(maxWidth: INF),
                        $entries === []
                            ? ContentUnavailableView($s->isPrivate() ? 'History Off in Private' : 'No History', systemImage: 'clock', description: $s->isPrivate() ? 'Private windows do not record browsing history.' : 'Pages you visit appear here.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                                Each($entries, id: 'entryId')(fn(\AgcBrowser\BrowserHistoryRecord $entry) => Button(
                                    action: fn() => App::later(function () use ($s, $entry): void { $s->closeLibrary(); $s->openHistoryEntry($entry->entryId); }),
                                    label: VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                        Text(verbatim: $entry->title)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: $entry->url)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading)->padding(Edge::horizontal, 8)->padding(Edge::vertical, 6)->background(Color::primary->opacity(0.03))->cornerRadius(8),
                                )->buttonStyle(ButtonStyle::plain)),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
                'spaces' => VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    HStack()(Text('Spaces')->font(Font::headline), Spacer(), Button('New Space', systemImage: 'plus', action: fn() => App::later(function () use ($s): void { $s->closeLibrary(); App::go(fn() => $s->createSpace(null)); }))->buttonStyle(ButtonStyle::bordered)),
                    ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                        Each(array_values($s->spaces->items), id: 'spaceId')(fn(BrowserSpaceRecord $sp) => Button(
                            action: fn() => App::later(function () use ($sp): void { $s->closeLibrary(); $s->switchSpace($sp->spaceId); }),
                            label: HStack(spacing: 10)(
                                Image(systemName: $sp->icon)->font(Font::system(14))->foregroundStyle($s->spaces->selection === $sp->spaceId ? Color::accentColor : Color::secondary)->frame(width: 20),
                                VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                    Text(verbatim: $sp->name)->font(Font::system(13, Weight::semibold)),
                                    Text(verbatim: $s->profiles->name($sp->profileId))->font(Font::caption)->foregroundStyle(Color::secondary),
                                ),
                                Spacer(),
                                $s->spaces->selection === $sp->spaceId ? Image(systemName: 'checkmark')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::accentColor) : null,
                            )->padding(10)->frame(maxWidth: INF, alignment: Alignment::leading)->background(Color::primary->opacity($s->spaces->selection === $sp->spaceId ? 0.08 : 0.03))->cornerRadius(10),
                        )->buttonStyle(ButtonStyle::plain)),
                    ))->frame(maxWidth: INF, maxHeight: INF),
                )->padding(12)->frame(maxWidth: INF, maxHeight: INF),
                default => (function () use ($s){
                    $past = $s->pastDownloads();
                    $empty = $s->downloads->items === [] && $past === [];
                    return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                        HStack()(Text('Downloads')->font(Font::headline), Spacer(), $past !== [] ? Button('Clear History', action: fn() => $s->clearDownloadHistory())->buttonStyle(ButtonStyle::borderless)->font(Font::system(12)) : null),
                        $empty
                            ? ContentUnavailableView('No Downloads', systemImage: 'arrow.down.circle', description: 'Saved files appear here.')->frame(maxWidth: INF, maxHeight: INF)
                            : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                                Each(array_values($s->downloads->items), id: 'id')(fn(array $row) => HStack(spacing: 8)(
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                        Text(verbatim: $row['name'])->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: DownloadStore::progressLabel($row))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                                    $row['status'] === DownloadStatus::InProgress ? Button('Cancel', action: fn() => $s->controlDownload($row['id'], 'cancel'))->buttonStyle(ButtonStyle::borderless) : null,
                                )->padding(8)->background(Color::primary->opacity(0.04))->cornerRadius(8)),
                                Each($past, id: 'recordId')(fn(\AgcBrowser\BrowserDownloadRecord $rec) => HStack(spacing: 8)(
                                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                        Text(verbatim: $rec->name)->font(Font::system(13, Weight::medium))->lineLimit(1),
                                        Text(verbatim: $rec->status . ($rec->received > 0 ? ' · ' . DownloadStore::bytes($rec->received) : ''))->font(Font::caption)->foregroundStyle(Color::secondary),
                                    )->frame(maxWidth: INF, alignment: Alignment::leading),
                                    $rec->path !== '' && is_file($rec->path) ? Button('Reveal', action: fn() => $s->revealPastDownload($rec->recordId))->buttonStyle(ButtonStyle::borderless) : null,
                                )->padding(8)->background(Color::primary->opacity(0.03))->cornerRadius(8)),
                            ))->frame(maxWidth: INF, maxHeight: INF),
                    )->padding(12)->frame(maxWidth: INF, maxHeight: INF);
                })(),
            };
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::black->opacity(0.18))->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $s->closeLibrary())->id('library-dismiss'),
                HStack(spacing: 0)(
                    VStack(spacing: 12)(
                        Spacer(),
                        $railBtn('history', 'History', 'clock', 'clock.fill'),
                        $s->isPrivate() ? null : $railBtn('archive', 'Archive', 'archivebox', 'archivebox.fill'),
                        $s->isPrivate() ? null : $railBtn('spaces', 'Spaces', 'square.on.square', 'square.fill.on.square.fill'),
                        $railBtn('downloads', 'Downloads', 'arrow.down.circle', 'arrow.down.circle.fill'),
                        Spacer(),
                        Button(action: fn() => $s->closeLibrary(), label: Label('Close Library', systemImage: 'arrow.backward'))
                            ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Close Library'),
                    )->padding(Edge::vertical, 14)->frame(width: 104, height: max(200, $h - 16)),
                    Rectangle()->fill(Color::primary->opacity(0.08))->frame(width: 1, height: max(200, $h - 16)),
                    $libContent,
                )->frame(width: $libW, height: max(200, $h - 16))->background(Color::secondarySystemBackground)->cornerRadius(14)
                    ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                    ->shadow(Color::black->opacity(0.32), radius: 20, x: 4, y: 6)->padding(8)->id('library-overlay'),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () use ($s){ $s->closeLibrary(); return KeyPressResult::handled; });
    }

    public static function siteSettings(BrowserState $s): View
    {
            $ssHost = $s->currentHost();
            $ssZoom = (int)round(($s->tabs->active()['zoom'] ?? $s->savedZoomForHost($ssHost)) * 100);
            $ssPerms = $s->siteSettingsPermissions;
            $ssHasWeb = $s->activeView() !== null;
            $ssDevOpen = $s->isDevToolsOpened();
            $ssAdBinding = new \MyPHP\UI\Declarative\Binding(
                fn() => $s->isHostBlockingAds($ssHost),
                fn(bool $v) => $s->setHostBlockingAds($ssHost, $v),
            );
            $ssCard = VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 6)(
                    Image(systemName: $s->addressDisplay()['insecure'] ? 'lock.open.fill' : 'lock.fill')
                        ->font(Font::system(12, Weight::medium))->foregroundStyle($s->addressDisplay()['insecure'] ? Color::orange : Color::secondary),
                    Text(verbatim: $ssHost)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                    Spacer(),
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                HStack(spacing: 6)(
                    Text('Zoom')->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button(action: fn() => App::later(fn() => $s->zoom(-1)), label: Label('Zoom Out', systemImage: 'minus'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::bordered)->disabled($ssZoom <= 50),
                    Text(verbatim: $ssZoom . '%')->font(Font::system(12, Weight::medium))->foregroundStyle(Color::secondary)->frame(width: 44),
                    Button(action: fn() => App::later(fn() => $s->zoom(1)), label: Label('Zoom In', systemImage: 'plus'))
                        ->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::bordered)->disabled($ssZoom >= 200),
                    $ssZoom !== 100 ? Button('Reset', action: fn() => App::later(fn() => $s->zoom(0)))->buttonStyle(ButtonStyle::borderless)->font(Font::system(11, Weight::medium)) : null,
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                $s->isPrivate() ? null : Toggle('Block ads and trackers', isOn: $ssAdBinding)->disabled(!$s->adBlockerEnabled),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                    HStack()(
                        Text('Permissions')->font(Font::system(12, Weight::semibold)),
                        Spacer(),
                        $ssHasWeb ? Button('Reset', action: fn() => App::later(fn() => $s->resetSiteSettingsPermissions()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(11, Weight::medium)) : null,
                    ),
                    Each(['camera' => 'Camera', 'microphone' => 'Microphone', 'geolocation' => 'Location', 'notifications' => 'Notifications'])(fn(string $label, string $key) => HStack()(
                        Text($label)->font(Font::system(12))->foregroundStyle(Color::secondary),
                        Spacer(),
                        Text(verbatim: ucfirst($ssPerms[$key] ?? 'Ask'))->font(Font::system(12, Weight::medium)),
                    )),
                ),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                HStack(spacing: 8)(
                    $s->isPrivate() ? null : Button('Boost…', systemImage: 'paintbrush.pointed',
                        action: fn() => App::later(fn() => $s->openBoostEditor()))
                        ->buttonStyle(ButtonStyle::bordered),
                    Button($ssDevOpen ? 'Close Developer Tools' : 'Inspect / DevTools', systemImage: 'wrench.and.screwdriver',
                        action: fn() => App::later(function () use ($s): void { $s->closeSiteSettings(); $s->toggleDevTools(); }))
                        ->buttonStyle(ButtonStyle::bordered)->disabled(!$ssHasWeb),
                ),
                HStack(spacing: 8)(
                    Button('Cookies…', systemImage: 'key.viewfinder', action: fn() => App::later(fn() => $s->openCookieInspector()))->buttonStyle(ButtonStyle::borderless)->font(Font::system(12, Weight::medium)),
                    Spacer(),
                    Button('Clear Site Data…', role: ButtonRole::destructive,
                        action: fn() => App::later(function () use ($s): void { $s->closeSiteSettings(); App::go($s->clearCurrentSiteData(...)); }))
                        ->buttonStyle(ButtonStyle::borderless)->font(Font::system(12, Weight::medium))->disabled(!$ssHasWeb),
                ),
            )->padding(14)->frame(width: 280)->background(Color::secondarySystemBackground)->cornerRadius(14)
                ->overlay(RoundedRectangle(cornerRadius: 14)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)->id('site-settings-panel');
            return ZStack(alignment: Alignment::topLeading)(
                Rectangle()->fill(Color::clear)->frame(maxWidth: INF, maxHeight: INF)->onTapGesture(fn() => $s->closeSiteSettings())->id('site-settings-dismiss'),
                $ssCard->padding(Edge::leading, 12)->padding(Edge::top, 84),
            )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
                ->onKeyPress(KeyEquivalent::escape, function () use ($s){ $s->closeSiteSettings(); return KeyPressResult::handled; });
    }

    public static function tabSwitcher(BrowserState $s, mixed $folderTint): View
    {
                $swItems = $s->tabSwitcher['items'];
                $swIdx = $s->tabSwitcher['index'];
                return ZStack(alignment: Alignment::center)(
                    Rectangle()->fill(Color::black->opacity(0.18))->frame(maxWidth: INF, maxHeight: INF)
                        ->onTapGesture(fn() => $s->cancelTabSwitcher())->id('tab-switcher-dismiss'),
                    VStack(spacing: 10)(
                        HStack(spacing: 8)(
                            Each(array_keys($swItems))(function (int $i) use ($swItems, $swIdx, $folderTint) {
                                $tid = $swItems[$i];
                                $row = $s->tabs->items[$tid] ?? null;
                                if ($row === null) { return null; }
                                $sel = $i === $swIdx;
                                $host = (string)(parse_url($row['pendingUrl'] ?? $row['url'], PHP_URL_HOST) ?? '');
                                return VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                                    ZStack(alignment: Alignment::center)(
                                        RoundedRectangle(cornerRadius: 8)->fill(Color::primary->opacity(0.06))->frame(width: 144, height: 76),
                                        ($row['favicon'] !== null
                                            ? Image($row['favicon'])->resizable()->scaledToFit()->frame(width: 28, height: 28)
                                            : Image(systemName: 'globe')->font(Font::system(24, Weight::regular))->foregroundStyle(Color::secondary)),
                                    ),
                                    HStack(spacing: 6)(
                                        ($row['favicon'] !== null
                                            ? Image($row['favicon'])->resizable()->scaledToFit()->frame(width: 14, height: 14)
                                            : Image(systemName: 'globe')->font(Font::system(12))->foregroundStyle(Color::secondary)),
                                        VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                            Text(verbatim: $s->tabLabel($row))->font(Font::system(12, Weight::semibold))->lineLimit(1),
                                            $host !== '' ? Text(verbatim: $host)->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1) : null,
                                        ),
                                    ),
                                )->padding(8)->frame(width: 160)->background($sel ? Color::primary->opacity(0.12) : Color::clear)->cornerRadius(12)
                                    ->overlay(RoundedRectangle(cornerRadius: 12)->stroke($sel ? $folderTint : Color::primary->opacity(0.08), $sel ? 2 : 1)->allowsHitTesting(false))
                                    ->onTapGesture(fn() => $s->commitTabSwitcher($tid))->id('switcher-tile-' . $tid);
                            }),
                        ),
                        HStack(spacing: 12)(
                            Button('Cancel', action: fn() => $s->cancelTabSwitcher())->buttonStyle(ButtonStyle::bordered),
                            Button('Switch Tab', action: fn() => $s->commitTabSwitcher())->buttonStyle(ButtonStyle::borderedProminent),
                        ),
                    )->padding(14)->background(Color::secondarySystemBackground)->cornerRadius(16)
                        ->overlay(RoundedRectangle(cornerRadius: 16)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                        ->shadow(Color::black->opacity(0.32), radius: 20, y: 10)->id('tab-switcher-overlay'),
                )->frame(maxWidth: INF, maxHeight: INF)
                    ->onKeyPress(KeyEquivalent::escape, function () use ($s){ $s->cancelTabSwitcher(); return KeyPressResult::handled; })
                    ->onKeyPress(KeyEquivalent::return, function () use ($s) { $s->commitTabSwitcher(); return KeyPressResult::handled; });
    }
}
