<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonRole;
use ButtonStyle;
use Color;
use Edge;
use Font;
use HorizontalAlignment;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use Weight;

/** Standalone modal/floating overlay panels extracted from view.php to keep main view closure compact and JIT-safe. */
final class BrowserOverlays
{
    public static function modalOverlay(
        BrowserState $s,
        float $w,
        float $h,
        mixed $folderTint,
        bool $sidebarVisible,
        float $sidebarWidth,
    ): ?View {
        if ($s->addressPanelVisible()) {
            return null;
        }
        if ($s->activeExtensionPopup !== null) {
            return self::extensionPopup($s, $folderTint);
        }
        if ($s->lookupResult !== null) {
            return self::lookupPanel($s, $w, $folderTint);
        }
        if ($s->organizePreview !== null) {
            return self::organizePreview($s, $folderTint);
        }
        if ($s->cookieInspectorVisible && $s->currentHost() !== '') {
            return self::cookieInspector($s);
        }
        if ($s->privacyCleanupVisible) {
            return self::privacyCleanup($s, $folderTint);
        }
        if ($s->linkPreview !== null) {
            return self::linkPreview($s, $folderTint, $sidebarVisible, $sidebarWidth);
        }
        if ($s->pendingExtensionConsent !== null) {
            return self::extensionConsent($s, $folderTint);
        }
        if ($s->aiSidebarVisible && $s->aiAssistantEnabled && !$s->isPrivate()) {
            return self::aiSidebar($s, $h, $folderTint);
        }
        if ($s->boostEditorVisible) {
            return self::boostEditor($s);
        }
        return null;
    }

    private static function extensionPopup(BrowserState $s, mixed $folderTint): View
    {
        $ep = $s->activeExtensionPopup;
        return ZStack(alignment: Alignment::topLeading)(
            Rectangle()
                ->fill(Color::clear)
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->closeExtensionPopup())
                ->id('ext-popup-dismiss'),
            VStack(spacing: 0)(
                HStack(spacing: 8)(
                    Image(systemName: 'puzzlepiece.extension.fill')
                        ->font(Font::system(12))
                        ->foregroundStyle($folderTint),
                    Text(verbatim: $ep['name'])->font(Font::system(13, Weight::semibold))->lineLimit(1),
                    Spacer(),
                    Button(
                        action: fn() => $s->closeExtensionPopup(),
                        label: Label('Close Extension Popup', systemImage: 'xmark'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                )
                    ->padding(Edge::horizontal, 12)
                    ->frame(height: 36)
                    ->background(Color::secondarySystemBackground),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                $ep['view'] !== null
                    ? WebView($ep['view'])->frame(width: 360, height: 400)->id('ext-popup-web')
                    : VStack(spacing: 8)(Spacer(), Text(verbatim: $ep['name'])->font(Font::headline), Spacer())
                        ->frame(width: 360, height: 220)
                        ->background(Color::systemBackground),
            )
                ->frame(width: 360)
                ->background(Color::systemBackground)
                ->cornerRadius(14)
                ->overlay(
                    RoundedRectangle(cornerRadius: 14)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.32), radius: 18, y: 6)
                ->padding(Edge::leading, 12)
                ->padding(Edge::top, 84)
                ->id('extension-popup-panel'),
        )
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->closeExtensionPopup();
                return KeyPressResult::handled;
            });
    }

    private static function lookupPanel(BrowserState $s, float $w, mixed $folderTint): View
    {
        $lu = $s->lookupResult;
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black->opacity(0.3))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->dismissLookItUp())
                ->id('lookup-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 8)(
                    Image(systemName: 'sparkle.magnifyingglass')->font(Font::system(18))->foregroundStyle($folderTint),
                    Text('Look It Up · {query}', query: $lu['query'])->font(Font::headline)->lineLimit(1),
                    Spacer(),
                    Button(
                        action: fn() => $s->dismissLookItUp(),
                        label: Label('Close Look It Up', systemImage: 'xmark'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                ),
                ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                    Text(verbatim: $lu['summary'])->font(Font::system(13)),
                    $lu['sources'] === []
                        ? null
                        : Text('Sources')->font(Font::system(12, Weight::semibold))->foregroundStyle(Color::secondary),
                    Each($lu['sources'], id: 'url')(
                        fn(array $src) => HStack(spacing: 8)(
                            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                Text(verbatim: $src['title'])->font(Font::system(12, Weight::semibold))->lineLimit(1),
                                Text(verbatim: $src['host'])
                                    ->font(Font::caption)
                                    ->foregroundStyle(Color::secondary)
                                    ->lineLimit(1),
                            )->frame(maxWidth: INF, alignment: Alignment::leading),
                            Button('Peek', action: fn() => App::later(function () use ($s, $src): void {
                                $s->dismissLookItUp();
                                $s->openPeek($src['url'], $src['title']);
                            }))->buttonStyle(ButtonStyle::bordered),
                            Button('Open', action: fn() => App::later(function () use ($s, $src): void {
                                $s->dismissLookItUp();
                                $s->openTab($src['url'], true);
                            }))->buttonStyle(ButtonStyle::borderedProminent),
                        )
                            ->padding(8)
                            ->background(Color::primary->opacity(0.04))
                            ->cornerRadius(10),
                    ),
                ))
                    ->frame(maxHeight: 420),
            )
                ->padding(18)
                ->frame(width: min(640, max(360, $w - 48)))
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(16)
                ->overlay(
                    RoundedRectangle(cornerRadius: 16)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.38), radius: 22, y: 10)
                ->id('lookup-panel'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->dismissLookItUp();
                return KeyPressResult::handled;
            });
    }

    private static function organizePreview(BrowserState $s, mixed $folderTint): View
    {
        $op = $s->organizePreview;
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black->opacity(0.3))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->cancelOrganizePreview())
                ->id('organize-preview-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 8)(
                    Image(systemName: 'sparkles')->font(Font::system(18))->foregroundStyle($folderTint),
                    Text('Organize Tabs Preview')->font(Font::headline),
                ),
                $op['duplicates'] === []
                    ? null
                    : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Text(
                            '{n, plural, one {Close # duplicate tab:} other {Close # duplicate tabs:}}',
                            n: count($op['duplicates']),
                        )->font(Font::system(12, Weight::semibold)),
                        Each($op['duplicates'], id: 'id')(
                            fn(array $d) => Text(verbatim: '• ' . $d['title'])
                                ->font(Font::caption)
                                ->foregroundStyle(Color::secondary)
                                ->lineLimit(1),
                        ),
                    ),
                $op['groups'] === []
                    ? null
                    : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Text(
                            '{n, plural, one {Group into # folder:} other {Group into # folders:}}',
                            n: count($op['groups']),
                        )->font(Font::system(12, Weight::semibold)),
                        Each($op['groups'], id: 'domain')(
                            fn(array $g) => Text(
                                '• {name} ({n, plural, one {# tab} other {# tabs}})',
                                name: $g['name'],
                                n: count($g['tabs']),
                            )
                                ->font(Font::caption)
                                ->foregroundStyle(Color::secondary),
                        ),
                    ),
                HStack(spacing: 8)(
                    Spacer(),
                    Button('Cancel', action: fn() => $s->cancelOrganizePreview())->buttonStyle(ButtonStyle::bordered),
                    Button('Apply Organization', action: fn() => App::later(
                        fn() => $s->applyOrganizePreview(),
                    ))->buttonStyle(ButtonStyle::borderedProminent),
                ),
            )
                ->padding(18)
                ->frame(width: 400)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(16)
                ->overlay(
                    RoundedRectangle(cornerRadius: 16)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.35), radius: 22, y: 10)
                ->id('organize-preview-sheet'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->cancelOrganizePreview();
                return KeyPressResult::handled;
            });
    }

    private static function cookieInspector(BrowserState $s): View
    {
        $ciHost = $s->currentHost();
        return ZStack(alignment: Alignment::topLeading)(
            Rectangle()
                ->fill(Color::clear)
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->closeCookieInspector())
                ->id('cookie-inspector-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                HStack(spacing: 6)(
                    Image(systemName: 'key.viewfinder')->font(Font::system(13, Weight::semibold)),
                    Text('Cookies · {host}', host: $ciHost)->font(Font::system(13, Weight::semibold))->lineLimit(1),
                    Spacer(),
                    Button(
                        action: fn() => $s->closeCookieInspector(),
                        label: Label('Close Cookie Inspector', systemImage: 'xmark'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                ),
                $s->inspectedCookies === []
                    ? Text('No visited cookies loaded yet. Delete by name or click Refresh.')
                        ->font(Font::caption)
                        ->foregroundStyle(Color::secondary)
                    : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Each($s->inspectedCookies)(
                            fn(array $c) => HStack(spacing: 6)(
                                VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                                    Text(verbatim: (string) $c['name'])
                                        ->font(Font::system(12, Weight::medium))
                                        ->lineLimit(1),
                                    Text(
                                        verbatim: (string) $c['domain']
                                        . ($c['secure'] ?? false ? ' · Secure' : '')
                                        . ($c['httponly'] ?? false ? ' · HttpOnly' : ''),
                                    )
                                        ->font(Font::caption)
                                        ->foregroundStyle(Color::secondary)
                                        ->lineLimit(1),
                                )->frame(maxWidth: INF, alignment: Alignment::leading),
                                Button(action: fn() => App::later(fn() => $s->deleteNamedSiteCookie(
                                    (string) $c['name'],
                                )), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(
                                    ButtonStyle::borderless,
                                ),
                            )
                                ->padding(Edge::horizontal, 6)
                                ->padding(Edge::vertical, 4)
                                ->background(Color::primary->opacity(0.04))
                                ->cornerRadius(6),
                        ),
                    ))
                        ->frame(maxHeight: 160),
                HStack(spacing: 6)(
                    TextField('Cookie name (e.g. _ga)', text: $s->deleteCookieNameDraft)
                        ->labelsHidden()
                        ->frame(maxWidth: INF),
                    Button(
                        'Delete',
                        role: ButtonRole::destructive,
                        action: fn() => App::later(fn() => $s->deleteNamedSiteCookie($s->deleteCookieNameDraft)),
                    )
                        ->buttonStyle(ButtonStyle::bordered)
                        ->disabled(trim($s->deleteCookieNameDraft) === ''),
                ),
                HStack(spacing: 8)(
                    Button('Refresh', action: fn() => App::later(fn() => $s->refreshSiteCookies()))->buttonStyle(
                        ButtonStyle::borderless,
                    ),
                    Button('Clear All', role: ButtonRole::destructive, action: fn() => App::later(
                        fn() => $s->clearCookies(true),
                    ))->buttonStyle(ButtonStyle::borderless),
                    Spacer(),
                    Button('Done', action: fn() => $s->closeCookieInspector())->buttonStyle(
                        ButtonStyle::borderedProminent,
                    ),
                ),
            )
                ->padding(14)
                ->frame(width: 310)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(14)
                ->overlay(
                    RoundedRectangle(cornerRadius: 14)
                        ->stroke(Color::primary->opacity(0.12), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)
                ->padding(Edge::leading, 12)
                ->padding(Edge::top, 84)
                ->id('cookie-inspector-panel'),
        )
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->closeCookieInspector();
                return KeyPressResult::handled;
            });
    }

    private static function privacyCleanup(BrowserState $s, mixed $folderTint): View
    {
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black->opacity(0.3))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->privacyCleanupVisible = false)
                ->id('privacy-cleanup-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 8)(
                    Image(systemName: 'checkmark.shield.fill')->font(Font::system(20))->foregroundStyle($folderTint),
                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                        Text('Privacy Cleanup')->font(Font::headline),
                        Text('Choose what to clear. Spaces, Favorites and Pinned tabs are kept.')
                            ->font(Font::caption)
                            ->foregroundStyle(Color::secondary),
                    ),
                ),
                $s->isPrivate() ? null : Toggle('Browsing History', isOn: $s->cleanupHistory),
                $s->isPrivate() ? null : Toggle('Tab Archive', isOn: $s->cleanupArchive),
                $s->isPrivate() ? null : Toggle('Download History', isOn: $s->cleanupDownloads),
                Toggle('Favicon Cache', isOn: $s->cleanupFavicons),
                Toggle('All Cookies in Current Profile', isOn: $s->cleanupCookies),
                Picker('Time Range', selection: $s->cleanupRange)(
                    ...array_map(
                        static fn(string $k, string $lbl) => Text($lbl)->tag($k),
                        array_keys(BrowserState::CLEANUP_RANGES),
                        BrowserState::CLEANUP_RANGES,
                    ),
                ),
                HStack(spacing: 8)(
                    Spacer(),
                    Button('Cancel', action: fn() => $s->privacyCleanupVisible = false)->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                    Button('Clean Selected', role: ButtonRole::destructive, action: fn() => App::later(
                        fn() => $s->runPrivacyCleanup(),
                    ))->buttonStyle(ButtonStyle::borderedProminent),
                ),
            )
                ->padding(18)
                ->frame(width: 380)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(16)
                ->overlay(
                    RoundedRectangle(cornerRadius: 16)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.35), radius: 22, y: 10)
                ->id('privacy-cleanup-sheet'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->privacyCleanupVisible = false;
                return KeyPressResult::handled;
            });
    }

    private static function linkPreview(
        BrowserState $s,
        mixed $folderTint,
        bool $sidebarVisible,
        float $sidebarWidth,
    ): View {
        $lp = $s->linkPreview;
        return ZStack(alignment: Alignment::bottomLeading)(
            Rectangle()
                ->fill(Color::clear)
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->dismissLinkPreview())
                ->id('link-preview-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                HStack(spacing: 6)(
                    Image(systemName: 'link')->font(Font::system(11, Weight::semibold))->foregroundStyle($folderTint),
                    Text(verbatim: $lp['host'])->font(Font::caption)->foregroundStyle(Color::secondary)->lineLimit(1),
                    Spacer(),
                    Button(
                        action: fn() => $s->dismissLinkPreview(),
                        label: Label('Close Preview', systemImage: 'xmark'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                ),
                Text(verbatim: $lp['title'])->font(Font::system(13, Weight::semibold))->lineLimit(2),
                Text(verbatim: $lp['summary'])->font(Font::system(12))->foregroundStyle(Color::secondary)->lineLimit(3),
                HStack(spacing: 8)(
                    Button('Open in Peek', action: fn() => App::later(
                        fn() => $s->openLinkPreviewInPeek(),
                    ))->buttonStyle(ButtonStyle::bordered),
                    Button('Open Tab', action: fn() => App::later(fn() => $s->openLinkPreviewInTab()))->buttonStyle(
                        ButtonStyle::borderedProminent,
                    ),
                ),
            )
                ->padding(14)
                ->frame(width: 340)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(14)
                ->overlay(
                    RoundedRectangle(cornerRadius: 14)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.32), radius: 18, y: 6)
                ->padding(Edge::leading, $sidebarVisible ? $sidebarWidth + 16 : 16)
                ->padding(Edge::bottom, 20)
                ->id('link-preview-card'),
        )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::bottomLeading);
    }

    private static function extensionConsent(BrowserState $s, mixed $folderTint): View
    {
        $ec = $s->pendingExtensionConsent;
        $lines = $ec['consentLines'];
        return ZStack(alignment: Alignment::center)(
            Rectangle()
                ->fill(Color::black->opacity(0.32))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->cancelInstallExtension())
                ->id('ext-consent-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 10)(
                    Image(systemName: 'puzzlepiece.extension.fill')
                        ->font(Font::system(22))
                        ->foregroundStyle($folderTint),
                    VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                        Text('Add "{name}"?', name: $ec['name'])->font(Font::headline),
                        Text(
                            'Version {version} · Manifest V{manifest}',
                            version: (string) $ec['version'],
                            manifest: (string) $ec['manifestVersion'],
                        )
                            ->font(Font::caption)
                            ->foregroundStyle(Color::secondary),
                    ),
                ),
                $ec['description'] !== ''
                    ? Text(verbatim: $ec['description'])->font(Font::system(12))->foregroundStyle(Color::secondary)
                    : null,
                Text('This extension requests permission to:')->font(Font::system(12, Weight::semibold)),
                $lines === []
                    ? Text('No special permissions requested.')->font(Font::caption)->foregroundStyle(Color::secondary)
                    : VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        Each($lines)(fn(string $line) => HStack(spacing: 6)(
                            Image(systemName: 'exclamationmark.shield')
                                ->font(Font::system(11))
                                ->foregroundStyle(Color::orange),
                            Text(verbatim: $line)->font(Font::system(12)),
                        )),
                    ),
                HStack(spacing: 8)(
                    Spacer(),
                    Button('Cancel', action: fn() => $s->cancelInstallExtension())->buttonStyle(ButtonStyle::bordered),
                    Button('Install Extension', action: fn() => App::later(
                        fn() => $s->confirmInstallExtension(),
                    ))->buttonStyle(ButtonStyle::borderedProminent),
                ),
            )
                ->padding(18)
                ->frame(width: 420)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(16)
                ->overlay(
                    RoundedRectangle(cornerRadius: 16)
                        ->stroke(Color::primary->opacity(0.14), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.38), radius: 22, y: 10)
                ->id('extension-consent-sheet'),
        )
            ->frame(maxWidth: INF, maxHeight: INF)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->cancelInstallExtension();
                return KeyPressResult::handled;
            });
    }

    private static function aiSidebar(BrowserState $s, float $h, mixed $folderTint): View
    {
        return ZStack(alignment: Alignment::topTrailing)(
            VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                HStack(spacing: 8)(
                    Image(systemName: 'sparkles')
                        ->font(Font::system(13, Weight::semibold))
                        ->foregroundStyle($folderTint),
                    Text('AI Assistant')->font(Font::system(13, Weight::semibold)),
                    Spacer(),
                    $s->aiMessages !== []
                        ? Button('Clear', action: fn() => $s->clearAiChat())
                            ->buttonStyle(ButtonStyle::borderless)
                            ->font(Font::system(11))
                        : null,
                    Button(
                        action: fn() => $s->toggleAiSidebar(),
                        label: Label('Close AI Assistant', systemImage: 'xmark'),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless),
                )
                    ->padding(Edge::horizontal, 12)
                    ->padding(Edge::top, 10),
                Rectangle()->fill(Color::primary->opacity(0.08))->frame(maxWidth: INF, height: 1),
                $s->aiMessages === []
                    ? ContentUnavailableView(
                        'Ask AGC Assistant',
                        systemImage: 'sparkles',
                        description: 'Ask about the current page or anything else.',
                    )->frame(maxWidth: INF, maxHeight: INF)
                    : ScrollView()(
                        VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                            Each($s->aiMessages, id: 'id')(
                                fn(array $m) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                                    Text($m['role'] === 'user' ? 'You' : 'Assistant')
                                        ->font(Font::caption)
                                        ->foregroundStyle(Color::secondary),
                                    Text(verbatim: $m['content'])->font(Font::system(12)),
                                )
                                    ->padding(8)
                                    ->frame(maxWidth: INF, alignment: Alignment::leading)
                                    ->background(Color::primary->opacity($m['role'] === 'user' ? 0.08 : 0.03))
                                    ->cornerRadius(10),
                            ),
                        )
                            ->padding(Edge::horizontal, 12),
                    )
                        ->frame(maxWidth: INF, maxHeight: INF),
                HStack(spacing: 6)(
                    TextField('Ask a question…', text: $s->aiDraft)
                        ->labelsHidden()
                        ->frame(maxWidth: INF)
                        ->onSubmit(fn() => App::later(fn() => $s->sendAiMessage())),
                    Button('Send', action: fn() => App::later(fn() => $s->sendAiMessage()))
                        ->buttonStyle(ButtonStyle::borderedProminent)
                        ->disabled($s->aiLoading || trim($s->aiDraft) === ''),
                )->padding(10),
            )
                ->frame(width: 320, height: max(220, $h - 16))
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(14)
                ->overlay(
                    RoundedRectangle(cornerRadius: 14)
                        ->stroke(Color::primary->opacity(0.12), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.28), radius: 18, x: -4, y: 4)
                ->padding(8)
                ->id('ai-sidebar-panel'),
        )
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topTrailing);
    }

    private static function boostEditor(BrowserState $s): View
    {
        $bFontBinding = new \MyPHP\UI\Declarative\Binding(
            fn() => $s->boostDraftFont,
            fn(string $v) => $s->boostDraftFont = $v,
        );
        $bEnabledBinding = new \MyPHP\UI\Declarative\Binding(
            fn() => $s->boostDraftEnabled,
            fn(bool $v) => $s->boostDraftEnabled = $v,
        );
        return ZStack(alignment: Alignment::topLeading)(
            Rectangle()
                ->fill(Color::clear)
                ->frame(maxWidth: INF, maxHeight: INF)
                ->onTapGesture(fn() => $s->closeBoostEditor())
                ->id('boost-dismiss'),
            VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                HStack()(
                    Image(systemName: 'paintbrush.pointed')->font(Font::system(13, Weight::semibold)),
                    Text('Boost · {host}', host: $s->boostDraftHost)
                        ->font(Font::system(13, Weight::semibold))
                        ->lineLimit(1),
                    Spacer(),
                    Toggle('On', isOn: $bEnabledBinding)->labelsHidden(),
                ),
                Picker('Font', selection: $bFontBinding)(
                    ...array_map(
                        static fn(string $f, string $lbl) => Text($lbl)->tag($f),
                        array_keys(BrowserBoosts::FONT_FAMILIES),
                        BrowserBoosts::FONT_FAMILIES,
                    ),
                ),
                HStack(spacing: 6)(
                    Text('Size')->font(Font::system(12)),
                    Spacer(),
                    Button('-', action: fn() => $s->boostDraftScale = max(75, $s->boostDraftScale - 5))->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                    Text(verbatim: $s->boostDraftScale . '%')->font(Font::system(12))->frame(width: 44),
                    Button('+', action: fn() => $s->boostDraftScale = min(150, $s->boostDraftScale + 5))->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                ),
                Text('Hidden Elements (Zap Selectors)')
                    ->font(Font::system(11, Weight::semibold))
                    ->foregroundStyle(Color::secondary),
                Each($s->boostDraftZaps)(fn(string $sel) => HStack(spacing: 6)(
                    Text(verbatim: $sel)
                        ->font(Font::caption)
                        ->lineLimit(1)
                        ->frame(maxWidth: INF, alignment: Alignment::leading),
                    Button(action: fn() => $s->removeBoostZap(
                        $sel,
                    ), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                )),
                HStack(spacing: 6)(
                    TextField('.promo-banner', text: $s->boostDraftZapInput)->labelsHidden()->frame(maxWidth: INF),
                    Button('Add', action: fn() => $s->addBoostZap($s->boostDraftZapInput))->buttonStyle(
                        ButtonStyle::bordered,
                    ),
                    Button('Pick on Page', action: fn() => App::later(fn() => $s->startInteractiveZap()))
                        ->buttonStyle(ButtonStyle::bordered)
                        ->disabled($s->activeView() === null),
                ),
                Text('Custom CSS')->font(Font::system(11, Weight::semibold))->foregroundStyle(Color::secondary),
                TextField('body { ... }', text: $s->boostDraftCss)->labelsHidden()->frame(maxWidth: INF),
                HStack(spacing: 6)(
                    Button('Copy JSON', action: fn() => $s->exportBoostJson())
                        ->buttonStyle(ButtonStyle::borderless)
                        ->font(Font::caption),
                    Spacer(),
                    $s->boostDraftId !== ''
                        ? Button(
                            'Delete',
                            role: ButtonRole::destructive,
                            action: fn() => $s->deleteBoost($s->boostDraftId),
                        )->buttonStyle(ButtonStyle::borderless)
                        : null,
                    Button('Cancel', action: fn() => $s->closeBoostEditor())->buttonStyle(ButtonStyle::bordered),
                    Button('Save Boost', action: fn() => $s->saveBoostDraft())->buttonStyle(
                        ButtonStyle::borderedProminent,
                    ),
                ),
            )
                ->padding(14)
                ->frame(width: 300)
                ->background(Color::secondarySystemBackground)
                ->cornerRadius(14)
                ->overlay(
                    RoundedRectangle(cornerRadius: 14)
                        ->stroke(Color::primary->opacity(0.12), 1)
                        ->allowsHitTesting(false),
                )
                ->shadow(Color::black->opacity(0.28), radius: 16, y: 6)
                ->padding(Edge::leading, 12)
                ->padding(Edge::top, 84)
                ->id('boost-editor-panel'),
        )
            ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->closeBoostEditor();
                return KeyPressResult::handled;
            });
    }
}
