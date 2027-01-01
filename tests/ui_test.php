<?php

declare(strict_types=1);

ini_set('memory_limit', '256M');

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
\MyPHP\App::setLocale('en'); // the checks read the browser's English, whatever language the machine speaks

use AgcBrowser\{
    BrowserApplication,
    BrowserProfiles,
    BrowserState,
    BrowserTabs,
    DownloadStore,
    FaviconCache,
    FindState,
    NavigationInput
};
use MyPHP\{DownloadProgress, DownloadStatus, FindResult};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

$flatSource = static fn(string $path): string => (string) preg_replace(
    ['/\s+/', '/\(\s+/', '/\s+\)/', '/\)\s*->/', '/,\s*\)/'],
    [' ', '(', ')', ')->', ')'],
    (string) file_get_contents($path),
);

// Existing M1 profile catalog receives the new space table additively.
$legacyFile = tempnam(sys_get_temp_dir(), 'agc-legacy-profile-');
$legacyContext = new \MyPHP\Data\ModelContext(new \MyPHP\Data\ModelContainer(
    for: [\AgcBrowser\BrowserProfileRecord::class],
    configuration: new \MyPHP\Data\ModelConfiguration(url: $legacyFile),
));
$legacyId = \MyPHP\Plugins\Chromium\Profile::newId();
$legacyContext->insert(new \AgcBrowser\BrowserProfileRecord($legacyId, 'Existing Profile'));
$legacyContext->save();
unset($legacyContext);
$upgraded = BrowserProfiles::open($legacyFile);
same(
    ['Existing Profile', 'Personal', null],
    [$upgraded->name($legacyId), $upgraded->spaces()->active()->name, $upgraded->spaces()->active()->profileId],
    'M1 profile metadata retained by additive space schema',
);
$oldSpaceId = $upgraded->spaces()->selection;
unset($upgraded);
// Remove only the new theme columns from the isolated fixture to reproduce
// the immediately preceding Space schema, including its existing row.
$db = \MyPHP\Plugins\Sqlite\Sqlite::open($legacyFile);
$table = \MyPHP\Data\Schema::of(\AgcBrowser\BrowserSpaceRecord::class)->table;
foreach ([
    'themeX',
    'themeY',
    'themeIntensity',
    'themeColors',
    'themeComplementary',
    'themeTone',
    'themeGrain',
    'themeTexture',
] as $column) {
    $db->execute('ALTER TABLE "' . $table . '" DROP COLUMN "' . $column . '"');
}
$db->close();
unset($db);
$upgraded = BrowserProfiles::open($legacyFile);
same(
    [$oldSpaceId, null, 260.0],
    [$upgraded->spaces()->selection, $upgraded->spaces()->active()->theme(), $upgraded->sidebarWidth()],
    'previous Space table upgrades additively without replacing identity or applying theme',
);
unset($upgraded);
unlink($legacyFile);

// Named profile identities persist independently from their display names;
// tabs inherit the active store, not the currently displayed site URL.
$profileFile = tempnam(sys_get_temp_dir(), 'agc-profiles-');
$profiles = BrowserProfiles::open($profileFile);
$work = $profiles->create('Work');
$personal = $profiles->create('Personal');
check($work !== $personal && \MyPHP\Plugins\Chromium\Profile::validId($work), 'opaque distinct profile IDs');
$profiles->rename($work, 'Office');
$loadedProfiles = BrowserProfiles::open($profileFile);
same(
    ['Office', 'Personal', 'Default'],
    [$loadedProfiles->name($work), $loadedProfiles->name($personal), $loadedProfiles->name(null)],
    'profile names persist with unchanged stable IDs',
);
foreach (['', 'default', 'office'] as $invalidName) {
    $refused = false;
    try {
        $loadedProfiles->create($invalidName);
    } catch (InvalidArgumentException) {
        $refused = true;
    }
    check($refused, 'invalid or duplicate profile name refused');
}
$modelTab = static function (BrowserState $state, string $url = 'https://example.com/'): string {
    $id = $state->tabs->add($url, true, $state->activeProfile(), $state->spaces->selection);
    $state->selectionChanged();
    return $id;
};
$profileState = new BrowserState($loadedProfiles);
$defaultSpace = $profileState->spaces->selection;
$defaultTab = $modelTab($profileState);
same('Personal', $profileState->spaceName(), 'existing default profile migrates to the initial Personal space');
$profileState->switchProfile($work);
$workSpace = $profileState->spaces->selection;
$workTab = $modelTab($profileState);
$profileState->openTab();
check(
    $profileState->draftNewTab && count($profileState->visibleTabs()) === 1,
    'New Tab starts a draft without a placeholder row',
);
$workSecond = $modelTab($profileState);
same(
    [$work, $workSpace],
    [$profileState->tabs->active()['profileId'], $profileState->tabs->active()['spaceId']],
    'Cmd+T inherits selected space and profile',
);
same('Office', $profileState->spaceName(), 'profile menu creates first matching space');
same([$workTab, $workSecond], array_column($profileState->visibleTabs(), 'id'), 'only active space tabs visible');
$profileState->switchSpace($defaultSpace);
same($defaultTab, $profileState->tabs->selection, 'space restores its own selected tab');
$profileState->openTab();
$defaultSecond = $modelTab($profileState);
same(null, $profileState->tabs->active()['profileId'], 'new default tab stays default');
$shared = $profileState->spaces->create('Research', null);
$profileState->switchSpace($shared);
check(
    $profileState->activeProfile() === null && $profileState->visibleTabs() === [],
    'new shared-profile space has no placeholder tab',
);
$modelTab($profileState);
check(count($profileState->visibleTabs()) === 1, 'two spaces can share profile but have separate tab sets');
$profileState->switchSpace($workSpace);
same($workSecond, $profileState->tabs->selection, 'space switch restores its own last selection');
$profileState->spaces->rename($workSpace, 'Office Space');
$profileState->setSpaceIcon($workSpace, 'briefcase');
$restoredSpaces = BrowserProfiles::open($profileFile)->spaces();
same(
    [$workSpace, 'Office Space', $work, 'briefcase'],
    [
        $restoredSpaces->selection,
        $restoredSpaces->active()->name,
        $restoredSpaces->active()->profileId,
        $restoredSpaces->active()->icon,
    ],
    'space stable ID/name/profile/icon and active selection persist',
);
$profileState->switchSpace($defaultSpace);
same($defaultSecond, $profileState->tabs->selection, 'default space remembers second tab');
$deletedSaved = $profileState->saved->create(
    $shared,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://example.org/',
    'Research Pin',
);
$profileState->removeConfirmedSpace($shared);
check(!isset($profileState->saved->items[$deletedSaved]), 'space deletion also removes its saved destinations');
check(
    !isset($profileState->spaces->items[$shared])
    && !array_any($profileState->tabs->items, fn(array $t) => $t['spaceId'] === $shared),
    'delete space closes only its tabs and keeps shared profile',
);
$refused = false;
try {
    $profileState->tabs->update($workTab, ['profileId' => $personal]);
} catch (LogicException) {
    $refused = true;
}
check($refused && $profileState->tabs->items[$workTab]['profileId'] === $work, 'tab profile ownership is immutable');
check(
    FaviconCache::scoped($work, 'https://example.com:443') !== FaviconCache::scoped(
        $personal,
        'https://example.com:443',
    ),
    'favicon cache keys include the profile',
);
$profileMenu = $profileState->profileMenu();
same('Default', $profileMenu[0]->label, 'native profile menu retains the original default');
check($profileMenu[0]->checked && count($profileMenu) === 9, 'menu lists independent persisted profiles and actions');
same(
    ['Office', 'Personal'],
    array_map(fn($item) => $item->label, $profileMenu[8]->submenu),
    'only named profiles appear in destructive delete menu',
);
$profileUI = new Headless(Content::file(__DIR__ . '/../view.php', $profileState)->view, 1120, 760);
$profileUI->frame(2);
$profileState->switchSpace($workSpace);
$profileUI->frame(3);
check(
    $profileUI->byText('Office Space') !== null && $profileUI->byText('New Tab') !== null,
    'Nook-style active space heading and New Tab appear in sidebar',
);
$profileUI->hover(...$profileUI->middle($profileUI->byText('Office Space')));
$profileUI->frame(2);
check(
    $profileState->spaceHeaderHovered && $profileUI->byLabel('Space Actions') !== null,
    'space heading reveals actions on hover',
);
$profileUI->rightClick(...$profileUI->middle($profileUI->byText('Office Space')));
$profileUI->frame(2);
same(
    ['New Folder', 'Edit Theme Color…', 'Rename Space…', 'Move to', 'Space Icon', 'Delete Space…'],
    $profileUI->menuLabels(),
    'secondary click offers the full Space Actions menu',
);
$profileUI->closeMenu();
$addressNode = $profileUI->byLabel('Address');
check($addressNode !== null && $profileUI->rect($addressNode)[0] < 220, 'address field is placed in the sidebar');
$dock = $profileUI->byLabel('Personal');
check(
    $dock !== null && $profileUI->rect($dock)[1] > 680 && $profileUI->rect($dock)[0] < 220,
    'space switcher sits in the bottom sidebar dock',
);
$profileState->switchSpace($defaultSpace);
$profileUI->frame(2);
$profileState->tabs->titleChanged($defaultSecond, 'Favorite Example');
$profileState->pinTab($defaultSecond, \AgcBrowser\BrowserSavedItems::FAVORITE);
$favoriteId = $profileState->tabs->items[$defaultSecond]['savedId'];
$profileState->tabs->titleChanged($defaultTab, 'Pinned Example');
$profileState->pinTab($defaultTab, \AgcBrowser\BrowserSavedItems::PINNED);
$pinnedId = $profileState->tabs->items[$defaultTab]['savedId'];
$profileUI->frame(3);
check(
    $profileState->visibleTabs() === []
    && $profileUI->byLabel('Favorite Example') !== null
    && $profileUI->byText('Pinned Example') !== null,
    'real favorite tile and pinned row replace ordinary tab duplicates',
);
$reloadedSaved = BrowserProfiles::open($profileFile)->savedItems();
same(
    ['Favorite Example', 'Pinned Example'],
    [$reloadedSaved->get($favoriteId)->title, $reloadedSaved->get($pinnedId)->title],
    'favorite and pinned IDs persist',
);
$profileState->openSaved($favoriteId);
same($defaultSecond, $profileState->tabs->selection, 'opening live favorite reuses existing tab');
$profileState->closeTab($defaultTab);
check(
    isset($profileState->saved->items[$pinnedId]) && $profileState->savedTag($pinnedId) === 'saved:' . $pinnedId,
    'closing pinned page retains saved row',
);
$profileState->removeSaved($favoriteId);
same(null, $profileState->tabs->items[$defaultSecond]['savedId'], 'remove favorite keeps its live ordinary tab');
$blocked = false;
try {
    $loadedProfiles->applyNamedResetResult(
        new \MyPHP\Plugins\Chromium\NamedProfileResetResult(
            $work,
            \MyPHP\Plugins\Chromium\Profile::newId(),
            true,
            true,
        ),
    );
} catch (RuntimeException) {
    $blocked = true;
}
check(
    $blocked && $loadedProfiles->name($work) === 'Office',
    'profile identity cannot be deleted while a space references it',
);
$operation = \MyPHP\Plugins\Chromium\Profile::newId();
$loadedProfiles->applyNamedResetResult(
    new \MyPHP\Plugins\Chromium\NamedProfileResetResult($personal, $operation, true, false),
);
same('Personal', $loadedProfiles->name($personal), 'incomplete native delete keeps metadata');
$loadedProfiles->applyNamedResetResult(
    new \MyPHP\Plugins\Chromium\NamedProfileResetResult($personal, $operation, false, true),
);
same('Personal', $loadedProfiles->name($personal), 'successful reset keeps stable identity');
$deleted = new \MyPHP\Plugins\Chromium\NamedProfileResetResult($personal, $operation, true, true);
$loadedProfiles->applyNamedResetResult($deleted);
$loadedProfiles->applyNamedResetResult($deleted);
$reloaded = BrowserProfiles::open($profileFile);
check(
    !isset($reloaded->items[$personal]) && $reloaded->name($work) === 'Office',
    'only completed delete removes named metadata and replay is idempotent',
);
unset($profiles, $loadedProfiles, $reloaded, $profileState, $profileMenu, $profileUI);
unlink($profileFile);

// The private indicator and disabled persistent-profile menu exist even
// before the first renderer. A real private context is tested in CEF smoke.
$privateFixture = new ReflectionClass(\MyPHP\Plugins\Chromium\PrivateProfile::class)->newInstanceWithoutConstructor();
$privateState = new BrowserState(BrowserProfiles::memory(), $privateFixture);
$privateUI = new Headless(Content::file(__DIR__ . '/../view.php', $privateState)->view, 1120, 760);
$privateUI->frame(2);
check(
    $privateUI->byText('Private Browsing') !== null
    && $privateState->spaceName() === 'Private'
    && $privateState->tabs->items === [],
    'private blank and heading identify private browsing without placeholder tabs',
);
check(
    $privateState->profiles->items === []
    && count($privateState->profileMenu()) === 1
    && $privateState->profileMenu()[0]->disabled,
    'private window does not expose persistent profile actions',
);
// A Space without a theme, as Nook's containerGradient: the window's background colour at the bottom and, at the top,
// the accent mixed into it, 45% accent in the key window and 20% in any other. A private window takes the system gray
// for the accent and lays a tint over the whole chrome, as Nook's WindowBackground.
same(
    [[0x2e4b6a, 0x1f2023], [0x263342, 0x1f2023], [0x9bb9d8, 0xe5e7eb], [0xc4d2e2, 0xe5e7eb]],
    [
        \AgcBrowser\BrowserSpaceChrome::containerGradient(0x4080c0, true),
        \AgcBrowser\BrowserSpaceChrome::containerGradient(0x4080c0, true, false),
        \AgcBrowser\BrowserSpaceChrome::containerGradient(0x4080c0, false),
        \AgcBrowser\BrowserSpaceChrome::containerGradient(0x4080c0, false, false),
    ],
    'chrome without a theme runs from the accent mixed into the window colour, less of it in a window that is not key, down to the window colour',
);
/** The angle and the colours, first to last, of the linear gradient filling $rect of the window, or null when none does. */
$gradientIn = static function (Headless $ui, array $rect): ?array {
    $todo = [$ui->root];
    while ($todo !== []) {
        $node = array_pop($todo);
        $at = $node->gradient instanceof \MyPHP\UI\LinearGradient ? $ui->rt->rectOf($node->id) : null;
        if ($at !== null && array_map(static fn(float $v): float => round($v, 1), $ui->rt->windowRect($at)) === $rect) {
            return [
                $node->gradient->angle,
                ...array_map(static fn(\MyPHP\UI\GradientStop $stop): int => $stop->color, $node->gradient->stops),
            ];
        }
        foreach ($node->kids as $kid) {
            $todo[] = $kid;
        }
    }
    return null;
};
$keyed = static function (Headless $ui, string $key): ?\MyPHP\UI\Node {
    $todo = [$ui->root];
    while ($todo !== []) {
        $node = array_pop($todo);
        if ($node->key === $key) {
            return $node;
        }
        foreach ($node->kids as $kid) {
            $todo[] = $kid;
        }
    }
    return null;
};
$systemAccent = \MyPHP\App::theme()->accent;
$systemDark = \MyPHP\App::theme()->dark;
$plainUI = new Headless(
    Content::file(__DIR__ . '/../view.php', new BrowserState(BrowserProfiles::memory()))->view,
    1120,
    760,
);
$plainUI->frame(2);
same(
    [[180.0, ...\AgcBrowser\BrowserSpaceChrome::containerGradient($systemAccent, $systemDark)], null],
    [$gradientIn($plainUI, [0.0, 0.0, 1120.0, 760.0]), $keyed($plainUI, 'private-tint')],
    'a window on a Space without a theme is filled top to bottom from the system accent, and carries no tint',
);
$padView = Content::file(__DIR__ . '/../view.php', new BrowserState(BrowserProfiles::memory()))->view;
$padChrome = new Headless(
    static function (\MyPHP\UI\Context $c) use ($padView): void {
        $c->windowSafeArea = $c->safeArea = [53.0, 0.0, 10.0, 0.0];
        $padView($c);
    },
    867,
    773,
);
$padChrome->rt->touch = true;
$padChrome->theme = \MyPHP\UI\Theme::phone(false);
\MyPHP\Device::setType(\MyPHP\DeviceType::Pad);
try {
    $padChrome->frame(3);
} finally {
    \MyPHP\Device::setType(null);
}
check(
    $gradientIn($padChrome, [0.0, 0.0, 867.0, 773.0]) !== null,
    'the Space gradient reaches both system margins of a floating tablet window',
);
same(105.0, $padChrome->rect($keyed($padChrome, 'address-bar'))[1], 'the address stays 52 pt below system controls');
same(
    ($systemDark ? \MyPHP\UI\Theme::dark() : \MyPHP\UI\Theme::light())->textMuted,
    $padChrome->byText('Drag to add Favorites')?->ts?->color,
    'the tablet Favorites hint uses the same secondary ink as desktop',
);
unset($padChrome, $padView);
$privateTint = $keyed($privateUI, 'private-tint');
same(
    [
        [180.0, ...\AgcBrowser\BrowserSpaceChrome::containerGradient(0x8e8e93, $systemDark)],
        [0x5c389e, 0.38, [0.0, 0.0, 1120.0, 760.0]],
    ],
    [
        $gradientIn($privateUI, [0.0, 0.0, 1120.0, 760.0]),
        $privateTint === null ? null : [$privateTint->color, $privateTint->bgAlpha, $privateUI->rect($privateTint)],
    ],
    'a private window is filled from gray instead, under a violet tint over all of its chrome',
);
unset($plainUI);
$applicationMenu = new BrowserApplication(BrowserProfiles::memory())->menu();
same(
    'CmdOrCtrl+Shift+N',
    $applicationMenu->itemById('browser-new-private')?->accelerator,
    'native new private window shortcut',
);
check(
    $applicationMenu->itemById('profile-reset-all')?->disabled === true,
    'persistent reset unavailable without a regular window',
);
check(
    $applicationMenu->itemById('site-permissions')?->disabled === true,
    'site permission menu unavailable without a browser window',
);
unset($privateFixture, $privateState, $privateUI, $applicationMenu);

same('about:blank', NavigationInput::url(' '), 'empty address is blank');
same('https://example.com', NavigationInput::url('example.com'), 'bare domain uses HTTPS');
same('https://example.com/', NavigationInput::url('HTTPS://example.com/'), 'scheme is case-insensitive');
same('http://localhost:8080/', NavigationInput::url('http://localhost:8080/'), 'explicit local HTTP URL');
same(
    'https://example.com:8443/path',
    NavigationInput::resolve('example.com:8443/path'),
    'bare domain and port is an address, not a scheme',
);
same('https://localhost:8443/', NavigationInput::resolve('localhost:8443/'), 'bare localhost and port');
same('https://127.0.0.1:8443/', NavigationInput::resolve('127.0.0.1:8443/'), 'bare IPv4 and port');
same('https://[::1]:8443/', NavigationInput::resolve('[::1]:8443/'), 'bare IPv6 and port');
same(
    'https://example.com/path?q=a%20b#part',
    NavigationInput::resolve('example.com/path?q=a%20b#part'),
    'address preserves escaped query and fragment',
);
same(
    'https://www.google.com/search?q=' . rawurlencode('PHP 8.5 & 中文'),
    NavigationInput::resolve(' PHP 8.5 & 中文 '),
    'Unicode search is encoded as one query parameter',
);
same('https://www.google.com/search?q=browser', NavigationInput::resolve('browser'), 'single word searches');
same(
    'https://www.google.com/search?q=' . rawurlencode('日本語'),
    NavigationInput::resolve('日本語'),
    'single Unicode word searches',
);
same('https://例子.测试/', NavigationInput::resolve('例子.测试/'), 'Unicode dotted host is an address');
foreach ([
    'file:///fixture',
    'javascript:fixture',
    'https://user:pass@example.com/',
    'user@example.com',
    'https://',
    'https://example.com/ bad',
    'custom:foo',
    "abc\nxyz",
] as $input) {
    $rejected = false;
    try {
        NavigationInput::resolve($input);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    check($rejected, 'invalid explicit or credential-shaped input is rejected, not searched');
}
foreach ([
    'file:///fixture',
    'javascript:fixture',
    'https://user@example.invalid/',
    'https://',
    'search words',
    'custom:foo',
] as $url) {
    $rejected = false;
    try {
        NavigationInput::url($url);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    check($rejected, 'unsupported address rejected');
}

$tabs = new BrowserTabs();
$a = $tabs->add('https://example.com/');
$b = $tabs->add('https://example.org/');
$c = $tabs->add('about:blank');
same([$a, $b, $c], array_keys($tabs->items), 'stable insertion order');
same(
    ['New Tab', false, false],
    [$tabs->items[$c]['title'], $tabs->items[$c]['loading'], $tabs->items[$c]['showWeb']],
    'untouched blank tab uses native placeholder',
);
$tabs->beginNavigation($c, 'https://example.com/');
same(
    ['about:blank', true, true],
    [$tabs->items[$c]['url'], $tabs->items[$c]['loading'], $tabs->items[$c]['showWeb']],
    'first navigation mounts WebView before commit',
);
same('https://example.com/', $tabs->displayAddress(), 'pending navigation is displayed before commit');
same('https://example.com/', $tabs->items[$c]['title'], 'known URL labels a new tab before CEF creation');
$tabs->titleChanged($c, 'about:blank');
same('https://example.com/', $tabs->items[$c]['title'], 'initial blank title cannot replace pending URL');
$tabs->commit($c, 'about:blank');
check($tabs->items[$c]['showWeb'], 'late initial blank commit cannot hide requested WebView');
same('https://example.com/', $tabs->displayAddress(), 'late blank commit does not erase pending address');
same('https://example.com/', $tabs->items[$c]['title'], 'late blank commit cannot replace pending URL caption');
$tabs->commit($c, 'https://example.com/');
same(null, $tabs->items[$c]['pendingUrl'], 'commit clears pending address');
$tabs->addressChanged($c, 'https://example.com/redirected');
same('https://example.com/redirected', $tabs->items[$c]['title'], 'redirect updates provisional URL caption');
$tabs->titleChanged($c, 'Example Domain');
same('Example Domain', $tabs->items[$c]['title'], 'real page title replaces URL caption');
$tabs->titleChanged($c, 'about:blank');
$tabs->addressChanged($c, 'https://example.com/spa#part');
same('Example Domain', $tabs->items[$c]['title'], 'late blank title and SPA address do not replace real title');
same(
    'https://example.com/spa#part',
    $tabs->displayAddress(),
    'SPA and fragment address update without document commit',
);
$tabs->beginNavigation($c, 'https://example.org/');
$tabs->cancelNavigation($c);
same('https://example.com/spa#part', $tabs->displayAddress(), 'cancellation restores current page address');
same('Example Domain', $tabs->items[$c]['title'], 'cancellation keeps previously loaded page title');
$tabs->update($c, ['loading' => false]);
check($tabs->items[$c]['showWeb'], 'completion or stop keeps committed WebView mounted');
$tabs->beginNavigation($c, 'about:blank');
check(!$tabs->items[$c]['showWeb'], 'explicit New Tab request can hide the WebView');
$tabs->titleChanged($a, 'Page A');
$tabs->update($a, ['back' => true]);
same('https://example.org/', $tabs->items[$b]['title'], 'title update does not cross tabs');
same(false, $tabs->items[$b]['back'], 'history flags independent');
$tabs->update($a, ['zoom' => 1.25]);
same(1.0, $tabs->items[$b]['zoom'], 'tab record zoom updates independently');
$tabs->update($a, ['loading' => true]);
$tabs->update($a, ['loading' => false]);
same(
    ['https://example.com/', 'Page A', 1.25],
    [$tabs->items[$a]['url'], $tabs->items[$a]['title'], $tabs->items[$a]['zoom']],
    'stop loading leaves committed document and zoom record intact',
);
$tabs->selection = $b;
$tabs->remove($b);
same($c, $tabs->selection, 'closing selected tab chooses next sibling');
$tabs->remove($c);
same($a, $tabs->selection, 'closing last sibling chooses preceding tab');
$tabs->remove($a);
same('', $tabs->selection, 'no tabs leaves empty selection');
check($tabs->add('about:blank') !== $a, 'tab identity is never reused');
$selected = $tabs->selection;
$background = $tabs->add('about:blank', select: false);
$tabs->beginNavigation($background, 'https://example.org/?from=background');
same(
    'https://example.org/?from=background',
    $tabs->items[$background]['title'],
    'background tab shows target URL before loading',
);
same($selected, $tabs->selection, 'background tab creation preserves source selection');
same('', $tabs->displayAddress(), 'background navigation cannot replace source address');
$tabs->commit($background, 'https://example.org/');
same($selected, $tabs->selection, 'background commit preserves foreground selection');
$tabs->selection = $background;
same('https://example.org/', $tabs->displayAddress(), 'selected background tab shows its own committed address');
$foreground = $tabs->add('about:blank');
same($foreground, $tabs->selection, 'foreground tab request changes selection');
$tabs->beginNavigation($foreground, 'https://example.com/');
$tabs->cancelNavigation($foreground);
same('New Tab', $tabs->items[$foreground]['title'], 'canceled first navigation restores actual blank title');

// Find result ownership: no browser mock, pure state and generation guards.
$find = new FindState();
$find->visible = $find->focused = true;
$find->query = 'first';
$old = $find->begin('tab-a');
$find->query = '中文';
check(
    !$find->accept('tab-a', $old, new FindResult(4, 1)),
    'editing query discards prior result even before next command',
);
$new = $find->begin('tab-a');
check(!$find->accept('tab-a', $old, new FindResult(4, 1)), 'superseded generation ignored');
check(!$find->accept('tab-b', $new, new FindResult(9, 1)), 'different tab result ignored');
check(
    $find->accept('tab-a', $new, new FindResult(2, 1)) && $find->canAdvance(),
    'current Unicode query result enables navigation',
);
$advance = $find->begin('tab-a', next: true);
check(!$find->canAdvance() && $find->matches === 2, 'next pending disables controls without losing prior count');
check(
    $find->accept('tab-a', $advance, new FindResult(2, 2)) && $find->active === 2,
    'next result updates active match',
);
$find->matchCase = true;
check(!$find->canAdvance(), 'case change invalidates old next controls');
$case = $find->begin('tab-b');
check(!$find->accept('tab-a', $advance, new FindResult(2, 1)), 'switched tab cannot receive previous result');
$find->close();
check(
    !$find->accept('tab-b', $case, new FindResult(1, 1))
    && !$find->visible
    && $find->query === ''
    && $find->matches === 0,
    'close invalidates all pending results',
);

// Downloads have terminal monotonic state, independent from navigation.
$downloadState = new BrowserState(BrowserProfiles::memory());
$source = $modelTab($downloadState);
$store = $downloadState->downloads;
$store->update(
    $source,
    new DownloadProgress(
        1,
        DownloadStatus::AwaitingDestination,
        'https://example.com/file',
        suggestedName: 'fixture.txt',
        total: 4096,
    ),
    1_700_000_001_000,
    'default',
);
same(1, $store->active($source), 'pending save is an active source download');
check(!$downloadState->mayCloseDownloads($source), 'pending destination blocks source close');
$store->update(
    $source,
    new DownloadProgress(
        1,
        DownloadStatus::Downloading,
        'https://example.com/file',
        '/fixture/fixture.txt',
        received: 1024,
        total: 4096,
    ),
    1_700_000_002_000,
    'default',
);
same([1024, 4096], [$store->items[1]['received'], $store->items[1]['total']], 'download progress records native bytes');
$store->update(
    $source,
    new DownloadProgress(1, DownloadStatus::Paused, 'https://example.com/file', received: 1024, total: 4096),
    1_700_000_003_000,
    'default',
);
same(DownloadStatus::Paused, $store->items[1]['status'], 'paused remains active');
$downloadState->closeTab($source);
check(isset($downloadState->tabs->items[$source]), 'active download cannot close source tab');
same(
    [true, 'downloads'],
    [$downloadState->libraryVisible, $downloadState->libraryTab],
    'and the close held back shows what is still coming down, on the Library\'s Downloads page',
);
$downloadState->closeLibrary();
$store->update(
    $source,
    new DownloadProgress(
        1,
        DownloadStatus::Completed,
        'https://example.com/file',
        '/fixture/fixture.txt',
        received: 4096,
        total: 4096,
        quarantined: true,
    ),
    1_700_000_004_000,
    'default',
);
$store->update(
    $source,
    new DownloadProgress(1, DownloadStatus::Downloading, 'https://example.com/file', received: 2048),
    1_700_000_005_000,
    'default',
);
same(DownloadStatus::Completed, $store->items[1]['status'], 'late progress cannot resurrect completed download');
check($store->items[1]['quarantined'], 'completed row retains quarantine evidence');
check($downloadState->mayCloseDownloads($source), 'terminal download allows source close');
$downloadState->closeTab($source);
same(0, count($downloadState->tabs->items), 'completed download row survives source tab close');
same('Unknown', DownloadStore::bytes(-1), 'unknown total is not zero');
same(
    ['https://example.com/file', 1_700_000_001_000],
    [$store->items[1]['url'], $store->items[1]['started']],
    'a download keeps where it comes from and when it was first heard of, through its later events',
);
$store->update(
    $source,
    new DownloadProgress(
        2,
        DownloadStatus::AwaitingDestination,
        'https://example.com/file',
        suggestedName: 'unverified.txt',
    ),
    1_700_000_006_000,
    'default',
);
$store->update(
    $source,
    new DownloadProgress(
        2,
        DownloadStatus::Completed,
        'https://example.com/file',
        '/fixture/unverified.txt',
        received: 10,
    ),
    1_700_000_007_000,
    'default',
);
check(!$store->items[2]['quarantined'], 'completion without quarantine remains explicitly unverified');

// Favicon cache keys include scheme and port, no disk or cross-origin fallback.
same('https://example.com:443', FaviconCache::origin('HTTPS://Example.COM/a#part'), 'favicon origin normalized');
same(
    'https://example.com:8443',
    FaviconCache::origin('https://example.com:8443/'),
    'nondefault port has independent favicon',
);
same('http://example.com:80', FaviconCache::origin('http://example.com/'), 'scheme separates favicon cache');
same(null, FaviconCache::origin('about:blank'), 'blank has no favicon origin');
same(null, FaviconCache::origin('https://user@example.com/'), 'credential URL not a favicon cache key');
$icons = new FaviconCache();
$pixelIcon = \MyPHP\UI\Image::fromPixels(1, 1, "\x28\x78\xd2\xff");
$icons->put('https://example.com:443', $pixelIcon, 'same');
same($pixelIcon, $icons->matching('https://example.com:443', 'same'), 'identical PNG reuses decoded image');
same(null, $icons->matching('https://example.com:443', 'changed'), 'different PNG requires new image');
same(null, $icons->get('http://example.com:80'), 'no cross-origin icon fallback');
for ($i = 0; $i < FaviconCache::LIMIT; $i++) {
    $icons->put('https://fixture-' . $i . '.invalid:443', $pixelIcon, 'same');
}
same(null, $icons->get('https://example.com:443'), 'favicon LRU bounds session cache');
same(
    $pixelIcon,
    $icons->get('https://fixture-' . (FaviconCache::LIMIT - 1) . '.invalid:443'),
    'recent favicon remains',
);

$closeOwner = new BrowserState(BrowserProfiles::memory());
$underDraft = $modelTab($closeOwner, 'https://first.example/');
$closeOwner->requestNewTab();
$closeOwner->requestCloseTab();
\MyPHP\App::dispatch();
check(
    !$closeOwner->draftNewTab
    && !$closeOwner->commandPalette->isVisible
    && isset($closeOwner->tabs->items[$underDraft]),
    'close during draft opening does not remove the selected tab',
);
$closeOwner->requestNewTab();
\MyPHP\App::dispatch();
$closeOwner->requestCloseTab();
$closeOwner->dismissAddress();
$closeOwner->requestNewTab();
\MyPHP\App::dispatch();
check(
    $closeOwner->draftNewTab && $closeOwner->commandPalette->isVisible,
    'a stale close cannot dismiss the next draft',
);
$closeOwner->dismissAddress();
$closeOwner->requestCloseTab();
$secondOwner = $modelTab($closeOwner, 'https://second.example/');
\MyPHP\App::dispatch();
same([$underDraft, $secondOwner], array_keys($closeOwner->tabs->items), 'command never moves to another selected tab');
$closeOwner->requestCloseTab();
\MyPHP\App::dispatch();
same([$underDraft], array_keys($closeOwner->tabs->items), 'without a draft the command closes the selected tab');

// An idle empty Space has no tab or focused field. New Tab is an address
// draft until a real URL is submitted, not a hidden/visible blank tab.
$blank = new BrowserState(BrowserProfiles::memory());
check(
    $blank->tabs->items === [] && !$blank->addressFocused && $blank->activeView() === null,
    'startup empty space has no logical placeholder',
);
$blank->openTab();
$firstDraft = $blank->addressFieldId();
check(
    $blank->draftNewTab && !$blank->commandPalette->isVisible && $blank->tabs->items === [],
    'New Tab opens the Command Palette on the next turn, as Nook defers isVisible',
);
\MyPHP\App::dispatch();
check(
    $blank->draftNewTab && $blank->commandPalette->isVisible && !$blank->addressFocused && $blank->tabs->items === [],
    'New Tab opens the Command Palette only, not the sidebar editor',
);
$blank->navigate();
same([], $blank->tabs->items, 'empty submit creates no tab');
$blank->openTab();
\MyPHP\App::dispatch();
check(
    $blank->addressFieldId() !== $firstDraft && $blank->tabs->items === [],
    'repeated New Tab creates a fresh focus identity, not tabs',
);
$blank->address = 'unsent draft';
$blank->openTab(background: true);
same(['', 'unsent draft'], [$blank->tabs->selection, $blank->address], 'background empty action preserves draft');
$blank->paletteSearchFocused = false;
$blank->addressFocusChanged();
check(
    $blank->commandPalette->isVisible && $blank->draftNewTab,
    'the palette field losing the focus does not close the palette (Nook)',
);
$blank->dismissAddress();
check(
    !$blank->commandPalette->isVisible && !$blank->draftNewTab && $blank->address === '' && $blank->tabs->items === [],
    'dismissing cancels the unused draft',
);

// A new draft has live-tab suggestions even if the menu actions run before a view frame.
$draft = new BrowserState(BrowserProfiles::memory());
$firstLive = $modelTab($draft, 'https://one.example/');
$modelTab($draft, 'https://two.example/');
$draft->openCommandBar();
\MyPHP\App::dispatch();
same('https://two.example/', $draft->address, 'Cmd+L begins with current URL before drawing');
$draft->dismissAddress();
$draft->openTab();
\MyPHP\App::dispatch();
same('', $draft->address, 'Cmd+T drops the previous URL before drawing');
check(
    in_array($firstLive, array_column($draft->addressSuggestions(), 'id'), true),
    'new draft suggests other live tabs',
);
$draft->dismissAddress();

// New Tab is an explicit address focus action, even if the previous
// binding was already true and the native request consumed by AppKit.
$keyboard = new BrowserState(BrowserProfiles::memory());
$keys = new Headless(Content::file(__DIR__ . '/../view.php', $keyboard)->view, 1120, 760);
$keys->frame();
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
check(
    $keyboard->paletteSearchFocused && $keys->rt->focus !== null,
    'the palette field takes the focus when the palette shows (Nook isSearchFocused)',
);
$previousFocus = $keys->rt->focus;
$keys->rt->nativeFocusRequest = null; // native window consumed last request
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(2);
check(
    $keys->rt->focus !== null
    && $keys->rt->focus !== $previousFocus
    && $keys->rt->nativeFocusRequest === $keys->rt->focus,
    'new tab requests a fresh native address focus even if binding was already true',
);
($keys->rt->writeClipboard)('https://example.com/');
$keys->input->push(['edit', 'paste']);
$keys->frame();
same('https://example.com/', $keyboard->address, 'new tab accepts Paste without clicking the address field');
// A new address draft over an already selected page still reclaims focus.
$keyboardTab = $modelTab($keyboard);
$keyboard->tabs->titleChanged($keyboardTab, str_repeat('Long webpage title ', 8));
$keyboard->dismissAddress();
$keys->frame(3);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
check(
    $keys->rt->focus !== null && $keys->rt->nativeFocusRequest === $keys->rt->focus,
    'new blank tab reclaims focus after toolbar width changes',
);
($keys->rt->writeClipboard)('https://example.org/');
$keys->input->push(['edit', 'paste']);
$keys->frame();
same('https://example.org/', $keyboard->address, 'new tab paste over existing page');
same(
    [$keyboardTab],
    array_keys($keyboard->tabs->items),
    'new draft does not create a placeholder row beside existing page',
);
$keyboard->dismissAddress();
$keys->frame(3);
$secondTab = $modelTab($keyboard, 'https://second.example/');
$keyboard->tabs->titleChanged($secondTab, 'Second Tab');
$keys->frame(3);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
$panel = $keys->byLabel('Address Search Panel');
check($panel !== null, 'New Tab opens an address search overlay');
if ($panel !== null) {
    [$x, $y, $w, $hPanel] = $keys->rect($panel);
    check(
        abs($w - 680) < 1 && abs($x - (260 + ((1120 - 260 - 680) / 2))) < 2 && abs($y - ((760 - 328) / 2)) < 2,
        'global command bar centers cleanly inside detail pane at 680pt: ' . json_encode([$x, $y, $w, $hPanel]),
    );
}
check($keys->byText('Switch to Tab') !== null, 'panel displays actual open tabs');
$field = $keys->byLabel('Search or Enter URL');
check(
    $field !== null && $field->fontSize === 17.0 && \MyPHP\UI\Font::weight($field->edit->style) === 600,
    'Nook command bar uses 17pt semibold heading font',
);
$keyboard->address = 'Long webpage';
$keys->frame(3);
$matches = $keyboard->addressSuggestions();
same(
    [$keyboardTab, 'typed'],
    array_column($matches, 'id'),
    'Nook leads with prefix-matching existing tab then typed query',
);
$keyboard->moveAddressSuggestion(1);
$keys->frame(2);
same('typed', $keyboard->selectedAddressSuggestion($matches), 'down selects typed query');
$keyboard->moveAddressSuggestion(-1);
$keys->frame(2);
same($keyboardTab, $keyboard->selectedAddressSuggestion($matches), 'up selects the existing tab');
$keyboard->chooseAddressSuggestion();
$keys->frame(3);
same($keyboardTab, $keyboard->tabs->selection, 'accepting a tab switches without creating a renderer');
check(
    !$keyboard->commandPalette->isVisible && count($keyboard->tabs->items) === 2,
    'selection closes the overlay without duplicate tabs',
);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
$keys->clickLabel('Second Tab — Switch to Tab');
$keys->frame(3);
same($secondTab, $keyboard->tabs->selection, 'clicking a result row switches tab');
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
$keys->click(650, 400);
$keys->frame(3);
check(!$keyboard->commandPalette->isVisible && !$keyboard->draftNewTab, 'outside click dismisses the overlay');
$otherSpace = $keyboard->spaces->create('Shared Space', null);
$otherTab = $keyboard->tabs->add('https://shared.example/', false, null, $otherSpace);
$keyboard->tabs->titleChanged($otherTab, 'Shared website');
$privateProfile = $keyboard->profiles->create('Separate Profile');
$privateSpace = $keyboard->spaces->create('Separated Space', $privateProfile);
$privateTab = $keyboard->tabs->add('https://separate.example/', false, $privateProfile, $privateSpace);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
$rows = array_column($keyboard->addressSuggestions(), 'detail', 'id');
same('Shared Space', $rows[$otherTab] ?? null, 'same-profile other Space tab is labeled with its Space name');
check(!isset($rows[$privateTab]), 'palette does not expose other profiles');
$keyboard->chooseAddressSuggestion($privateTab);
check(
    $keyboard->commandPalette->isVisible && $keyboard->spaces->selection !== $privateSpace,
    'stale foreign profile result is refused',
);
$keyboard->chooseAddressSuggestion($otherTab);
$keys->frame(3);
same(
    [$otherSpace, $otherTab],
    [$keyboard->spaces->selection, $keyboard->tabs->selection],
    'Space result selects its owner and live tab',
);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
$keys->input->textKey(\MyPHP\UI\Key::ESCAPE, '', 0);
$keys->frame(3);
check(!$keyboard->commandPalette->isVisible, 'Escape dismisses the address panel');
// A real click on a Favorite tile while the Command Palette is open (Cmd+T)
// reaches the tile, selects its live tab and dismisses the palette.
$clickedFavorite = $keyboard->saved->create(
    $keyboard->spaces->selection,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://favorite.example/',
    'Clicked Favorite',
);
$clickedFavoriteTab = $keyboard->tabs->add(
    'https://favorite.example/',
    false,
    $keyboard->activeProfile(),
    $keyboard->spaces->selection,
    $clickedFavorite,
);
$keys->frame(3);
$keyboard->openTab();
\MyPHP\App::dispatch();
$keys->frame(3);
check($keyboard->commandPalette->isVisible, 'Cmd+T opens the Command Palette before clicking a Favorite tile');
$keys->clickLabel($keyboard->savedDisplayTitle($clickedFavorite));
\MyPHP\App::dispatch();
$keys->frame(3);
check(
    !$keyboard->commandPalette->isVisible
    && !$keyboard->addressFocused
    && $keyboard->tabs->selection === $clickedFavoriteTab,
    'clicking a Favorite tile under the Command Palette opens it and dismisses the palette',
);
// The palette is Nook's CommandPalette: it shows only when opened, never because a field took the focus
// (as the sidebar's at launch), and only Escape, a click outside, a choice or picking a page closes it.
$launch = new BrowserState(BrowserProfiles::memory());
$modelTab($launch);
$launchUI = new Headless(Content::file(__DIR__ . '/../view.php', $launch)->view, 1120, 760);
$launchUI->frame(3);
$launch->addressFocused = true;
\MyPHP\App::dispatch();
$launchUI->frame(3);
check(
    !$launch->commandPalette->isVisible && $launchUI->byLabel('Address Search Panel') !== null,
    'a focused address field at launch is the sidebar editor, never the Command Palette',
);
$launch->dismissAddress();
$launchUI->frame(3);
$launch->openCommandBar();
\MyPHP\App::dispatch();
$launchUI->frame(3);
$launch->paletteSearchFocused = false;
$launchUI->frame(3);
check(
    $launch->commandPalette->isVisible,
    'the Command Palette stays open when its field loses the focus, as a menu command leaves it',
);
$launchOther = $modelTab($launch, 'https://other.example/');
check(!$launch->commandPalette->isVisible, 'picking another page closes the Command Palette');
$launchCount = count($launch->tabs->items);
$launch->loadInSelectedTab('https://chromewebstore.google.com');
\MyPHP\App::dispatch();
same(
    $launchCount,
    count($launch->tabs->items),
    'Chrome Web Store loads in the selected page, as Nook, not in a new tab',
);
$launch->tabs->selection = '';
$launch->error = '';
$launch->loadInSelectedTab('https://chromewebstore.google.com');
\MyPHP\App::dispatch();
same(
    'The operation couldn’t be completed.',
    $launch->error,
    'with no page selected Chrome Web Store goes to a new page instead of doing nothing (headless has no window to open it in)',
);
unset($launchUI, $launch);
// Nook's TabsController.attach(window:): a window opens on its last page, else the first of displayOrder()
// (Favorites, then pinned, then regular pages); the Command Palette never opens by itself at launch.
$attach = new BrowserState(BrowserProfiles::memory());
$attachA = $modelTab($attach, 'https://a.example/');
$attachB = $modelTab($attach, 'https://b.example/');
$attach->tabs->selection = $attachB;
$attach->selectionChanged();
$attach->selectFirstIfNone();
same($attachB, $attach->tabs->selection, 'a window that has its last page keeps it');
$attach->tabs->selection = '';
$attach->selectFirstIfNone();
\MyPHP\App::dispatch();
check(
    $attach->tabs->selection === $attachA && !$attach->commandPalette->isVisible,
    'a window with no page selected opens on the first page of the sidebar, without the Command Palette',
);
$attachFav = $attach->saved->create(
    $attach->spaces->selection,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://fav.example/',
    'Fav',
);
$attachPin = $attach->saved->create(
    $attach->spaces->selection,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://pin.example/',
    'Pin',
);
same(
    ['saved:' . $attachFav, 'saved:' . $attachPin, 'tab:' . $attachA, 'tab:' . $attachB],
    $attach->displayOrder(),
    'displayOrder is the Favorites, then pinned, then regular pages, as Nook',
);
check(
    substr_count((string) file_get_contents(__DIR__ . '/../app.php'), 'startLikeArc()') === 2,
    'launch and Dock reopen start as Arc\'s',
);
// Arc's launch: no page selected, the Command Palette on the open tabs, the last used first.
$arcStart = new BrowserState(BrowserProfiles::memory());
$arcA = $modelTab($arcStart, 'https://a.example/');
$arcB = $modelTab($arcStart, 'https://b.example/');
$arcStart->tabs->selection = $arcA;
$arcStart->selectionChanged();
$arcStart->tabs->selection = $arcB;
$arcStart->selectionChanged();
$arcStart->tabs->selection = $arcA;
$arcStart->selectionChanged(); // used last: A
$arcFolder = $arcStart->saved->createFolder($arcStart->spaces->selection, 'Folder');
$arcStart->saved->toggleFolder($arcFolder, true);
$arcStart->startLikeArc();
\MyPHP\App::dispatch();
\MyPHP\App::dispatch(); // next turn opens it, the turn after shows it
check(
    $arcStart->tabs->selection === '' && $arcStart->commandPalette->isVisible,
    'Arc\'s launch selects no page and opens the Command Palette',
);
same(
    [$arcA, $arcB],
    array_values(array_intersect(array_column($arcStart->addressSuggestions(), 'id'), [$arcA, $arcB])),
    'the palette lists the open tabs, the last used first',
);
same(false, $arcStart->saved->items[$arcFolder]->open, 'Arc\'s launch collapses the folders');
check(
    !str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Views/BrowserWorkspace.php'),
        'height: 20)->opacity($this->savedLoaded',
    ),
    'a Favorite tile looks the same loaded or not, as Arc\'s',
);
// ⌘T, then ⌘T again while the page loads: the page finishing its load leaves the palette open.
$arcStart->tabs->selection = $arcB;
$arcStart->selectionChanged();
\MyPHP\App::dispatch();
\MyPHP\App::dispatch();
$arcStart->openTab();
\MyPHP\App::dispatch();
\MyPHP\App::dispatch();
check($arcStart->commandPalette->isVisible, 'the palette is open over a loading page');
new \ReflectionMethod(BrowserState::class, 'syncAddress')->invoke($arcStart, $arcB);
check(
    $arcStart->commandPalette->isVisible && $arcStart->tabs->selection === $arcB,
    'the page finishing its load leaves the palette open',
);
// File › New Window: regular windows share one tree of tabs, as Nook's TabsController; each chooses its own tab and space.
$mwFile = sys_get_temp_dir() . '/agc-mw-test-' . bin2hex(random_bytes(4)) . '.store';
$mwProfiles = BrowserProfiles::open($mwFile);
$mwA = new BrowserState($mwProfiles);
$mwB = new BrowserState($mwProfiles, sibling: $mwA);
same(
    [[$mwB], [$mwA]],
    [$mwA->otherWindows(), $mwB->otherWindows()],
    'a window opened beside another knows it, and it the new one',
);
$mwT1 = $modelTab($mwA, 'https://one.example/');
check(
    isset($mwB->tabs->items[$mwT1]) && $mwB->tabs->selection === '',
    'a tab opened in one window is in the other, which keeps its own selection',
);
$mwB->tabs->selection = $mwT1;
$mwB->selectionChanged();
$mwT2 = $modelTab($mwA, 'https://two.example/');
same([$mwT2, $mwT1], [$mwA->tabs->selection, $mwB->tabs->selection], 'each window shows the tab it chose');
same(['tab-1', 'tab-2'], [$mwT1, $mwT2], 'the windows number the tabs as one');
check(
    $mwA->shownElsewhere($mwT1) && !$mwA->shownElsewhere($mwT2) && $mwB->shownElsewhere($mwT2),
    'a window knows which tabs another shows, which hibernation leaves alone',
);
$mwOtherSpace = $mwProfiles->spaces()->create('Other', null);
$mwB->switchSpace($mwOtherSpace);
check(
    $mwB->spaces->selection === $mwOtherSpace && $mwA->spaces->selection !== $mwOtherSpace,
    'each window shows a space of its own',
);
$mwHome = $mwA->spaces->selection;
$mwThird = $mwProfiles->spaces()->create('Third', null);
$mwA->switchSpace($mwThird); // A leaves a space B already left: each window's choice is saved alone
same(
    1,
    count(array_filter(BrowserProfiles::open($mwFile)->spaces()->items, static fn($r) => $r->selected)),
    'one space is saved as the active one, so the store opens again',
);
$mwA->switchSpace($mwHome);
$mwB->switchSpace($mwHome);
same($mwT1, $mwB->tabs->selection, 'back in the space, the window shows the tab it chose there');
$mwA->closeTab($mwT1);
check(
    !isset($mwB->tabs->items[$mwT1]) && $mwB->tabs->selection === '',
    'a tab closed in one window goes from the other, which then shows none',
);
$mwT3 = $modelTab($mwB, 'https://three.example/');
$mwB->windowClosed();
check(isset($mwA->tabs->items[$mwT3]) && $mwA->otherWindows() === [], 'closing a window leaves its tabs to the others');
same([], $mwB->tabs->items, 'and lets go of them');
$mwT4 = $modelTab($mwA, 'https://four.example/');
check(!isset($mwB->tabs->items[$mwT4]), 'a closed window no longer shares the tabs');
$mwRefused = false;
try {
    new BrowserState(BrowserProfiles::memory(), sibling: $mwA);
} catch (\LogicException) {
    $mwRefused = true;
}
check($mwRefused, 'only windows of one store share their tabs');
$mwC = new BrowserState($mwProfiles, sibling: $mwA);
$mwC->tabs->selection = $mwT4;
$mwC->selectionChanged();
$mwC->startNewWindow();
\MyPHP\App::dispatch();
\MyPHP\App::dispatch();
check(
    $mwC->tabs->selection === '' && $mwC->commandPalette->isVisible && $mwA->tabs->selection === $mwT4,
    'a new window opens on no page, its Command Palette open, as Arc\'s',
);
check(
    str_contains(
        $flatSource(__DIR__ . '/../src/BrowserApplication.php'),
        "fn() => App::later(\$this->newWindow(...)), BrowserShortcuts::FIXED['new_window']",
    ),
    'File › New Window (⌘N) opens another window beside the open ones',
);
same(
    'CmdOrCtrl+N',
    new BrowserApplication(BrowserProfiles::memory())->menu()->itemById('browser-new-window')?->accelerator,
    'product menu resolves the shared window binding',
);
$mwSiblings = [\WeakReference::create($mwA)];
same(null, new \AgcBrowser\BrowserPageOwner($mwSiblings, $mwT4)->get(), 'a page in no window reports to none');
// Nook's page ownership: a tab two windows show has its live page in the latest to choose it; the other shows the placeholder.
$mwT5 = $modelTab($mwA, 'https://five.example/');
$mwC->tabs->selection = $mwT5;
$mwC->selectionChanged();
$mwC->takeControl($mwT5);
check(
    $mwA->isPageShownElsewhere($mwT5) && !$mwC->isPageShownElsewhere($mwT5) && $mwA->pageOwnerWindow($mwT5) === $mwC,
    'the latest window to choose a page holds it; the other shows the placeholder',
);
$mwA->takeControl($mwT5);
check(!$mwA->isPageShownElsewhere($mwT5) && $mwC->isPageShownElsewhere($mwT5), 'Move Here takes it back');
$mwT6 = $modelTab($mwA, 'https://six.example/');
check(
    !$mwA->isPageShownElsewhere($mwT6) && !$mwC->isPageShownElsewhere($mwT6) && $mwC->pageOwnerWindow($mwT6) === $mwA,
    'a tab one window shows is that window\'s, with no placeholder',
);
$mwC->tabs->selection = $mwT6;
$mwC->selectionChanged();
$mwElse = new Headless(Content::file(__DIR__ . '/../view.php', $mwA)->view, 1120, 760);
$mwElse->frame(3);
check($mwElse->byText('Open in another window') === null, 'the window holding the page shows it');
$mwElse = new Headless(Content::file(__DIR__ . '/../view.php', $mwC)->view, 1120, 760);
$mwElse->frame(3);
check(
    $mwA->isPageShownElsewhere($mwT6) === false && $mwElse->byText('Open in another window') === null,
    'until it takes the page',
);
$mwC->takeControl($mwT6);
$mwElse = new Headless(Content::file(__DIR__ . '/../view.php', $mwA)->view, 1120, 760);
$mwElse->frame(3);
check(
    $mwElse->byText('Open in another window') !== null
    && $mwElse->byText('Move Here') !== null
    && $mwElse->byText('Go to Window') !== null,
    'the window it left shows Nook\'s placeholder, with Move Here and Go to Window',
);
$mwElse->clickText('Move Here');
\MyPHP\App::dispatch();
$mwElse->frame(3);
check(
    $mwA->pageOwnerWindow($mwT6) === $mwA && $mwElse->byText('Open in another window') === null,
    'Move Here brings the page into this window',
);
check(
    str_contains((string) file_get_contents(__DIR__ . '/../src/BrowserApplication.php'), '$state->windowClosing();'),
    'a closing window passes the pages others show to them before it destroys its pages',
);
unset($mwElse);
unset($mwA, $mwB, $mwC, $mwProfiles);
@unlink($mwFile);
// Nook's DeviceState.windows: each regular window saves what it shows and where it is; quitting, they all open again as they were.
$wrFile = sys_get_temp_dir() . '/agc-wr-test-' . bin2hex(random_bytes(4)) . '.store';
$wrP = BrowserProfiles::open($wrFile);
$wrA = new BrowserState($wrP);
check(!$wrA->claimWindowRecord() && $wrA->windowKey !== '', 'a first window has no record yet and makes one');
$wrT1 = $modelTab($wrA, 'https://one.example/');
$wrT2 = $modelTab($wrA, 'https://two.example/');
$wrB = new BrowserState($wrP, sibling: $wrA);
check(
    !$wrB->claimWindowRecord() && $wrB->windowKey !== $wrA->windowKey,
    'a window beside it takes no record of the open one',
);
$wrB->tabs->selection = $wrT1;
$wrB->selectionChanged();
$wrB->enterSplit($wrT2);
$wrB->mirrorWindow();
$wrA->mirrorWindow();
same(2, count($wrP->sessionWindows()->items), 'each window has its record');
$wrRow = $wrP->sessionWindows()->items[$wrA->windowKey];
$wrP->sessionWindows()->mirror(
    $wrA->windowKey,
    $wrRow->spaceId,
    (array) json_decode($wrRow->selections, true),
    '',
    '',
    0.5,
    '40,60,900,700',
);
$wrP2 = BrowserProfiles::open($wrFile);
$wrA2 = new BrowserState($wrP2);
check($wrA2->claimWindowRecord(), 'the first window opening again takes the first record');
same(
    ['https://two.example/', [40, 60, 900, 700]],
    [
        $wrA2->tabs->items[$wrA2->tabs->selection]['url'] ?? null,
        $wrA2->restoredFrame === null
            ? null
            : [
                $wrA2->restoredFrame->x,
                $wrA2->restoredFrame->y,
                $wrA2->restoredFrame->width,
                $wrA2->restoredFrame->height,
            ],
    ],
    'it shows the tab it showed, where it was',
);
$wrB2 = new BrowserState($wrP2, sibling: $wrA2);
check($wrB2->claimWindowRecord() && $wrB2->windowKey === $wrB->windowKey, 'the next window takes the next record');
$wrUrl = static fn(BrowserState $s, ?string $id) => $id === null ? null : $s->tabs->items[$id]['url'] ?? null;
same(
    ['https://one.example/', 'https://one.example/', 'https://two.example/'],
    [$wrUrl($wrB2, $wrB2->tabs->selection), $wrUrl($wrB2, $wrB2->splitLeftId), $wrUrl($wrB2, $wrB2->splitRightId)],
    'and shows its tab and its split again',
);
check($wrA2->tabs->selection !== $wrB2->tabs->selection, 'each window as it was, sharing the tabs');
// Arc's launch chooses nothing, the split kept unloaded (AGC-142): the record keeps the split, and the next launch brings it back.
$wrB2->tabs->selection = '';
$wrB2->selectionChanged();
$wrB2->mirrorWindow();
$wrP4 = BrowserProfiles::open($wrFile);
$wrB3 = new BrowserState($wrP4);
$wrB3Row = $wrP4->sessionWindows()->items[$wrB2->windowKey] ?? null;
same(
    ['https://one.example/', 'https://two.example/'],
    $wrB3Row === null
        ? null
        : [
            $wrB3Row->splitLeft === '' ? null : 'https://one.example/',
            $wrB3Row->splitRight === '' ? null : 'https://two.example/',
        ],
    'with nothing chosen the window still saves its split',
);
$wrP4->sessionWindows()->items = array_filter(
    $wrP4->sessionWindows()->items,
    fn($r) => $r->windowKey === $wrB2->windowKey,
);
check(
    $wrB3->claimWindowRecord()
    && $wrUrl($wrB3, $wrB3->splitLeftId) === 'https://one.example/'
    && $wrUrl($wrB3, $wrB3->splitRightId) === 'https://two.example/',
    'and opening again brings the split back though neither half was chosen',
);
$wrB2->tabs->selection = $wrB2->splitLeftId ?? '';
$wrB2->selectionChanged();
unset($wrB3, $wrB3Row, $wrP4);
$wrB2->windowClosed();
same(
    [$wrA2->windowKey],
    array_keys(BrowserProfiles::open($wrFile)->sessionWindows()->items),
    'a window closed while another stays leaves no record',
);
$wrA2->windowClosed();
same(
    [$wrA2->windowKey],
    array_keys(BrowserProfiles::open($wrFile)->sessionWindows()->items),
    'the last window\'s record stays, so it opens again',
);
$wrP3 = BrowserProfiles::open($wrFile);
$wrP3->setRestoreSession(false);
$wrA3 = new BrowserState($wrP3);
check(
    $wrA3->claimWindowRecord() && $wrA3->tabs->selection === '' && $wrA3->restoredFrame !== null,
    'with session restore off a window keeps its frame, not its tabs',
);
check(
    str_contains((string) file_get_contents(__DIR__ . '/../app.php'), '$browser->restoreWindows()'),
    'launch opens the other saved windows',
);
unset($wrA, $wrB, $wrA2, $wrB2, $wrA3, $wrP, $wrP2, $wrP3);
@unlink($wrFile);
// Nook's WindowBackground().backgroundDraggable(): the frame around the page, the strip above it among it, moves the window.
$dragState = new BrowserState(BrowserProfiles::memory());
$modelTab($dragState, 'https://drag.example/');
$dragView = new Headless(Content::file(__DIR__ . '/../view.php', $dragState)->view, 1120, 760);
$dragView->frame(3);
$dragOn = new \ReflectionMethod($dragView->rt, 'onHandle');
check($dragOn->invoke($dragView->rt, 1000.0, 3.0), 'the strip above the page moves the window');
unset($dragView, $dragState);

unset($attach);

$gridState = new BrowserState(BrowserProfiles::memory());
for ($i = 1; $i <= 5; ++$i) {
    $id = $modelTab($gridState, "https://tile$i.example/");
    $gridState->tabs->titleChanged($id, 'Tile ' . $i);
    $gridState->pinTab($id, \AgcBrowser\BrowserSavedItems::FAVORITE);
}
$gridUI = new Headless(Content::file(__DIR__ . '/../view.php', $gridState)->view, 1120, 760);
$gridUI->frame(3);
$r1 = $gridUI->rect($gridUI->byLabel('Tile 1'));
$r4 = $gridUI->rect($gridUI->byLabel('Tile 4'));
$r5 = $gridUI->rect($gridUI->byLabel('Tile 5'));
check(
    abs($r1[1] - $r4[1]) < 1 && $r4[0] > ($r1[0] + 140) && $r5[1] > ($r1[1] + 40),
    'reference grid fits four favorite tiles on the first row',
);

for ($i = 6; $i <= 81; ++$i) {
    $gridState->saved->create($gridState->spaces->selection, 'favorite', "https://tile$i.example/", "Tile $i");
}
$gridUI->frame(5);
$top = $gridUI->rect($gridUI->byLabel('Tile 1'));
check(
    $gridUI->byLabel('Tile 12') !== null && $gridUI->byLabel('Tile 81') === null,
    'desktop builds a bounded favorite viewport',
);
$firstLive = $gridState->savedTab($gridState->profileFavorites()[0]->savedId);
$gridState->tabs->update($firstLive, ['url' => 'https://away.example/', 'pendingUrl' => null]);
$gridUI->hover(...$gridUI->middle($gridUI->byLabel('Tile 1')));
$gridUI->frame(3);
check(
    $gridUI->byLabel('Reset to Pinned URL: Tile 1') === null,
    'a virtual favorite stays free of reset buttons while hovered',
);
same(null, $gridState->hoveredFavorite, 'overflow hover does not mutate shared state');
$gridUI->input->push(['scroll', $top[0] + 6, $top[1] + 12, 0, -224, true, false]);
$gridUI->frame(4);
check($gridUI->byLabel('Tile 1') === null && $gridUI->byLabel('Tile 17') !== null, 'wheel recycles rows on desktop');
$gridState->recordDropRect('sidebar', [0.0, 0.0, 260.0, 760.0]);
$gridState->recordDropRect('address-bar', [8.0, $top[1] - 44, 244.0, 36.0]);
$gridState->recordDropRect('space-title', [8.0, $top[1] + 168, 244.0, 36.0]);
$hitGrid = new ReflectionMethod($gridState, 'resolvePointerDrop');
$hitGrid->invoke($gridState, $gridState->profileFavorites()[0]->savedId, 'favorite', 12.0, $top[1] + 12);
same(16, $gridState->dropIndex, 'pointer insertion follows the scrolled content, not row zero');
$gridState->cancelDrag();
if (getenv('AGC_BENCH_FAVORITES') === '1') {
    $times = [];
    for ($i = 0; $i < 100; ++$i) {
        $start = hrtime(true);
        $gridUI->input->push(['scroll', $top[0] + 6, $top[1] + 12, 0, ($i % 40) < 20 ? -16 : 16, true, false]);
        $gridUI->frame(1);
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    printf("Desktop 81 Favorites: median %.2f ms, p95 %.2f ms\n", $times[50], $times[94]);
}

// UI layout only: no mock browser and no CEF/native process in headless tests.
$state = new BrowserState(BrowserProfiles::memory());
$left = $state->tabs->add('https://example.com/', true, null, $state->spaces->selection);
$right = $state->tabs->add('https://example.org/', true, null, $state->spaces->selection);
$state->tabs->titleChanged($left, 'First Page');
$state->tabs->update($left, ['faviconOrigin' => FaviconCache::origin('https://example.com/'), 'favicon' => $pixelIcon]);
$state->tabs->titleChanged($right, 'Second Page');
$state->selectionChanged();
$h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1120, 760);
$h->frame();
check($h->byText('First Page') !== null && $h->byText('Second Page') !== null, 'both stable tab rows rendered');
$h->clickText('First Page');
$h->frame();
same($left, $state->tabs->selection, 'sidebar selects correct tab');
same('https://example.com/', $state->address, 'address follows selection');
check(
    $h->byText('example.com') !== null && $h->byText('https://example.com/') === null,
    'collapsed address shows host, not full scheme/path',
);
$h->clickLabel('Address');
$h->frame(2);
check(
    $state->addressFocused && !$state->commandPalette->isVisible && $h->rt->focus !== null,
    'clicking compact address opens anchored full URL field',
);
$anchored = $h->byLabel('Address Search Panel');
[$ax, $ay, $aw] = $h->rect($anchored);
check(abs($aw - 440) < 1 && $ax < 20 && $ay < 80, 'clicked URL bar uses Nook anchored 440pt geometry');
$inlineField = $h->byLabel('Search or Enter URL');
check(
    $inlineField->fontSize === 12.0 && \MyPHP\UI\Font::weight($inlineField->edit->style) === 500,
    'clicked address uses 12pt medium secondary font',
);
check($inlineField->edit->anchor !== $inlineField->edit->cursor, 'prefilled URL is selected on opening');
$state->openCommandBar();
\MyPHP\App::dispatch();
$h->frame(3);
check(
    $state->commandPalette->isVisible
    && $state->commandPalette->shouldNavigateCurrentTab
    && !$state->addressFocused
    && !$state->draftNewTab
    && $state->address === 'https://example.com/',
    'Cmd+L opens global panel prefilled with current URL',
);
$globalField = $h->byLabel('Search or Enter URL');
check(
    $globalField->fontSize === 17.0 && $globalField->edit->anchor !== $globalField->edit->cursor,
    'global current URL is selected all',
);
$h->w = 640;
$h->frame(3);
[$gx, , $gw] = $h->rect($h->byLabel('Address Search Panel'));
check($gx >= 260 && abs($gw - (640 - 260 - 48)) < 1, 'small window shrinks global panel inside content pane');
$state->dismissAddress();
$h->w = 1120;
$h->frame(3);
$state->focusAddress();
$h->frame(3);
$state->focusAddress();
$h->frame();
$h->type('ZZZ');
$h->frame();
check(str_contains($state->address, 'ZZZ'), 'explicit address focus reaches native text field');
$draft = $state->address;
// Exercise the product's commit handler without creating a mock native page.
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($state, $left, 'https://example.com/redirected');
same($draft, $state->address, 'native commit cannot replace focused address draft');
same(
    'https://example.com/redirected',
    $state->tabs->items[$left]['url'],
    'commit still updates tab state while editing',
);
$state->addressFocused = false;
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($state, $left, 'https://example.com/final');
same('https://example.com/final', $state->address, 'unfocused address follows actual commit');
same(
    ['host' => 'example.com', 'path' => '/final', 'insecure' => false],
    $state->addressDisplay(),
    'compact secure host and path are separate',
);
$state->tabs->addressChanged($left, 'http://localhost:8765/fixture?q=1');
same(
    ['host' => 'localhost:8765', 'path' => '/fixture', 'insecure' => true],
    $state->addressDisplay(),
    'non-default port and insecure marker retained, query not displayed',
);
// Theme metadata and window-level width defaults are independent of the
// selected Space and Chromium profile. Use a real disk store and reopen it.
$themeFile = tempnam(sys_get_temp_dir(), 'agc-theme-');
unlink($themeFile);
$themeProfiles = BrowserProfiles::open($themeFile);
$themed = new BrowserState($themeProfiles);
$themeSpace = $themed->spaces->selection;
$otherSpace = $themed->spaces->create('Other Theme', null);
$chrome = new Headless(Content::file(__DIR__ . '/../view.php', $themed)->view, 1120, 760);
$chrome->frame(3);
$handle = $chrome->byLabel('Resize Sidebar');
check($handle !== null && $themed->sidebarWidth === 260.0, 'source default sidebar and real resize handle');
[$hx, $hy, $hw, $hh] = $chrome->rect($handle);
check(abs($hx + ($hw / 2) - 260) < 2, 'resize handle overlaps sidebar seam: ' . json_encode([$hx, $hy, $hw, $hh]));
$chrome->press($hx + ($hw / 2), $hy + 150);
$chrome->drag($hx + ($hw / 2) + 70, $hy + 150);
$chrome->release($hx + ($hw / 2) + 70, $hy + 150);
$chrome->frame(3);
check(abs($themed->sidebarWidth - 330) < 2, 'pointer drag changes actual sidebar width');
same($themed->sidebarWidth, $themeProfiles->sidebarWidth(), 'completed drag persists width');
$handle = $chrome->byLabel('Resize Sidebar');
$chrome->clickOn($handle, clicks: 2);
$chrome->frame(3);
same(260.0, $themed->sidebarWidth, 'double-click resize handle resets standard width');
$themed->resizeSidebar(10, 0);
same(260.0, $themed->sidebarWidth, 'slow drag remains snapped at standard');
$themed->resizeSidebar(10, 80);
same(270.0, $themed->sidebarWidth, 'fast drag leaves snap');
$themed->resizeSidebar(400, 80);
same(500.0, $themed->sidebarWidth, 'max width clamp');
$themed->resizeSidebar(-220, -80);
same(\NavigationSplitViewVisibility::detailOnly, $themed->visibility, 'drag below 82 hides sidebar');
same(260.0, $themed->sidebarWidth, 'hide keeps original width for reopen');
$themed->visibility = \NavigationSplitViewVisibility::all;
$themed->resizeSidebar(64, 100);
$themed->finishSidebarResize();
$themed->openThemeEditor();
$chrome->frame(3);
check(
    $chrome->byLabel('Theme color canvas') !== null && $themed->activeTheme() === null,
    'editor displays real color canvas without modifying neutral space on open',
);
$canvas = $chrome->byLabel('Theme color canvas');
[$cx, $cy, $cw, $ch] = $chrome->rect($canvas);
$chrome->press($cx + ($cw / 2), $cy + ($ch / 2));
$chrome->drag($cx + ($cw * 0.8), $cy + ($ch * 0.25));
$chrome->release($cx + ($cw * 0.8), $cy + ($ch * 0.25));
$chrome->frame(3);
check(
    $themed->activeTheme() !== null && $themed->activeTheme()->saturation() > 0.5,
    'dragging hue puck applies a real persisted theme',
);
$chrome->clickLabel('Add Color');
$chrome->frame(3);
same(2, $themed->spaces->active()->theme()->colors, 'companion color persisted');
$chrome->clickLabel('Analogous colors');
$chrome->frame(3);
check($themed->spaces->active()->theme()->complementary, 'color wheel switch persists complementary mode');
$chrome->clickLabel('Theme preset 7');
$chrome->frame(3);
check(
    $themed->activeTheme()->saturation() > 0 && $themed->activeTheme()->tone === null,
    'pastel preset picks a real point',
);
$chrome->clickLabel('Next presets');
$chrome->frame(3);
same(1, $themed->themePresetPage, 'muted preset page');
$chrome->clickLabel('Next presets');
$chrome->frame(3);
same(2, $themed->themePresetPage, 'grayscale preset page');
$chrome->clickLabel('Theme preset 1');
$chrome->frame(3);
$lightGray = $themed->activeTheme()->stops(true);
$chrome->clickLabel('Theme preset 9');
$chrome->frame(3);
check(
    $themed->activeTheme()->tone === 0.0
    && $themed->activeTheme()->saturation() === 0.0
    && $themed->activeTheme()->stops(true) !== $lightGray,
    'black and white tones resolve differently at neutral puck',
);
$chrome->clickLabel('Previous presets');
$chrome->frame(3);
$chrome->clickLabel('Theme preset 8');
$chrome->frame(3);
check(
    $themed->activeTheme()->tone === null && $themed->activeTheme()->saturation() > 0,
    'colored preset clears gray tone',
);
$knob = $chrome->byLabel('Theme texture');
check($knob !== null, 'real noise knob');
$chrome->clickOn($knob);
$chrome->frame(3);
same('sand', $themed->activeTheme()->texture, 'tap cycles actual texture');
$knob = $chrome->byLabel('Theme texture');
[$kx, $ky, $kw, $kh] = $chrome->rect($knob);
$chrome->press($kx + ($kw / 2), $ky + 8);
$chrome->drag($kx + $kw - 6, $ky + ($kh / 2));
$chrome->release($kx + $kw - 6, $ky + ($kh / 2));
$chrome->frame(3);
check($themed->activeTheme()->grain > 0.75, 'rotating knob adjusts and persists chrome grain');
$strength = $chrome->byLabel('Intensity');
check($strength !== null, 'intensity is a native slider');
if ($strength !== null) {
    [$sx, $sy, $sw, $sh] = $chrome->rect($strength);
    $chrome->click($sx + ($sw * 0.25), $sy + ($sh / 2));
    $chrome->frame(3);
}
$themed->closeThemeEditor();
check($themed->activeTheme()->intensity < 0.4, 'edited intensity persists on close');
$chrome->frame(3);
$stops = $themed->activeTheme()->stops(true);
check(count($stops) === 2 && $stops[0] !== $stops[1], 'two colors yield actual gradient stops');
$countTiles = static function (\MyPHP\UI\Node $root): int {
    $n = 0;
    $todo = [$root];
    while ($todo !== []) {
        $node = array_pop($todo);
        if ($node->tileScale > 0) {
            ++$n;
        }
        foreach ($node->kids as $kid) {
            $todo[] = $kid;
        }
    }
    return $n;
};
same(1, $countTiles($chrome->root), 'grain draws one tiled chrome view after editor closes');
$previousGrain = $themed->activeTheme()->grain;
$themed->openThemeEditor();
$themed->setThemeGrain(0);
$themed->closeThemeEditor();
$chrome->frame(3);
same(0, $countTiles($chrome->root), 'zero grain skips the chrome texture entirely');
$themed->openThemeEditor();
$themed->setThemeGrain($previousGrain);
$themed->closeThemeEditor();
$chrome->frame(3);
$themed->switchSpace($otherSpace);
same(null, $themed->activeTheme(), 'other Space retains its own default theme');
$themed->switchSpace($themeSpace);
same($stops, $themed->activeTheme()->stops(true), 'switching back restores saved gradient');
// The window's background goes over to the colours of the Space it now shows (WindowBackground's Motion.standard, 0.22 s) instead of jumping.
$chromeNow = 3_000_000 * 1_000_000_000;
$chrome->rt->clock = static function () use (&$chromeNow): int {
    return $chromeNow;
};
$chromeBackground = static function (int $afterMs) use ($chrome, $gradientIn, &$chromeNow): array {
    $chromeNow += $afterMs * 1_000_000;
    $chrome->frame(1);
    return array_slice($gradientIn($chrome, [0.0, 0.0, $chrome->w, $chrome->h]) ?? [], 1);
};
$chrome->frame(2);
$ofTheme = $chromeBackground(2000);
$themed->switchSpace($otherSpace);
$chrome->frame(1);
$onTheWay = $chromeBackground(60);
$ofOther = $chromeBackground(2000);
same(
    [
        $themed->spaces->items[$themeSpace]
            ->theme()
            ->stops($themed->spaces->items[$themeSpace]->theme()->effectiveDark($systemDark), true),
        \AgcBrowser\BrowserSpaceChrome::containerGradient($systemAccent, $systemDark),
    ],
    [$ofTheme, $ofOther],
    'window background: the theme\'s colours at rest on its Space, the plain ones at rest on the other',
);
check(
    count($onTheWay) === 2 && $onTheWay !== $ofTheme && $onTheWay !== $ofOther,
    'window background: between the two a moment after the Space changes, not jumped: '
        . implode(' ', array_map(static fn(int $rgb): string => sprintf('%06x', $rgb), $onTheWay)),
);
$themed->switchSpace($themeSpace);
$chrome->frame(1);
$chromeBackground(2000);
$reopened = new BrowserState(BrowserProfiles::open($themeFile));
same(
    [324.0, $stops],
    [$reopened->sidebarWidth, $reopened->activeTheme()->stops(true)],
    'width and Space theme survive reopening disk store',
);
same(
    [$themed->activeTheme()->texture, $themed->activeTheme()->grain],
    [$reopened->activeTheme()->texture, $reopened->activeTheme()->grain],
    'noise texture and amount survive reopening',
);
$hashes = [];
foreach (\AgcBrowser\BrowserTheme::TEXTURES as $kind) {
    $image = \AgcBrowser\BrowserThemeTexture::image($kind);
    $hashes[] = hash('sha256', $image->pixels());
    check($image === \AgcBrowser\BrowserThemeTexture::image($kind), 'noise tile is cached: ' . $kind);
}
same(4, count(array_unique($hashes)), 'four textures have distinct pixel data');
$reopened->openThemeEditor();
$reopened->resetTheme();
same(null, $reopened->activeTheme(), 'reset restores native default background');
unset($chrome, $themed, $reopened, $themeProfiles);
unlink($themeFile);
// Browser hover actions use real row hit regions and do not select the
// row being closed. The saved identity stays while a live page unloads.
$rows = new BrowserState(BrowserProfiles::memory());
$first = $modelTab($rows, 'https://first.example/');
$rows->tabs->titleChanged($first, 'First Ordinary');
$second = $modelTab($rows, 'https://second.example/');
$rows->tabs->titleChanged($second, 'Second Ordinary');
$rowsUI = new Headless(Content::file(__DIR__ . '/../view.php', $rows)->view, 1120, 760);
$rowsUI->frame(3);
check($rowsUI->byLabel('Close: First Ordinary') === null, 'ordinary close hidden before hover');
$rowsUI->hover(...$rowsUI->middle($rowsUI->byText('First Ordinary')));
$rowsUI->frame(3);
check($rowsUI->byLabel('Close: First Ordinary') !== null, 'ordinary close appears on hovered row');
$rowsUI->clickLabel('Close: First Ordinary');
\MyPHP\App::dispatch();
$rowsUI->frame(3);
check(
    !isset($rows->tabs->items[$first]) && $rows->tabs->selection === $second,
    'hover close removes only hovered unselected tab',
);
$p = $modelTab($rows, 'https://pinned.example/home');
$rows->tabs->titleChanged($p, 'Pinned Home');
$rows->pinTab($p, \AgcBrowser\BrowserSavedItems::PINNED);
$savedId = $rows->tabs->items[$p]['savedId'];
$rows->tabs->selection = $second;
$rows->selectionChanged();
$rowsUI->frame(3);
$rowsUI->hover(...$rowsUI->middle($rowsUI->byText('Pinned Home')));
$rowsUI->frame(3);
check($rowsUI->byLabel('Unload: Pinned Home') !== null, 'loaded pinned row exposes unload');
$pinNode = $rowsUI->byText('Pinned Home')->id;
$rowsUI->clickLabel('Unload: Pinned Home');
\MyPHP\App::dispatch();
$rowsUI->frame(3);
check(
    !isset($rows->tabs->items[$p]) && isset($rows->saved->items[$savedId]) && $rows->tabs->selection === $second,
    'unload keeps saved destination and other selection',
);
same($pinNode, $rowsUI->byText('Pinned Home')->id, 'saved row identity is stable through unload');
$rowsUI->hover(...$rowsUI->middle($rowsUI->byText('Pinned Home')));
$rowsUI->frame(3);
check($rowsUI->byLabel('Close: Pinned Home') !== null, 'unloaded pinned row exposes remove');
$rowsUI->clickLabel('Close: Pinned Home');
\MyPHP\App::dispatch();
$rowsUI->frame(3);
check(
    !isset($rows->saved->items[$savedId]) && $rows->tabs->selection === $second,
    'closing unloaded row deletes saved metadata only',
);
$f = $modelTab($rows, 'https://favorite.example/home');
$rows->tabs->titleChanged($f, 'Favorite Home');
$rows->pinTab($f, \AgcBrowser\BrowserSavedItems::FAVORITE);
$fid = $rows->tabs->items[$f]['savedId'];
$rows->tabs->addressChanged($f, 'https://favorite.example/home/?q=1#part');
check(!$rows->savedHasLeftHome($fid), 'query/fragment and trailing slash do not leave home');
$rows->tabs->addressChanged($f, 'https://favorite.example:8443/home');
check($rows->savedHasLeftHome($fid), 'changed origin requires home reset');
$rows->tabs->addressChanged($f, 'https://favorite.example/another');
$rows->tabs->titleChanged($f, 'Current Favorite');
$rowsUI->frame(3);
check(
    $rows->savedDisplayTitle($fid) === 'Current Favorite' && $rows->saved->get($fid)->title === 'Favorite Home',
    'live label is distinct from saved title',
);
$rowsUI->hover(...$rowsUI->middle($rowsUI->byLabel('Current Favorite')));
$rowsUI->frame(3);
check(
    $rowsUI->byLabel('Reset to Pinned URL: Current Favorite') === null,
    'favorite tile hover stays free of reset buttons when away from home',
);

// Persistent folders, nested folders (max depth 5), alphabetize, and drag reordering.
$folderFile = tempnam(sys_get_temp_dir(), 'agc-folders-');
unlink($folderFile);
$folderProfiles = BrowserProfiles::open($folderFile);
$fState = new BrowserState($folderProfiles);
$space = $fState->spaces->selection;
$f1 = $fState->createFolder(null, true, 'Projects');
$f2 = $fState->createFolder($f1, null, 'Frontend');
$f3 = $fState->createFolder($f2, null, 'Components');
$f4 = $fState->createFolder($f3, null, 'Buttons');
$f5 = $fState->createFolder($f4, null, 'Primary');
check(
    $f1 !== null && $f5 !== null && $fState->saved->folderDepth($f5) === 4 && $fState->saved->folderHeight($f1) === 5,
    '5 levels of nested folders allowed',
);
same(
    null,
    $fState->createFolder($f5, null, 'Too Deep'),
    '6th folder nesting level rejected per Nook maxFolderDepth = 5',
);
check($fState->showError, 'rejected nesting reports user-facing error');
$fState->showError = false;
$subTab = $modelTab($fState, 'https://button.example/');
$fState->tabs->titleChanged($subTab, 'Button Spec');
$fState->pinTab($subTab, \AgcBrowser\BrowserSavedItems::PINNED, $f5);
$subSaved = $fState->tabs->items[$subTab]['savedId'];
same(5, $fState->saved->folderDepth($subSaved), 'pinned tab allowed inside 5th level folder');

// Cycle guard: cannot move $f1 into its descendant $f3.
$fState->moveSaved($f1, \AgcBrowser\BrowserSavedItems::FOLDER, $f3);
same(null, $fState->saved->get($f1)->parentId, 'cycle move rejected');
check($fState->showError, 'cycle move reports user-facing error');
$fState->showError = false;

// Add sibling tabs and a subfolder into $f1 and test Nook's alphabetize (folders first, then tabs by title).
$tZ = $modelTab($fState, 'https://z.example/');
$fState->tabs->titleChanged($tZ, 'Zebra Docs');
$fState->pinTab($tZ, \AgcBrowser\BrowserSavedItems::PINNED, $f1);
$tA = $modelTab($fState, 'https://a.example/');
$fState->tabs->titleChanged($tA, 'Alpha Docs');
$fState->pinTab($tA, \AgcBrowser\BrowserSavedItems::PINNED, $f1);
$fSubB = $fState->createFolder($f1, true, 'Backend');
$fState->alphabetizeFolder($f1);
$kids1 = array_map(fn($r) => $r->title, $fState->saved->children($space, $f1));
same(
    ['Backend', 'Frontend', 'Alpha Docs', 'Zebra Docs'],
    $kids1,
    'alphabetize sorts folders first then tabs case-insensitively',
);

// UI rendering of folders, 20pt indentation per depth, collapse/expand without losing active tab selection.
$ord1 = $modelTab($fState, 'https://ord1.example/');
$fState->tabs->titleChanged($ord1, 'Ord One');
$ord2 = $modelTab($fState, 'https://ord2.example/');
$fState->tabs->titleChanged($ord2, 'Ord Two');
$fState->tabs->selection = $ord1;
$fState->selectionChanged();
$fUI = new Headless(Content::file(__DIR__ . '/../view.php', $fState)->view, 1120, 760);
$fUI->frame(3);
$projNode = $fUI->byText('Projects');
$backNode = $fUI->byText('Backend');
$compNode = $fUI->byText('Components');
check($projNode !== null && $backNode !== null && $compNode !== null, 'nested folders render in sidebar outline');
check(
    $fUI->rect($backNode)[0] >= ($fUI->rect($projNode)[0] + 19)
    && $fUI->rect($compNode)[0] >= ($fUI->rect($backNode)[0] + 19),
    'nested folders indent by 20pt per depth level',
);
// A frame leaves the collector nothing: the outlines are built every frame, and a closure that holds itself (use (&$walk)) left a cycle each time.
gc_collect_cycles();
$fUI->frame(20);
same(
    0,
    gc_collect_cycles(),
    'twenty frames of a window with nested folders, pinned and ordinary tabs leave no reference cycles',
);

// Clicking a folder row toggles collapse/expand and keeps $ord1 selected.
$fUI->clickText('Projects');
$fUI->frame(3);
check(
    !$fState->saved->get($f1)->open && $fUI->byText('Backend') === null && $fState->tabs->selection === $ord1,
    'clicking folder row collapses it and preserves active tab selection',
);
$fUI->clickText('Projects');
$fUI->frame(3);
check($fState->saved->get($f1)->open && $fUI->byText('Backend') !== null, 'clicking collapsed folder expands it again');

// Drag reordering: ordinary tabs, favorites, and pinned items.
[$ox, $oy] = $fUI->middle($fUI->byText('Ord One'));
$fUI->press($ox, $oy);
$fUI->drag($ox, $oy + 45);
$fUI->release($ox, $oy + 45);
$fUI->frame(3);
same([$ord2, $ord1], array_column($fState->visibleTabs(), 'id'), 'pointer drag reorders ordinary tabs');

$favA = $modelTab($fState, 'https://fa.example/');
$fState->tabs->titleChanged($favA, 'Fav A');
$fState->pinTab($favA, \AgcBrowser\BrowserSavedItems::FAVORITE);
$favAId = $fState->tabs->items[$favA]['savedId'];
$favB = $modelTab($fState, 'https://fb.example/');
$fState->tabs->titleChanged($favB, 'Fav B');
$fState->pinTab($favB, \AgcBrowser\BrowserSavedItems::FAVORITE);
$favBId = $fState->tabs->items[$favB]['savedId'];
$fUI->frame(3);
[$fx, $fy] = $fUI->middle($fUI->byLabel('Fav A'));
$fUI->press($fx, $fy);
$fUI->drag($fx + 65, $fy);
$fUI->release($fx + 65, $fy);
$fUI->frame(3);
same(
    [$favBId, $favAId],
    array_map(fn($r) => $r->savedId, $fState->saved->inSpace($space, \AgcBrowser\BrowserSavedItems::FAVORITE)),
    'pointer drag reorders favorite tiles',
);

// Dragging a pinned tab onto a folder drops it into that folder.
$rootPin = $modelTab($fState, 'https://rootpin.example/');
$fState->tabs->titleChanged($rootPin, 'Root Pinned');
$fState->pinTab($rootPin, \AgcBrowser\BrowserSavedItems::PINNED);
$rootPinSaved = $fState->tabs->items[$rootPin]['savedId'];
$fState->setAllFoldersOpen(false);
$fUI->frame(3);
$fState->dragPinnedRow($rootPinSaved, -38.0);
same($f1, $fState->dropTargetFolderId, 'dragging over folder targets it');
$fState->endDragPinnedRow($rootPinSaved, -38.0);
same(
    $f1,
    $fState->saved->get($rootPinSaved)->parentId,
    'releasing over folder moves pinned item inside it and opens folder',
);

// Reopen store from disk and verify folder tree, open states, and order persisted.
$reopenedFolders = new BrowserState(BrowserProfiles::open($folderFile));
same(
    ['Backend', 'Frontend', 'Alpha Docs', 'Zebra Docs', 'Root Pinned'],
    array_map(fn($r) => $r->title, $reopenedFolders->saved->children($space, $f1)),
    'folder children and order survive disk reload',
);
same(
    [$favBId, $favAId],
    array_map(fn($r) => $r->savedId, $reopenedFolders->saved->inSpace($space, \AgcBrowser\BrowserSavedItems::FAVORITE)),
    'favorite drag order survives disk reload',
);

// Deleting a folder closes live tabs inside its subtree and removes all descendant records.
$fState->removeSaved($f1);
check(
    !isset($fState->saved->items[$f1])
    && !isset($fState->saved->items[$f5])
    && !isset($fState->saved->items[$subSaved])
    && !isset($fState->tabs->items[$subTab]),
    'deleting folder removes subtree and closes live tabs inside it',
);
unset($fUI, $fState, $reopenedFolders, $folderProfiles);
unlink($folderFile);

// Tab session persistence, lazy restore, closed-tab stack, Space switching and chrome shortcuts.
$sessionFile = tempnam(sys_get_temp_dir(), 'agc-session-');
unlink($sessionFile);
$sessProfiles = BrowserProfiles::open($sessionFile);
$sState = new BrowserState($sessProfiles);
$sp1 = $sState->spaces->selection;
$sp2 = $sState->spaces->create('Second Space', null);
$st1 = $modelTab($sState, 'https://one.example/');
$sState->tabs->titleChanged($st1, 'Tab One');
$st2 = $modelTab($sState, 'https://two.example/');
$sState->tabs->titleChanged($st2, 'Tab Two');
$sState->tabs->selection = $st1;
$sState->selectionChanged();
$sState->switchSpace($sp2);
$st3 = $modelTab($sState, 'https://three.example/');
$sState->tabs->titleChanged($st3, 'Tab Three');
$sHist = json_encode([
    'entries' => [
        ['url' => 'https://three.example/start', 'title' => 'Start'],
        ['url' => 'https://three.example/', 'title' => 'Tab Three'],
    ],
    'index' => 1,
]);
new \ReflectionProperty(BrowserState::class, 'tabHistory')->setValue($sState, [$st3 => $sHist]); // as Chromium's back list reads once the page commits
$sState->persistSession();
// Reopen from disk: ordinary tabs restore lazily (showWeb=false, loading=false, no views).
$restored = new BrowserState(BrowserProfiles::open($sessionFile));
same($sp2, $restored->spaces->selection, 'active Space restored');
same(3, count($restored->tabs->items), 'ordinary tabs across both Spaces restored');
check(
    $restored->activeView() === null
    && !($restored->tabs->active()['showWeb'] ?? true)
    && !($restored->tabs->active()['loading'] ?? true),
    'restored tabs start unloaded without spawning renderers',
);
same('https://three.example/', $restored->tabs->displayAddress(), 'restored active tab URL populates address bar');
$sPending = new \ReflectionProperty(BrowserState::class, 'pendingHistory')->getValue($restored);
same(
    [['https://three.example/start', 'https://three.example/'], 1],
    [array_column(array_values($sPending)[0]['entries'] ?? [], 'url'), array_values($sPending)[0]['index'] ?? null],
    'a restored tab keeps its back list, put back as it first loads',
);
$restored->persistSession();
same(
    $sHist,
    array_values(array_filter(
        array_map(static fn($r) => $r->history, BrowserProfiles::open($sessionFile)->sessionTabs()->ordered()),
        static fn(string $h) => $h !== '',
    ))[0] ?? null,
    'a tab restored and not loaded since keeps its back list across another restart',
);
// A Favorite or pinned page keeps the page it last showed and its back list (Nook's DeviceState.openPages).
$sFav = $restored->saved->create(
    $restored->spaces->selection,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://home.example/',
    'Home',
);
$sFavTab = $restored->tabs->add(
    'https://home.example/',
    false,
    $restored->activeProfile(),
    $restored->spaces->selection,
    $sFav,
);
$sFavHist = json_encode([
    'entries' => [
        ['url' => 'https://home.example/', 'title' => 'Home'],
        ['url' => 'https://home.example/page', 'title' => 'Page'],
    ],
    'index' => 1,
]);
new \ReflectionProperty(BrowserState::class, 'tabHistory')->setValue($restored, [$sFavTab => $sFavHist]);
$sNavigated = new \ReflectionMethod(BrowserState::class, 'navigated');
new \ReflectionProperty(BrowserState::class, 'views')->setValue($restored, []); // no page: the back list is the one Chromium gave before
$sNavigated->invoke($restored, $sFavTab, 'https://home.example/page');
same(
    $sFavHist,
    BrowserProfiles::open($sessionFile)->savedItems()->items[$sFav]->history ?? null,
    'a Favorite keeps the page it showed and its back list across a restart',
);
// Open at quit, it is open again; at startup only the last tab and (in favoritesAndSpace) the current Space's ordinary tabs warm — favorites and pinned tabs load when selected (Nook BrowserManager.applyStartupLoadMode, rev ccee7362).
$sPinned = $restored->saved->create(
    $restored->spaces->selection,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://pinned.example/',
    'Pinned',
);
$restored->tabs->add(
    'https://pinned.example/',
    false,
    $restored->activeProfile(),
    $restored->spaces->selection,
    $sPinned,
);
$restored->persistSession();
$sAgain = new BrowserState(BrowserProfiles::open($sessionFile));
$sAgainFav = array_key_first(array_filter($sAgain->tabs->items, static fn(array $t) => $t['savedId'] === $sFav));
$sAgainPinned = array_key_first(array_filter($sAgain->tabs->items, static fn(array $t) => $t['savedId'] === $sPinned));
check(
    $sAgainFav !== null && !$sAgain->tabs->items[$sAgainFav]['showWeb'],
    'a Favorite open at quit is open again after a restart, unloaded',
);
same(
    'https://home.example/page',
    new \ReflectionProperty(BrowserState::class, 'pendingHistory')->getValue($sAgain)[$sAgainFav]['entries'][1]['url']
    ?? null,
    'its back list waits to be put back as it loads',
);
$sLoads = new \ReflectionProperty(BrowserState::class, 'backgroundLoads');
$sRecent = new \ReflectionProperty(BrowserState::class, 'recentTabIds')->getValue($sAgain);
same('favoritesAndSpace', $sAgain->startupLoadMode, 'On Startup is Last Tab, Favorites & Space unless set, as Nook');
$sAgain->tabs->selection = '';
$sAgain->startBackgroundLoads(); // headless: the queue made, the first waits its 0.35 s
$sQueue = $sLoads->getValue($sAgain);
same($sRecent[0] ?? null, $sQueue[0] ?? null, 'the last tab warms first');
check(
    !in_array($sAgainFav, $sQueue, true) && !in_array($sAgainPinned, $sQueue, true),
    'unselected Favorites and pinned tabs do not warm on startup, matching Nook applyStartupLoadMode',
);
same(
    array_values(array_unique(array_filter([$sRecent[0] ?? null, ...array_column($sAgain->visibleTabs(), 'id')]))),
    $sQueue,
    'favoritesAndSpace warms only the last tab and the current Space\'s ordinary tabs',
);
$sFavMode = new BrowserState(BrowserProfiles::open($sessionFile));
$sFavMode->setStartupLoadMode('favorites');
$sFavMode->tabs->selection = '';
$sFavMode->startBackgroundLoads();
same(
    array_slice($sRecent, 0, 1),
    $sLoads->getValue($sFavMode),
    'Last Tab & Favorites skips unselected Favorites and Space tabs, matching Nook',
);
$sNothing = new BrowserState(BrowserProfiles::open($sessionFile));
$sNothing->setStartupLoadMode('nothing');
$sNothing->tabs->selection = '';
$sNothing->startBackgroundLoads();
same('nothing', BrowserProfiles::open($sessionFile)->startupLoadMode(), 'On Startup persists');
same(array_slice($sRecent, 0, 1), $sLoads->getValue($sNothing), 'Last Tab Only warms the last tab alone');
$sNothing->setStartupLoadMode('favoritesAndSpace');
same(
    [null, null, null],
    [
        BrowserState::sessionHistory(''),
        BrowserState::sessionHistory('{"entries":[{"url":"https://a.test/"}],"index":0}'),
        BrowserState::sessionHistory('{"entries":[{"url":"https://a.test/","title":""}],"index":3}'),
    ],
    'a back list not of its shape is none',
);
$restored->switchAdjacentSpace(1);
same($sp1, $restored->spaces->selection, 'Next Space wraps to first Space');
same(
    ['Tab One', 'Tab Two'],
    array_column($restored->visibleTabs(), 'title'),
    'Space ordinary tab order and titles preserved',
);
same('Tab One', $restored->tabs->active()['title'] ?? null, 'per-Space selected tab restored');
$restored->switchAdjacentSpace(-1);
same($sp2, $restored->spaces->selection, 'Previous Space wraps back');
// Closed tab stack.
check(!$restored->canReopenClosedTab(), 'closed tab stack starts empty');
$closingId = $restored->tabs->selection;
$restored->closeTab($closingId);
check(
    $restored->canReopenClosedTab() && $restored->visibleTabs() === [],
    'closing ordinary tab records it in closed stack',
);
// Toggle sidebar & Space menu shortcuts.
same(\NavigationSplitViewVisibility::all, $restored->visibility, 'sidebar starts visible');
$restored->toggleSidebar();
same(\NavigationSplitViewVisibility::detailOnly, $restored->visibility, 'toggleSidebar hides sidebar');
$restored->toggleSidebar();
same(\NavigationSplitViewVisibility::all, $restored->visibility, 'toggleSidebar shows sidebar');
$spMenu = $restored->spaceMenu();
same(
    ['CmdOrCtrl+Alt+Right', 'CmdOrCtrl+Alt+Left'],
    [$spMenu[0]->accelerator, $spMenu[1]->accelerator],
    'Spaces menu exposes Next/Previous Space shortcuts',
);
same('Ctrl+1', $spMenu[3]->accelerator, 'Spaces menu exposes Ctrl+1..9 shortcuts');
$appMenu = new BrowserApplication(BrowserProfiles::memory())->menu();
same(
    'CmdOrCtrl+Shift+T',
    $appMenu->itemById('browser-reopen-tab')?->accelerator,
    'Reopen Closed Tab shortcut registered',
);
same('CmdOrCtrl+Shift+C', $appMenu->itemById('browser-copy-url')?->accelerator, 'Copy Current URL shortcut registered');
same('CmdOrCtrl+S', $appMenu->itemById('browser-toggle-sidebar')?->accelerator, 'Toggle Sidebar shortcut registered');
// Private window never reads persisted session tabs.
$privFixture = new ReflectionClass(\MyPHP\Plugins\Chromium\PrivateProfile::class)->newInstanceWithoutConstructor();
$privSession = new BrowserState(BrowserProfiles::open($sessionFile), $privFixture);
same([], $privSession->tabs->items, 'private window does not load persisted session tabs');

// Per-profile browsing history, command palette matching, search/delete/clear, and private isolation.
$histFile = tempnam(sys_get_temp_dir(), 'agc-history-');
unlink($histFile);
$hProfiles = BrowserProfiles::open($histFile);
$hWork = $hProfiles->create('WorkHist');
$hState = new BrowserState($hProfiles);
$hDefaultSpace = $hState->spaces->selection;
$hState->history->recordVisit(null, 'https://docs.myphp.ai/guide', 'MyPHP Guide');
$hState->history->recordVisit(null, 'https://docs.myphp.ai/guide', 'MyPHP Guide');
$hState->history->recordVisit(null, 'https://example.org/notes', 'Notes Reference');
$hState->history->recordVisit($hWork, 'https://work.internal/board', 'Work Sprint Board');
// Palette matches only active profile's history and prioritizes visit count / title match.
$hState->openTab();
\MyPHP\App::dispatch();
$hState->address = 'MyPHP';
$hSugs = $hState->addressSuggestions();
same(
    ['typed', 'history:' . $hState->history->search(null, 'MyPHP', 1)[0]->entryId],
    array_column($hSugs, 'id'),
    'command palette suggests matching local history entry',
);
$hState->address = 'Sprint';
same(['typed'], array_column($hState->addressSuggestions(), 'id'), 'history suggestions do not leak across profiles');
$hState->dismissAddress();
// History sheet renders searchable entries and deletes single entry.
$hState->showHistory();
$hUI = new Headless(
    function (\MyPHP\UI\Context $c) use ($hState): void {
        $c->disableAnimations();
        (Content::file(__DIR__ . '/../view.php', $hState)->view)($c);
    },
    1120,
    760,
);
$hUI->frame(3);
check(
    $hUI->byText('MyPHP Guide') !== null
    && $hUI->byText('Notes Reference') !== null
    && $hUI->byText('Work Sprint Board') === null,
    'history sheet shows only active profile entries',
);
$hState->historyQuery = 'Notes';
$hUI->frame(3);
check(
    $hUI->byText('Notes Reference') !== null && $hUI->byText('MyPHP Guide') === null,
    'history sheet filters by search query',
);
$hUI->clickLabel('Delete history: Notes Reference');
\MyPHP\App::dispatch();
$hUI->frame(3);
same(1, count($hState->history->search(null, '', 10)), 'deleting one history entry removes only that entry');
// Reload from disk and verify visit count & per-profile isolation persisted.
$hReloaded = BrowserProfiles::open($histFile)->history();
same(
    [2, 1],
    [$hReloaded->search(null, '', 10)[0]->visitCount, count($hReloaded->search($hWork, '', 10))],
    'history visit counts and profile isolation survive disk reload',
);
// Clear active profile history keeps other profile intact.
$hState->clearCurrentProfileHistory();
same(
    [0, 1],
    [count($hState->history->search(null, '', 10)), count($hState->history->search($hWork, '', 10))],
    'clearing active profile history preserves other profiles',
);
same('CmdOrCtrl+Y', $appMenu->itemById('browser-history')?->accelerator, 'History shortcut Cmd+Y registered');
// Chromium-style full-pane History UI: address display, return-tab restore, day grouping, multi-select delete, synced & private views.
$nowSec = time();
$todayNoon = strtotime(date('Y-m-d', $nowSec) . ' 12:00:00');
$yesterdayNoon = $todayNoon - 86400;
$olderNoon = $todayNoon - (3 * 86400);
$idTodayLate = $hState->history->recordVisit(
    null,
    'https://alpha.example/one',
    'Alpha One',
    ($todayNoon + 3600) * 1000,
);
$idTodayEarly = $hState->history->recordVisit(
    null,
    'https://alpha.example/two',
    'Alpha Two',
    ($todayNoon - 3600) * 1000,
);
$idYesterday = $hState->history->recordVisit(null, 'https://beta.example/post', 'Beta Post', $yesterdayNoon * 1000);
$idOlder = $hState->history->recordVisit(null, 'https://gamma.example/doc', 'Gamma Doc', $olderNoon * 1000);
$grouped = \AgcBrowser\BrowserHistoryView::groupByDay(
    $hState->history->search(null, '', 10),
    $todayNoon,
    'en',
);
same(3, count($grouped), 'history entries group into 3 distinct calendar day cards');
check(
    str_starts_with($grouped[0]['title'], 'Today - ')
    && str_starts_with($grouped[1]['title'], 'Yesterday - ')
    && !str_starts_with($grouped[2]['title'], 'Today - ')
    && !str_starts_with($grouped[2]['title'], 'Yesterday - '),
    'history day cards format Today, Yesterday, and older full dates',
);
same(
    [$idTodayLate, $idTodayEarly],
    array_column($grouped[0]['entries'], 'entryId'),
    'history entries sort newest-first inside each day card',
);
$prevTabId = $hState->tabs->selection;
$hState->showHistory();
same('agc://history', $hState->addressDisplay()['host'], 'History view displays agc://history address');
same('', $hState->tabs->selection, 'showing History clears active tab selection in sidebar');
$hUI->frame(3);
check(
    $hUI->byText('Tabs from other devices') !== null
    && $hUI->byText('Delete browsing data') !== null
    && $hUI->byText('Alpha One') !== null
    && $hUI->byText('Beta Post') !== null
    && $hUI->byText('Gamma Doc') !== null
    && $hUI->byText($grouped[0]['title']) !== null
    && $hUI->byText($grouped[1]['title']) !== null
    && $hUI->byText($grouped[2]['title']) !== null,
    'full-pane History view renders nav rail and all day cards',
);
$hUI->clickLabel('Select history: Alpha One');
$hUI->clickLabel('Select history: Beta Post');
\MyPHP\App::dispatch();
// Cross-profile entry IDs cannot be selected or deleted via deleteMany.
$workEntryId = $hState->history->search($hWork, '', 1)[0]->entryId;
$hState->toggleHistorySelection($workEntryId);
same(2, count($hState->historySelectedIds), 'cross-profile history entry cannot be selected');
$hUI->frame(3);
check(
    $hUI->byText('2 selected') !== null && $hUI->byText('Delete') !== null && $hUI->byText('Cancel') !== null,
    'selecting history rows swaps search pill for selection toolbar',
);
$hState->clearHistorySelection();
same([], $hState->historySelectedIds, 'clearing history selection resets selection bar');
$hState->toggleHistorySelection((string) $idTodayLate);
$hState->toggleHistorySelection((string) $idYesterday);
same(2, $hState->deleteSelectedHistory(), 'deleteSelectedHistory removes checked entries in one transaction');
same(
    [2, 1],
    [count($hState->history->search(null, '', 10)), count($hState->history->search($hWork, '', 10))],
    'bulk history delete removes only selected active-profile entries',
);
$hState->selectHistorySection('synced');
$hUI->frame(3);
check(
    $hUI->byText('Cross-device tab sync is not available yet.') !== null,
    'Tabs from other devices shows honest local-only empty state',
);
$hState->filterHistoryByHost('alpha.example');
same(
    ['history', 'alpha.example'],
    [$hState->historySection, $hState->historyQuery],
    'filterHistoryByHost switches to history and filters by domain',
);
$hState->closeHistory();
same($prevTabId, $hState->tabs->selection, 'closing History restores the previously selected tab');
// Private window exposes no history.
$privHist = new BrowserState(BrowserProfiles::open($histFile), $privFixture);
same([], $privHist->historyEntries(), 'private window exposes no browsing history');
$privHist->showHistory();
$privHistUI = new Headless(
    function (\MyPHP\UI\Context $c) use ($privHist): void {
        $c->disableAnimations();
        (Content::file(__DIR__ . '/../view.php', $privHist)->view)($c);
    },
    1120,
    760,
);
$privHistUI->frame(3);
check(
    $privHistUI->byText('Browsing history is not recorded in private windows.') !== null,
    'private window History view renders private notice',
);
unset($hUI, $privHistUI, $hState, $hReloaded, $privHist, $hProfiles);
unlink($histFile);

// Settings (search engine, restoreSession) and persistent download history.
same(
    'https://duckduckgo.com/?q=myphp%20native',
    NavigationInput::resolve('myphp native', 'duckduckgo'),
    'DuckDuckGo search engine template',
);
same('https://kagi.com/search?q=myphp', NavigationInput::resolve('myphp', 'kagi'), 'Kagi search engine template');
same(
    'https://example.com/path',
    NavigationInput::resolve('example.com/path', 'duckduckgo'),
    'explicit URL still bypasses search engine',
);
$prefFile = tempnam(sys_get_temp_dir(), 'agc-prefs-');
unlink($prefFile);
$prefProfiles = BrowserProfiles::open($prefFile);
$pState = new BrowserState($prefProfiles);
$pState->setSearchEngine('duckduckgo');
$pState->setRestoreSession(false);
$pTab = $modelTab($pState, 'https://kept.example/');
$pState->persistSession();
$pState->downloadProgressed(
    $pTab,
    new DownloadProgress(
        7,
        DownloadStatus::AwaitingDestination,
        'https://example.com/report.pdf',
        '/tmp/report.pdf',
        'report.pdf',
        0,
        1024,
    ),
);
$pState->downloadProgressed(
    $pTab,
    new DownloadProgress(
        7,
        DownloadStatus::Completed,
        'https://example.com/report.pdf',
        '/tmp/report.pdf',
        'report.pdf',
        1024,
        1024,
        0,
        true,
    ),
);
// Duplicate terminal event must not create duplicate history row.
$pState->downloadProgressed(
    $pTab,
    new DownloadProgress(
        7,
        DownloadStatus::Completed,
        'https://example.com/report.pdf',
        '/tmp/report.pdf',
        'report.pdf',
        1024,
        1024,
        0,
        true,
    ),
);
same(1, count($pState->pastDownloads()), 'completed download persisted once');
$pUI = new Headless(
    function (\MyPHP\UI\Context $c) use ($pState): void {
        $c->disableAnimations();
        (Content::file(__DIR__ . '/../view.php', $pState)->view)($c);
    },
    1120,
    760,
);
$pUI->frame(3);
$offers = new ArrayObject();
$offer = static fn() => $offers->append('window');
$pState->presentSettings($offer);
same(['window'], $offers->getArrayCopy(), 'desktop routes the Settings intent to the supplied window host');
check(!$pState->settingsPresented, 'the same request cannot also present a sheet');
$pUI->rt->touch = true;
$pUI->frame(3);
$pState->presentSettings($offer);
$pUI->frame(4);
check(
    $pState->settingsPresented && count($offers) === 1,
    'size-class presentation is independent of the browser engine',
);
$pUI->rt->touch = false;
$pUI->frame(3);
$pState->presentSettings($offer);
check($pState->settingsPresented && count($offers) === 1, 'an open sheet never forks a second presentation');
$pState->settingsPresented = false;
$pUI->frame(3);
// The Settings window (Nook's): its sidebar of tabs, the tab's page beside it, kept through the regular window's state.
$settingsUI = function (BrowserState $s, string $tab = 'general'): array {
    $w = new \AgcBrowser\BrowserSettings(fn() => $s);
    $w->tab = $tab;
    return [
        $w,
        new Headless(
            function (\MyPHP\UI\Context $c) use ($w): void {
                $c->disableAnimations();
                (Content::file(__DIR__ . '/../settings.php', $w)->view)($c);
            },
            \AgcBrowser\BrowserSettings::WIDTH,
            700,
        ),
    ];
};
[$pSettings, $pSetUI] = $settingsUI($pState);
$pSetUI->frame(3);
check(
    $pSetUI->byText('General') !== null
    && $pSetUI->byText('Ad Blocker') !== null
    && $pSetUI->byText('Search Engine') !== null
    && $pSetUI->byText('Restore tabs on startup') !== null
    && $pSetUI->byText('Language, startup, quitting, tabs and the search engine.') !== null,
    'the Settings window lists its tabs and shows General\'s card and controls, as System Settings\' panes',
);
$pSettings->select('adBlocker');
$pSettings->select('links');
$pSettings->goBack();
$pSetUI->frame(3);
same(
    ['adBlocker', ['general'], ['links'], true],
    [$pSettings->tab, $pSettings->back, $pSettings->forward, $pSetUI->byText('Block ads and trackers') !== null],
    'Settings: Back goes to the tab before, Forward is kept, as Nook\'s',
);
$pSettings->select('privacy');
same([[], 'privacy'], [$pSettings->forward, $pSettings->tab], 'Settings: a new pick drops Forward');
$sTabs = array_keys(\AgcBrowser\BrowserSettings::TABS);
sort($sTabs);
$sGrouped = array_merge(...\AgcBrowser\BrowserSettings::GROUPS);
sort($sGrouped);
same(
    [[], $sTabs],
    [array_values(array_filter(\AgcBrowser\BrowserSettings::GROUPS, fn(array $g) => count($g) < 2)), $sGrouped],
    'Settings: every tab in a group once, no group of a single tab, as System Settings\' sidebar',
);
unset($sTabs, $sGrouped);
$pSettings->query = 'sponsor';
$pSetUI->frame(3);
check(
    $pSetUI->byText('Tweaks') !== null && $pSetUI->byText('General') === null,
    'Settings: a search finds a tab by its words, the others go',
);
$pSettings->query = '';
$pSettings->tab = 'general';
$pSettings->back = [];
$pSetUI->frame(3);
// The language of Settings: the browser's catalogs (locales/), the system's language unless one is chosen, and the choice kept.
$catalogKeys = fn(string $tag): array => array_values(array_filter(
    array_keys(json_decode((string) file_get_contents(__DIR__ . "/../locales/$tag.json"), true)),
    fn(string $k) => $k[0] !== '@',
));
$untranslatedKeys = [];
foreach (array_diff(\MyPHP\App::languages(), ['en']) as $tag) {
    foreach (array_diff($catalogKeys('en'), $catalogKeys($tag)) as $key) {
        $untranslatedKeys[] = "$tag: $key";
    }
}
same(
    [
        [
            'en',
            'ar',
            'ca',
            'cs',
            'da',
            'de',
            'el',
            'es',
            'fi',
            'fr',
            'he',
            'hi',
            'hr',
            'hu',
            'id',
            'it',
            'ja',
            'ko',
            'ms',
            'nb',
            'nl',
            'pl',
            'pt-BR',
            'pt-PT',
            'ro',
            'ru',
            'sk',
            'sv',
            'th',
            'tr',
            'uk',
            'vi',
            'zh-Hans',
            'zh-Hant',
        ],
        [
            'English',
            'العربية',
            'català',
            'čeština',
            'dansk',
            'Deutsch',
            'Ελληνικά',
            'español',
            'suomi',
            'français',
            'עברית',
            'हिन्दी',
            'hrvatski',
            'magyar',
            'Indonesia',
            'italiano',
            '日本語',
            '한국어',
            'Melayu',
            'norsk bokmål',
            'Nederlands',
            'polski',
            'português (Brasil)',
            'português europeu',
            'română',
            'русский',
            'slovenčina',
            'svenska',
            'ไทย',
            'Türkçe',
            'українська',
            'Tiếng Việt',
            '简体中文',
            '繁體中文',
        ],
        [],
    ],
    [\MyPHP\App::languages(), array_values(\AgcBrowser\BrowserPreferences::languages()), $untranslatedKeys],
    'languages: the catalogs of locales/, which Settings lists each by the name it calls itself, and every English message is in each',
);
// What macOS says as it asks for a permission is translated by an InfoPlist.strings of each language among the resources, which the build keeps.
$usageKeys = array_values(array_filter(
    array_keys(json_decode((string) file_get_contents(__DIR__ . '/../myphp.json'), true)['macos']['infoPlist']),
    fn(string $key) => str_ends_with($key, 'UsageDescription'),
));
$untranslated = [];
foreach (array_diff(array_keys(\AgcBrowser\BrowserPreferences::languages()), ['en']) as $tag) {
    $strings = \MyPHP\Native\Build\Strings::parse((string) file_get_contents(
        __DIR__ . "/../resources/darwin/$tag.lproj/InfoPlist.strings",
    ));
    foreach ($usageKeys as $key) {
        if (trim($strings[$key] ?? '') === '') {
            $untranslated[] = "$tag: $key";
        }
    }
}
same(
    [5, []],
    [count($usageKeys), $untranslated],
    'language: every usage description of Info.plist is translated for each language the browser is written in',
);
// Chromium asks for Bluetooth as a site signs in with a passkey (Google's sign-in does): without the key macOS ended the browser (TCC).
check(
    in_array('NSBluetoothAlwaysUsageDescription', $usageKeys, true),
    'the bundle tells macOS why the browser uses Bluetooth, which passkey sign-in reaches',
);
same('', $pState->language, 'language: the system\'s until one is chosen');
check($pSetUI->byText('Language') !== null, 'language: Settings has the choice');
$pState->setLanguage('zh-Hans');
$pSetUI->frame(3);
same(
    ['zh-Hans', 'zh-Hans', true, true],
    [
        \MyPHP\App::locale(),
        new ReflectionProperty(BrowserState::class, 'profiles')
            ->getValue($pState)
            ->language(),
        $pSetUI->byText('通用') !== null && $pSetUI->byText('搜索引擎') !== null && $pSetUI->byText('语言') !== null,
        $pSetUI->byText('General') === null,
    ],
    'language: Chinese chosen, the open Settings window says its words in Chinese at once and the choice is kept',
);
$zhMenu = new BrowserApplication(BrowserProfiles::memory())->menu();
same(
    ['新建笔记', '设置…', '清除浏览历史…'],
    [
        $zhMenu->itemById('browser-new-note')?->label,
        $zhMenu->itemById('browser-settings')?->label,
        $zhMenu->itemById('clear-browsing-history')?->label,
    ],
    'language: the menu bar built in Chinese says its items in Chinese',
);
// What code says outside a view is said in the language too: a toast and its count, a site's permission question, an error page's words, a heading of the Library.
$zhOffline = BrowserTabs::classifyLoadError(-102, 'http://localhost:9/');
same(
    [
        '已关闭 3 个标签页',
        'https://cam.example 想使用摄像头和麦克风。',
        'https://both.example 想连接你本地网络上的设备以及这台 Mac 上的 App 和服务。',
        '无法访问此网站',
        'localhost 拒绝了我们的连接请求。',
        'PDF，来自 example.com',
        '3 天前',
    ],
    [
        String(localized: 'Closed {n, plural, one {# tab} other {# tabs}}', n: 3),
        BrowserState::permissionQuestion('https://cam.example', [
            \MyPHP\PermissionRequest::CAMERA,
            \MyPHP\PermissionRequest::MICROPHONE,
        ]),
        BrowserState::permissionQuestion('https://both.example', [
            \MyPHP\PermissionRequest::LOCAL_NETWORK,
            \MyPHP\PermissionRequest::LOOPBACK_NETWORK,
        ]),
        String($zhOffline['title'], ...$zhOffline['words']),
        String($zhOffline['message'], ...$zhOffline['words']),
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::subtitle('a.pdf', 'https://example.com/a.pdf'),
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::days([[
            'started' => (time() - (3 * 86400)) * 1000,
        ]], time())[0]['title'],
    ],
    'language: toasts, the permission question, the error page and the Library\'s headings are said in Chinese',
);
same(
    ['12月4日星期五', '2026年12月4日', '与“关闭标签页”冲突。', '已导入 1 个空间、12 个标签页。'],
    [
        \AgcBrowser\BrowserSidebarMenuArchiveTab::title('2026-12-04', strtotime('2026-12-24 12:00')),
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::days([[
            'started' => strtotime('2026-12-04 12:00') * 1000,
        ]], strtotime('2026-12-24 12:00'))[0]['title'],
        BrowserProfiles::memory()->setShortcut('new_tab', 'CmdOrCtrl+W'),
        String(localized: 'Imported {items}.', items: implode(String(localized: ', '), [
            String(localized: '{n, plural, one {# space} other {# spaces}}', n: 1),
            String(localized: '{n, plural, one {# tab} other {# tabs}}', n: 12),
        ])),
    ],
    'language: the Library\'s dates, a table\'s word inside a sentence and a joined list are said in Chinese',
);
// What the user's pages and spaces are called is no word of the browser's: a tab titled "Use Git" keeps its title, though the catalog has "Use {name}".
$pTitleWas = $pState->tabs->items[$pTab]['title'];
$pState->tabs->titleChanged($pTab, 'Use Git');
$pUI->frame(3);
same(
    ['使用“Git”', true, false, 'Use Git', '新标签页', '[无痕] Use Git'],
    [
        String(localized: 'Use Git'),
        in_array('Use Git', $pUI->texts(), true),
        in_array('使用“Git”', $pUI->texts(), true),
        $pState->tabLabel($pState->tabs->items[$pTab]),
        $pState->tabLabel(['title' => BrowserTabs::NEW_TAB_TITLE, 'titleIsFallback' => true]),
        String(localized: '[Private] {title}', title: 'Use Git'),
    ],
    'language: a page\'s title is shown as it is, a tab with no title yet is called New Tab in the language, and a private window\'s mark is the browser\'s word',
);
$pState->tabs->titleChanged($pTab, $pTitleWas);
$pUI->frame(3);
$pState->setLanguage('en');
$pSetUI->frame(3);
check(
    \MyPHP\App::locale() === 'en' && $pSetUI->byText('General') !== null && $pSetUI->byText('通用') === null,
    'language: and English again',
);
$refused = null;
try {
    $pState->setLanguage('xx');
} catch (\InvalidArgumentException $e) {
    $refused = $e->getMessage();
}
same(
    ['The browser is not written in xx.', 'en'],
    [$refused, $pState->language],
    'language: one the browser is not written in is refused',
);
// Every literal text a view shows is a message of the catalogs: one written into a view and not into locales/en.json fails here.
$viewTexts = [];
$quoted = "'((?:[^'\\\\]|\\\\.)*)'|\"((?:[^\"\\\\$]|\\\\.)*)\"";
$textPatterns = [
    "~\\b(?:Text|Button|Label|Toggle|Section|Picker|LabeledContent|TextField|SecureField|TextEditor|Link|Menu|DisclosureGroup|GroupBox|Tab|NavigationLink|ProgressView|Stepper|Slider|ContentUnavailableView|DatePicker|ColorPicker|ShareLink|Gauge)\\(\\s*(?:$quoted)~",
    "~->(?:help|navigationTitle|accessibilityLabel|accessibilityHint|accessibilityValue|alert|confirmationDialog|badge|searchable|tabItem)\\(\\s*(?:[a-zA-Z]+:\\s*)?(?:$quoted)~",
    "~\\b(?:prompt|placeholder)\\s*:\\s*(?:$quoted)~",
    "~\\bString\\(localized:\\s*(?:$quoted)~", // a text that is no view's: a menu item's label, a dialog's message
];
foreach ([
    ...glob(__DIR__ . '/../src/*.php'),
    ...glob(__DIR__ . '/../src/*/*.php'),
    __DIR__ . '/../view.php',
] as $file) {
    foreach ($textPatterns as $pattern) {
        preg_match_all($pattern, (string) file_get_contents($file), $found, PREG_SET_ORDER);
        foreach ($found as $m) {
            $text = ($m[2] ?? '') !== '' ? stripcslashes($m[2]) : str_replace(["\\'", '\\\\'], ["'", '\\'], $m[1]);
            if (trim($text) !== '') {
                $viewTexts[] = $text;
            }
        }
    }
}
// Not words: symbols and examples of what to type.
$notWords = [
    '-',
    '+',
    '.promo-banner',
    'body { ... }',
    'https://site/search?q={q}',
    'CmdOrCtrl+Shift+K',
    'http://127.0.0.1:47823/mcp',
    '⌘T',
    '→ ',
];
check(
    count(array_unique($viewTexts)) > 300,
    'languages: the literal texts of the views and of String(localized:) are found ('
    . count(array_unique($viewTexts))
    . ')',
);
same(
    [],
    array_values(array_diff(array_unique($viewTexts), $catalogKeys('en'), $notWords)),
    'languages: every literal text of a view is a message of locales/en.json',
);
same(
    [],
    array_values(array_filter(
        array_unique($viewTexts),
        fn(string $text) => preg_match('/^[A-Z][a-z]+( [a-z]+)* $|: $/', $text) === 1,
    )),
    'languages: no text is the start of one put together in code; that is a message with a placeholder',
);
// A text put together in PHP ("Close Tabs Above ({$n})") is no message of the catalogs and shows in English: it is one with a placeholder.
$interpolated = [];
$withVariable = '"((?:[^"\\\\]|\\\\.)*\\$(?:[^"\\\\]|\\\\.)*)"';
foreach ([
    ...glob(__DIR__ . '/../src/*.php'),
    ...glob(__DIR__ . '/../src/*/*.php'),
    __DIR__ . '/../view.php',
] as $file) {
    foreach ($textPatterns as $pattern) {
        preg_match_all(str_replace($quoted, $withVariable, $pattern), (string) file_get_contents($file), $found);
        foreach ($found[1] as $text) {
            $interpolated[] = basename($file) . ': ' . $text;
        }
    }
}
same([], $interpolated, 'languages: no text of a view is put together in PHP; it is a message with a placeholder');
// Every named argument given to a MyPHP options class (OpenDialogOptions, WindowOptions…) is one of its parameters: an
// unknown one throws as the dialog opens, inside a callback of the system's, which ends the app (Install Unpacked Extension…).
$badArgs = [];
foreach ([
    ...glob(__DIR__ . '/../src/*.php'),
    ...glob(__DIR__ . '/../src/*/*.php'),
    __DIR__ . '/../view.php',
    __DIR__ . '/../settings.php',
    __DIR__ . '/../app.php',
] as $file) {
    $code = (string) file_get_contents($file);
    preg_match_all('/new\s+\\\\?(?:MyPHP\\\\)?([A-Z]\w*Options)\(/', $code, $calls, PREG_OFFSET_CAPTURE);
    foreach ($calls[1] as [$class, $at]) {
        if (!class_exists("MyPHP\\$class")) {
            continue;
        }
        $params = array_map(
            static fn(\ReflectionParameter $p) => $p->getName(),
            new \ReflectionMethod("MyPHP\\$class", '__construct')->getParameters(),
        );
        $i = $at + strlen($class) + 1;
        $depth = 1;
        $args = '';
        for (; $i < strlen($code) && $depth > 0; $i++) {
            $ch = $code[$i];
            $depth += $ch === '(' || $ch === '[' ? 1 : ($ch === ')' || $ch === ']' ? -1 : 0);
            if ($depth === 1 || $depth === 0 && $ch !== ')') {
                $args .= $ch;
            } elseif ($depth > 1) {
                $args .= ' ';
            }
        }
        preg_match_all('/(?:^|,)\s*([a-zA-Z_]\w*)\s*:(?!:)/', $args, $named);
        foreach (array_diff($named[1], $params) as $bad) {
            $badArgs[] = basename($file) . ": $class($bad:)";
        }
    }
}
same([], $badArgs, 'every named argument of a MyPHP options class is one of its parameters');
check(
    str_contains(
        $flatSource(__DIR__ . '/../src/State/BrowserStateChromium.php'),
        "->on('audibleChanged', static function (bool \$audible) use (\$weak, \$id): void { \$weak->get()?->setTabAudible(\$id, \$audible); });",
    ),
    'a tab knows whether it plays sound: the page\'s audibleChanged',
);
unset($badArgs, $code, $calls, $params, $named, $args);
// An error the user is told is a message of the catalogs: report()'s, and an exception's ending with a period, which report() shows
// as it is; one without is the program's, which report() logs and says as "The operation couldn’t be completed."
$userErrors = [];
foreach ([...glob(__DIR__ . '/../src/*.php'), ...glob(__DIR__ . '/../src/*/*.php')] as $file) {
    preg_match_all(
        "~(\\breport|Exception)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*\\)~",
        (string) file_get_contents($file),
        $found,
        PREG_SET_ORDER,
    );
    foreach ($found as [, $call, $text]) {
        $text = str_replace(["\\'", '\\\\'], ["'", '\\'], $text);
        if ($call === 'report' || str_ends_with($text, '.')) {
            $userErrors[] = $text;
        }
    }
}
check(
    count(array_unique($userErrors)) >= 40,
    'languages: the errors the user is told are found (' . count(array_unique($userErrors)) . ')',
);
same(
    [],
    array_values(array_diff(array_unique($userErrors), $catalogKeys('en'))),
    'languages: every error the user is told is a message of locales/en.json',
);
check(
    in_array('The operation couldn’t be completed.', $catalogKeys('en'), true),
    'languages: the words for an error not written for the user are a message too',
);
// A view that says one of two texts names both in its call: Text($searching ? 'No downloads found' : 'No downloads yet').
$eitherTexts = [];
foreach ([
    ...glob(__DIR__ . '/../src/*.php'),
    ...glob(__DIR__ . '/../src/*/*.php'),
    __DIR__ . '/../view.php',
] as $file) {
    preg_match_all(
        "~(?:\\b(?:Text|Button|Label|Toggle)\\(|->help\\()\\(?[^,'\"()]*(?:\\([^()]*\\))?[^,'\"()]*\\?\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*:\\s*'((?:[^'\\\\]|\\\\.)*)'~",
        (string) file_get_contents($file),
        $found,
        PREG_SET_ORDER,
    );
    foreach ($found as $m) {
        $eitherTexts[] = $m[1];
        $eitherTexts[] = $m[2];
    }
}
check(
    count($eitherTexts) >= 16,
    'languages: the views that say one of two texts are found (' . count($eitherTexts) . ')',
);
same(
    [],
    array_values(array_diff(array_unique($eitherTexts), $catalogKeys('en'))),
    'languages: both texts of a view that says one of two are messages of locales/en.json',
);
// A word said through a variable is no literal the search above finds: the tables' words are messages too.
$tabsClass = new ReflectionClass(BrowserTabs::class);
$stateClass = new ReflectionClass(BrowserState::class);
$certificateWords = BrowserTabs::classifyLoadError(-202, 'https://badcert.example/');
$tableWords = [
    $tabsClass->getConstant('NET_ERROR_HEADING'),
    $tabsClass->getConstant('NET_ERROR_SUMMARY'),
    ...array_merge(...array_map(fn(array $row) => [
        $row[1],
        $row[2],
    ], array_values($tabsClass->getConstant('NET_ERRORS')))),
    $certificateWords['title'],
    $certificateWords['message'],
    ...array_values(BrowserState::PERMISSION_LABELS),
    ...array_values($stateClass->getConstant('PERMISSION_NETWORK_TARGETS')),
    ' and ',
    ' and to ',
    ...array_map(fn(\MyPHP\SitePermissionState $state) => ucfirst($state->value), \MyPHP\SitePermissionState::cases()),
    ...array_map(\AgcBrowser\BrowserSidebarMenuDownloadsTab::kind(...), [
        'a.dmg',
        'b.pdf',
        'c.png',
        'd.zip',
        'e.mov',
        'f.mp3',
        'g.txt',
        'h',
    ]),
    'Downloading',
    'Paused',
    'Canceled',
    'Interrupted',
    ...array_values(\AgcBrowser\BrowserSpaces::ICONS),
    ...array_column(\AgcBrowser\BrowserShortcuts::ACTIONS, 'label'),
    ...array_column(\AgcBrowser\BrowserFilterLists::CATALOG, 'category'),
    ...array_values(\AgcBrowser\BrowserAppIcons::CATALOG),
    ...array_values(\AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS),
    ...array_values(\AgcBrowser\BrowserPreferences::AUTO_ARCHIVE_OPTIONS),
    ...array_values(BrowserState::CLEANUP_RANGES),
    ...array_values(\AgcBrowser\BrowserBoosts::FONT_FAMILIES),
    ...array_values(\AgcBrowser\BrowserBoosts::SITE_TWEAKS),
    ...array_values(\AgcBrowser\BrowserTheme::APPEARANCES),
    ...array_values(\AgcBrowser\BrowserEaselView::WIDTHS),
    ...array_values(new ReflectionClass(\AgcBrowser\BrowserExtensions::class)->getConstant('PERMISSION_LABELS')),
];
same(
    [],
    array_values(array_diff(array_unique($tableWords), $catalogKeys('en'))),
    'languages: every word of a table said through String(localized:) is a message of locales/en.json',
);
same('CmdOrCtrl+,', $appMenu->itemById('browser-settings')?->accelerator, 'Settings shortcut Cmd+, registered');
$settingsHome = array_values(array_filter(
    $appMenu->items,
    static fn(\MyPHP\MenuItem $top): bool => (
        array_filter($top->submenu, static fn(\MyPHP\MenuItem $i): bool => $i->id === 'browser-settings') !== []
    ),
));
same(
    PHP_OS_FAMILY === 'Darwin' ? 'appMenu' : 'viewMenu',
    count($settingsHome) === 1 ? $settingsHome[0]->role : null,
    'Settings… is in the app menu on macOS (Apple HIG, a SwiftUI Settings scene), and in View elsewhere, once',
);
if (PHP_OS_FAMILY === 'Darwin') {
    same(
        ['about', '', 'browser-settings', '', 'services', '', 'hide', 'hideOthers', 'unhide', '', 'browser-quit'],
        array_map(static fn(\MyPHP\MenuItem $i): string => (
            $i->role !== '' && $i->role !== 'separator'
                ? $i->role
                : (in_array($i->id, ['browser-settings', 'browser-quit'], true) ? $i->id : '')
        ), $settingsHome[0]->submenu),
        'the macOS app menu keeps the standard items around Settings…',
    );
}
check($appMenu->itemById('browser-check-updates') !== null, 'Check for Updates menu item registered');
check($pUI->byLabel('New Version Available') === null, 'UpdateCapsule hidden when no update is available');
$pState->updateVersion = '0.2.0';
$pUI->frame(3);
check(
    $pUI->byLabel('New Version Available') !== null,
    'UpdateCapsule renders in sidebar bottom accessory when an update version is available',
);
$pState->updateVersion = '';
$pUI->frame(2);
$pReloaded = new BrowserState(BrowserProfiles::open($prefFile));
same(
    ['duckduckgo', false, []],
    [$pReloaded->searchEngine, $pReloaded->restoreSession, $pReloaded->tabs->items],
    'search engine and restoreSession=false persist across restart',
);
same('report.pdf', $pReloaded->pastDownloads()[0]->name ?? null, 'download history survives disk reload');
$pReloaded->clearDownloadHistory();
same([], $pReloaded->pastDownloads(), 'clearDownloadHistory empties persisted downloads');
// A store made before downloads kept their address and start time: it opens, the two columns are added, and its record is listed by the time it finished.
$oldDownloadsFile = tempnam(sys_get_temp_dir(), 'agc-old-downloads-');
unlink($oldDownloadsFile);
$oldDownloads = new BrowserState(BrowserProfiles::open($oldDownloadsFile));
$oldDownloads->downloadProgressed(
    'tab-1',
    new DownloadProgress(
        5,
        DownloadStatus::AwaitingDestination,
        'https://old.example/old.zip',
        '/tmp/old.zip',
        'old.zip',
        0,
        8,
    ),
);
$oldDownloads->downloadProgressed(
    'tab-1',
    new DownloadProgress(
        5,
        DownloadStatus::Completed,
        'https://old.example/old.zip',
        '/tmp/old.zip',
        'old.zip',
        8,
        8,
        0,
        true,
    ),
);
$oldFinished = $oldDownloads->pastDownloads()[0]->finishedAt;
unset($oldDownloads);
$oldDb = \MyPHP\Plugins\Sqlite\Sqlite::open($oldDownloadsFile);
$oldDb->execute('ALTER TABLE "BrowserDownloadRecord" DROP COLUMN "url"');
$oldDb->execute('ALTER TABLE "BrowserDownloadRecord" DROP COLUMN "startedAt"');
$oldDb->close();
$oldDownloads = new BrowserState(BrowserProfiles::open($oldDownloadsFile));
same(
    [['old.zip', '', 0, $oldFinished]],
    array_map(static fn(\AgcBrowser\BrowserDownloadRecord $r): array => [
        $r->name,
        $r->url,
        $r->startedAt,
        $r->finishedAt,
    ], $oldDownloads->pastDownloads()),
    'a store made before a download\'s address and start time were kept opens, with neither for the records it has',
);
same(
    [['old.zip', 'Archive', $oldFinished]],
    array_map(static fn(array $d): array => [
        $d['name'],
        $d['detail'],
        $d['started'],
    ], \AgcBrowser\BrowserSidebarMenuDownloadsTab::downloads($oldDownloads)),
    'such a record says what the file is alone, and is listed by the time it finished',
);
unset($oldDownloads, $oldDb);
$privPref = new BrowserState(BrowserProfiles::open($prefFile), $privFixture);
$privPref->downloadProgressed(
    'tab-1',
    new DownloadProgress(
        9,
        DownloadStatus::AwaitingDestination,
        'https://example.com/secret.pdf',
        '/tmp/secret.pdf',
        'secret.pdf',
        0,
        100,
    ),
);
$privPref->downloadProgressed(
    'tab-1',
    new DownloadProgress(
        9,
        DownloadStatus::Completed,
        'https://example.com/secret.pdf',
        '/tmp/secret.pdf',
        'secret.pdf',
        100,
        100,
        0,
        true,
    ),
);
same([], $privPref->pastDownloads(), 'private window never records or exposes persistent download history');
$pState->setIdleUnloadMinutes(15);
// Times on the clock the tabs were touched by (hrtime, from the machine's start): the test's own, now and 1900s before, so
// the other tabs, touched as the test made them, are not idle however long ago the machine started.
$idleNow = hrtime(true) / 1e9;
$idleTab1 = $modelTab($pState, 'https://idle1.example/');
$pState->touchTab($idleTab1, $idleNow - 1900.0);
$idleTab2 = $modelTab($pState, 'https://idle2.example/');
$pState->touchTab($idleTab2, $idleNow);
$pState->tabs->selection = $idleTab2;
$pState->selectionChanged();
same(1, $pState->hibernateIdleTabs($idleNow), 'idle hibernation unloads background tab past threshold only');
check(
    !$pState->tabs->items[$idleTab1]['showWeb'] && $pState->tabs->items[$idleTab2]['showWeb'],
    'active tab stays loaded while idle background tab unloads',
);
$idleTab3 = $modelTab($pState, 'https://dl.example/');
$pState->touchTab($idleTab3, 100.0);
$pState->downloads->update(
    $idleTab3,
    new DownloadProgress(
        11,
        DownloadStatus::AwaitingDestination,
        'https://dl.example/a.bin',
        '/tmp/a.bin',
        'a.bin',
        0,
        100,
    ),
    1_700_000_000_000,
    'default',
);
$pState->downloads->update(
    $idleTab3,
    new DownloadProgress(11, DownloadStatus::Downloading, 'https://dl.example/a.bin', '/tmp/a.bin', 'a.bin', 50, 100),
    1_700_000_000_000,
    'default',
);
$pState->tabs->selection = $idleTab2;
$pState->selectionChanged();
$pState->unloadInactiveTabs();
check(
    $pState->tabs->items[$idleTab3]['showWeb'] && !$pState->tabs->items[$pTab]['showWeb'],
    'background tab with active download is protected from unloading while other inactive tabs unload',
);
$pinUnloadTab = $modelTab($pState, 'https://pin-unload.example/');
$pState->pinTab($pinUnloadTab, \AgcBrowser\BrowserSavedItems::PINNED);
$pinUnloadSaved = $pState->tabs->items[$pinUnloadTab]['savedId'];
check($pState->savedLoaded($pinUnloadSaved), 'live pinned tab reports loaded');
$pState->unloadTab($pinUnloadTab);
check(
    !$pState->savedLoaded($pinUnloadSaved),
    'unloaded pinned tab reports unloaded so hover shows Close (x) instead of Unload (-)',
);
same(15, BrowserProfiles::open($prefFile)->idleUnloadMinutes(), 'idleUnloadMinutes persists across reload');
unset($pUI, $pState, $pReloaded, $privPref, $prefProfiles);
unlink($prefFile);
// Inline tab & folder rename, cross-section drag, and horizontal Space swipe.
$m27 = new BrowserState(BrowserProfiles::memory());
$spA = $m27->spaces->selection;
$spB = $m27->spaces->create('Swipe Space', null);
$tOrd = $modelTab($m27, 'https://ord.example/');
$m27->tabs->titleChanged($tOrd, 'Original Title');
$m27Folder = $m27->createFolder(null, true, 'Old Folder');
$m27UI = new Headless(Content::file(__DIR__ . '/../view.php', $m27)->view, 1120, 760);
$m27UI->frame(3);
// Inline folder rename via TextField.
$m27->startRename($m27Folder, 'Old Folder');
$m27UI->frame(3);
check($m27UI->byLabel('Rename') !== null && $m27->renameFocused, 'inline folder rename mounts focused TextField');
$m27->renameDraft = 'Renamed Folder';
$m27->commitRename();
$m27UI->frame(3);
same('Renamed Folder', $m27->saved->get($m27Folder)->title, 'inline folder rename persists new title');
// Inline tab custom title survives page title update and resets cleanly.
$m27->startRename($tOrd, 'Original Title');
$m27->renameDraft = 'My Custom Tab';
$m27->commitRename();
$m27->tabs->titleChanged($tOrd, 'Updated Page Title');
same('My Custom Tab', $m27->tabLabel($m27->tabs->items[$tOrd]), 'custom tab name overrides page title updates');
$m27->resetTabName($tOrd);
same('Updated Page Title', $m27->tabLabel($m27->tabs->items[$tOrd]), 'resetTabName restores live page title');
// Cross-section drag + live drag indicators: ordinary tab dragged upward into folder or Favorites, pinned into Favorites or unpinned, favorite into Pinned.
$m27->dragOrdinaryTab($tOrd, -180.0);
same(
    [$tOrd, 'favorite'],
    [$m27->draggingRowId, $m27->dropTargetSection],
    'dragging ordinary tab far upward targets Favorites live',
);
$m27->reorderOrdinaryTab($tOrd, -180.0);
$favFromOrd = $m27->tabs->items[$tOrd]['savedId'];
check(
    $favFromOrd !== null
    && $m27->saved->get($favFromOrd)->kind === \AgcBrowser\BrowserSavedItems::FAVORITE
    && $m27->draggingRowId === null,
    'releasing ordinary tab over Favorites promotes it and clears indicators',
);
$m27->dragFavorite($favFromOrd, 0.0, 56.0);
same('pinned', $m27->dropTargetSection, 'dragging favorite downward highlights Pinned target');
$m27->reorderFavorite($favFromOrd, 0.0, 56.0);
same(
    \AgcBrowser\BrowserSavedItems::PINNED,
    $m27->saved->get($favFromOrd)->kind,
    'favorite dragged downward becomes Pinned',
);
$m27->removeSaved($favFromOrd);
$m27->dragOrdinaryTab($tOrd, -90.0);
same(
    [$m27Folder, 'folder'],
    [$m27->dropTargetFolderId, $m27->dropTargetSection],
    'dragging ordinary tab over folder highlights folder live',
);
$m27->reorderOrdinaryTab($tOrd, -90.0);
$pinnedId = $m27->tabs->items[$tOrd]['savedId'];
check(
    $pinnedId !== null && $m27->saved->get($pinnedId)->parentId === $m27Folder,
    'dragging ordinary tab upward onto folder pins it inside that folder',
);
$m27->moveSaved($pinnedId, \AgcBrowser\BrowserSavedItems::PINNED, null, null);
$m27->dragPinnedRow($pinnedId, -60.0);
same('favorite', $m27->dropTargetSection, 'dragging pinned tab upward highlights Favorites target');
$m27->endDragPinnedRow($pinnedId, -60.0);
same(
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    $m27->saved->get($pinnedId)->kind,
    'dragging pinned tab upward past top promotes to Favorites',
);
$m27->reorderFavorite($pinnedId, 0.0, 56.0);
same(
    \AgcBrowser\BrowserSavedItems::PINNED,
    $m27->saved->get($pinnedId)->kind,
    'dragging favorite tile downward moves to Pinned',
);
$m27->endDragPinnedRow($pinnedId, 120.0);
check(
    !isset($m27->saved->items[$pinnedId]) && $m27->tabs->items[$tOrd]['savedId'] === null,
    'dragging pinned tab downward past bottom unpins while keeping live ordinary tab',
);

// Nook v1.7 pointer-rect drag-and-drop: folder thirds (.before/.into/.after open-folder first child), Space Title, Favorites, and outside-sidebar cancel.
$nookDrag = new BrowserState(BrowserProfiles::memory());
$ndFolder = $nookDrag->createFolder(null, true, 'Works');
$ndChild = $nookDrag->tabs->add('https://chatgpt.com/', true, null, $nookDrag->spaces->selection);
$nookDrag->tabs->titleChanged($ndChild, 'ChatGPT');
$nookDrag->pinTab($ndChild, \AgcBrowser\BrowserSavedItems::PINNED, $ndFolder);
$ndRootPin = $nookDrag->tabs->add('https://grok.com/', true, null, $nookDrag->spaces->selection);
$nookDrag->tabs->titleChanged($ndRootPin, 'Grok');
$nookDrag->pinTab($ndRootPin, \AgcBrowser\BrowserSavedItems::PINNED, null);
$ndRootSavedId = $nookDrag->tabs->items[$ndRootPin]['savedId'];
$ndOrd = $nookDrag->tabs->add('https://news.ycombinator.com/', true, null, $nookDrag->spaces->selection);
$nookDrag->tabs->titleChanged($ndOrd, 'HN');
$nookDrag->recordDropRect('sidebar', [0.0, 0.0, 260.0, 720.0]);
$nookDrag->recordDropRect('address-bar', [8.0, 46.0, 244.0, 36.0]);
$nookDrag->recordDropRect('space-title', [8.0, 198.0, 244.0, 36.0]);
$nookDrag->recordDropRect('new-tab', [8.0, 387.5, 244.0, 36.0]);
$resolve = new \ReflectionMethod($nookDrag, 'resolvePointerDrop');
$commit = new \ReflectionMethod($nookDrag, 'commitPointerDrop');
$resolve->invoke($nookDrag, $ndOrd, 'ordinary', 100.0, 250.0); // top 1/3 of Works (246..284)
same(
    ['pinned', 'before', 0],
    [$nookDrag->dropTargetSection, $nookDrag->dropPlacement, $nookDrag->dropDepth],
    'pointer in top third of folder targets .before',
);
check($nookDrag->dropLineY !== null, 'pointer .before shows horizontal drop line');
$resolve->invoke($nookDrag, $ndOrd, 'ordinary', 100.0, 265.0); // middle 1/3 of Works
same(
    ['folder', 'into', $ndFolder, null],
    [$nookDrag->dropTargetSection, $nookDrag->dropPlacement, $nookDrag->dropTargetFolderId, $nookDrag->dropLineY],
    'pointer in middle third of folder targets .into without drop line',
);
$resolve->invoke($nookDrag, $ndOrd, 'ordinary', 100.0, 280.0); // bottom 1/3 of open folder Works
same(
    ['pinned', 'after', 1],
    [$nookDrag->dropTargetSection, $nookDrag->dropPlacement, $nookDrag->dropDepth],
    'pointer in bottom third of open folder indents drop line to child depth',
);
$commit->invoke($nookDrag, $ndOrd, 'ordinary');
$worksKids = $nookDrag->saved->children($nookDrag->spaces->selection, $ndFolder);
same(
    [$nookDrag->tabs->items[$ndOrd]['savedId'], $nookDrag->tabs->items[$ndChild]['savedId']],
    array_map(fn($r) => $r->savedId, $worksKids),
    'dropping after open folder inserts as its first child',
);
$resolve->invoke($nookDrag, $ndRootSavedId, \AgcBrowser\BrowserSavedItems::PINNED, 100.0, 120.0); // Favorites rect (90..190)
same('favorite', $nookDrag->dropTargetSection, 'pointer over Favorites targets favorite zone');
$resolve->invoke($nookDrag, $ndRootSavedId, \AgcBrowser\BrowserSavedItems::PINNED, 100.0, 214.0); // Space Title rect (198..234)
same('space-title', $nookDrag->dropTargetSection, 'pointer over Space Title targets space-title zone');
$resolve->invoke($nookDrag, $ndRootSavedId, \AgcBrowser\BrowserSavedItems::PINNED, 420.0, 260.0); // outside sidebar
same(
    [null, null],
    [$nookDrag->dropTargetSection, $nookDrag->dropLineY],
    'pointer outside sidebar clears drop target cleanly',
);

// Nook SpaceSeparator "↓ Clear" closes inactive ordinary tabs while keeping the active tab; favoriteGridItems previews 1->2 split.
$clr = new BrowserState(BrowserProfiles::memory());
$c1 = $clr->tabs->add('https://one.example/', true, null, $clr->spaces->selection);
$c2 = $clr->tabs->add('https://two.example/', true, null, $clr->spaces->selection);
$c3 = $clr->tabs->add('https://three.example/', true, null, $clr->spaces->selection);
$clr->tabs->selection = $c2;
same([$c1, $c3], $clr->clearableOrdinaryTabs(), 'clearableOrdinaryTabs excludes active tab');
$clr->clearInactiveOrdinaryTabs();
same([$c2], array_map(fn($r) => $r['id'], $clr->visibleTabs()), 'clearInactiveOrdinaryTabs keeps only active tab');
$clr->pinTab($c2, \AgcBrowser\BrowserSavedItems::FAVORITE);
$favList = $clr->saved->inSpace($clr->spaces->selection, \AgcBrowser\BrowserSavedItems::FAVORITE);
$clr->draggingRowId = 'external-tab';
$clr->dropTargetSection = 'favorite';
$clr->dropIndex = 1;
$previewItems = $clr->favoriteGridItems($favList);
same(
    [$favList[0]->savedId, '__fav_placeholder__'],
    array_map(fn($e) => $e['id'], $previewItems),
    'dragging over 1 favorite previews 2 side-by-side tiles',
);

// Regression: dragging an ordinary tab in an empty-pinned space must NOT flip ListView or stick draggingRowId.
$emptyPin = new BrowserState(BrowserProfiles::memory());
$epTab = $emptyPin->tabs->add('https://www.google.com/', true, null, $emptyPin->spaces->selection);
$emptyPin->tabs->titleChanged($epTab, 'Google');
$epH = new \MyPHP\Tests\Headless(Content::file(dirname(__DIR__) . '/view.php', $emptyPin)->view, 1200, 720);
$epH->frame(3);
$epAddr = $epH->byText('www.google.com');
$epSpace = $epH->byText('Personal');
check($epAddr->x < 40 && $epSpace->x < 50, 'address bar host and space title stay left-aligned');
$epRow = $epH->byText('Google');
[$ex, $ey] = $epH->middle($epRow);
$epH->press($ex, $ey);
$epH->drag($ex, $ey - 10);
$epH->drag($ex, $ey - 80);
same($epTab, $emptyPin->draggingRowId, 'dragging tab in empty-pinned space stays active without flipping ListView');
$epH->release($ex, $ey - 80);
$epH->frame(3);
same(
    [null, 1],
    [$emptyPin->draggingRowId, count($emptyPin->saved->items)],
    'releasing drag in empty-pinned space pins tab and clears drag state cleanly',
);

// Regression: clicking an unloaded Favorite/Pinned item keeps its persisted favicon while the live tab is still loading.
$favKeep = new BrowserState(BrowserProfiles::memory());
$fkIcon = \MyPHP\UI\Image::fromPixels(1, 1, "\x11\x22\x33\xff");
$fkSaved = $favKeep->saved->create(
    $favKeep->spaces->selection,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://baidu.com/',
    'Baidu',
);
new \ReflectionProperty($favKeep, 'savedImages')->setValue($favKeep, [$fkSaved => $fkIcon]);
$fkLive = $favKeep->tabs->add('about:blank', true, null, $favKeep->spaces->selection, $fkSaved);
same(
    $fkIcon,
    $favKeep->savedDisplayIcon($fkSaved),
    'savedDisplayIcon keeps persisted favicon while live tab has not loaded a new icon yet',
);

// Regression (AGC-189): saved favorite/pinned icons persist even when Gmail opens at #inbox/<thread> with unread count,
// keep clean cached icons across unread marks and subpath navigation, ignore foreign origins, and backfill restored tabs.
$iconStore = BrowserProfiles::memory();
$iconState = new BrowserState($iconStore);
$updateIcon = new \ReflectionMethod($iconState, 'updateSavedIcon');
$png1 = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGO4o6HxHwAFPAIsDsQvxQAAAABJRU5ErkJggg==',
    true,
);
$png2 = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGPQqLjzHwAExAJ80sraTAAAAABJRU5ErkJggg==',
    true,
);
$img1 = \MyPHP\UI\Image::fromBytes($png1, 128);
$img2 = \MyPHP\UI\Image::fromBytes($png2, 128);
$gmailSaved = $iconState->saved->create(
    $iconState->spaces->selection,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://mail.google.com/mail/u/0/#inbox',
    'Gmail',
);
$gmailTab = $iconState->tabs->add(
    'https://mail.google.com/mail/u/0/#inbox/thread1',
    true,
    null,
    $iconState->spaces->selection,
    $gmailSaved,
);
$iconState->tabs->titleChanged($gmailTab, 'Inbox (1,204) - me@example.com - Gmail');
$updateIcon->invoke($iconState, $gmailTab, 'https://accounts.google.com/signin', $png2, $img2);
same(null, $iconState->saved->get($gmailSaved)->favicon, 'foreign-origin favicon never seeds a saved favorite');
$updateIcon->invoke($iconState, $gmailTab, 'https://mail.google.com/mail/u/0/#inbox/thread1', $png1, $img1);
same(
    $png1,
    $iconState->saved->get($gmailSaved)->favicon?->bytes,
    'missing saved icon seeds on same-origin fragment URL even with unread count in title',
);
same($img1, $iconState->savedIcon($gmailSaved), 'seeded saved icon is immediately cached in memory');
$updateIcon->invoke($iconState, $gmailTab, 'https://mail.google.com/mail/u/0/#inbox', $png2, $img2);
same(
    $png1,
    $iconState->saved->get($gmailSaved)->favicon?->bytes,
    'already-cached saved icon is not overwritten while unread badge is present',
);
$iconState->tabs->titleChanged($gmailTab, 'Inbox - me@example.com - Gmail');
$updateIcon->invoke($iconState, $gmailTab, 'https://mail.google.com/mail/u/0/#inbox/thread2', $png2, $img2);
same(
    $png2,
    $iconState->saved->get($gmailSaved)->favicon?->bytes,
    'clean home page (ignoring fragment) refreshes already-cached saved icon',
);
$pinnedHome = $iconState->saved->create(
    $iconState->spaces->selection,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://example.test/favicon-second',
    'Second',
    $png1,
);
$pinnedTab = $iconState->tabs->add('https://example.test/', true, null, $iconState->spaces->selection, $pinnedHome);
$updateIcon->invoke($iconState, $pinnedTab, 'https://example.test/', $png2, $img2);
same(
    $png1,
    $iconState->saved->get($pinnedHome)->favicon?->bytes,
    'navigating an already-cached pinned page to another path on the same origin keeps its original icon',
);
$iconState->persistSession();
$restartedIcons = new BrowserState($iconStore);
$restoredGmailTab = $restartedIcons->savedTab($gmailSaved);
same(
    null,
    $restartedIcons->tabs->items[$restoredGmailTab]['favicon'],
    'restored tab has no decoded icon before prepareSavedIcons',
);
$restartedIcons->prepareSavedIcons();
check(
    $restartedIcons->savedIcon($gmailSaved) !== null,
    'prepareSavedIcons decodes persisted Gmail favorite icon after restart',
);
same(
    $restartedIcons->savedIcon($gmailSaved),
    $restartedIcons->tabs->items[$restoredGmailTab]['favicon'],
    'prepareSavedIcons backfills already-restored unloaded saved tab icon',
);

// Nook TabTree .tabs interleaving: dragging a Pinned folder between two ordinary tabs below New Tab preserves exact mixed order, and dragging back up restores FOLDER.
$ndOrdA = $nookDrag->tabs->add('https://alpha.example/', true, null, $nookDrag->spaces->selection);
$ndOrdB = $nookDrag->tabs->add('https://beta.example/', true, null, $nookDrag->spaces->selection);
// ordTopY = 387.5 + 30.5 = 418.0 -> Tab A is 418..456, Tab B is 456..494 -> y=450 is bottom half of Tab A (.after Tab A = between A and B).
$resolve->invoke($nookDrag, $ndFolder, \AgcBrowser\BrowserSavedItems::FOLDER, 100.0, 450.0);
same(
    ['ordinary', 'after'],
    [$nookDrag->dropTargetSection, $nookDrag->dropPlacement],
    'dragging folder onto bottom half of Tab A targets between Tab A and Tab B',
);
$commit->invoke($nookDrag, $ndFolder, \AgcBrowser\BrowserSavedItems::FOLDER);
same(
    \AgcBrowser\BrowserSavedItems::TAB_FOLDER,
    $nookDrag->saved->get($ndFolder)->kind,
    'dropping folder below New Tab converts it to TAB_FOLDER',
);
$mixedRoots = array_values(array_map(
    fn($e) => $e['key'],
    array_filter($nookDrag->ordinaryOutline(), fn($e) => $e['depth'] === 0),
));
same(
    ['tab:' . $ndOrdA, 'saved:' . $ndFolder, 'tab:' . $ndOrdB],
    $mixedRoots,
    'ordinaryOutline interleaves folder right between Tab A and Tab B',
);
$resolve->invoke($nookDrag, $ndFolder, \AgcBrowser\BrowserSavedItems::TAB_FOLDER, 100.0, 214.0); // Space Title -> Pinned root
$commit->invoke($nookDrag, $ndFolder, \AgcBrowser\BrowserSavedItems::TAB_FOLDER);
same(
    \AgcBrowser\BrowserSavedItems::FOLDER,
    $nookDrag->saved->get($ndFolder)->kind,
    'dragging tab-folder back above New Tab restores Pinned FOLDER',
);

// Shared Favorites across spaces of the same profile (stay fixed across space switches, isolated by profile).
$shared = new BrowserState(BrowserProfiles::memory());
$sp1 = $shared->spaces->selection;
$sp2 = $shared->spaces->create('Second', null);
$otherProf = $shared->profiles->create('Work');
$spWork = $shared->spaces->create('Work Space', $otherProf);
$sfTab = $shared->tabs->add('https://shared.example/', true, null, $sp1);
$shared->pinTab($sfTab, \AgcBrowser\BrowserSavedItems::FAVORITE);
$sfId = $shared->tabs->items[$sfTab]['savedId'];
$shared->switchSpace($sp2);
same(
    [$sfId],
    array_map(fn($r) => $r->savedId, $shared->profileFavorites()),
    'Favorites stay visible when switching to another space of the same profile',
);
$shared->switchSpace($spWork);
same([], $shared->profileFavorites(), 'Favorites remain isolated between different profiles');
$shared->switchSpace($sp2);
$shared->moveSaved($sfId, \AgcBrowser\BrowserSavedItems::PINNED, null, null);
same(
    [$sp2, \AgcBrowser\BrowserSavedItems::PINNED],
    [$shared->saved->get($sfId)->spaceId, $shared->saved->get($sfId)->kind],
    'dragging a shared Favorite down into Pinned adopts the active space',
);

// Per-space active selection remembers shared Favorites independently: Space 1 -> YouTube, Space 2 -> Baidu.
$ytTab = $shared->tabs->add('https://youtube.com/', true, null, $sp1);
$shared->switchSpace($sp1);
$shared->tabs->selection = $ytTab;
$shared->selectionChanged();
$shared->pinTab($ytTab, \AgcBrowser\BrowserSavedItems::FAVORITE);
$bdTab = $shared->tabs->add('https://baidu.com/', true, null, $sp1);
$shared->pinTab($bdTab, \AgcBrowser\BrowserSavedItems::FAVORITE);
$shared->tabs->selection = $ytTab;
$shared->selectionChanged();
$shared->switchSpace($sp2);
$shared->tabs->selection = $bdTab;
$shared->selectionChanged();
same($bdTab, $shared->tabs->selection, 'Space 2 can select a shared Favorite created in Space 1');
$shared->switchSpace($sp1);
same($ytTab, $shared->tabs->selection, 'switching back to Space 1 restores YouTube selection');
$shared->switchSpace($sp2);
same($bdTab, $shared->tabs->selection, 'switching from Space 1 to Space 2 restores Baidu selection');

// Drive the workspace from the display clock, without dispatching timers.
$motion = new BrowserState(BrowserProfiles::memory());
$origin = $motion->spaces->selection;
$destination = $motion->spaces->create('Motion', null);
$frames = new Headless(Content::file(__DIR__ . '/../view.php', $motion)->view, 1120, 760);
$frames->frame(4);
$flick = static function () use ($motion, $origin): void {
    $motion->switchSpace($origin);
    $motion->handleSidebarScroll(80.0, 1.0, true, false, 1, 10.2);
    $motion->handleSidebarScroll(100.0, 1.0, true, false, 4, 10.22);
    $motion->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.24);
};
$flick();
$started = hrtime(true);
$time = $started + 80_000_000;
$frames->rt->clock = static function () use (&$time): int {
    return $time;
};
$frames->frame(1);
check(
    $motion->spaces->selection === $destination
    && $motion->spaceSwipeOffset > 0.0
    && $motion->spaceSwipeOffset < 100
    && $frames->rt->needsFrame,
    'the frame clock advances one shared Space spring without timers',
);
$sample = $motion->spaceSwipeOffset;
$frames->frame(2);
same($sample, $motion->spaceSwipeOffset, 'repeated passes at the same display time do not advance the spring');
$motion->handleSidebarScroll(0, 12, true, false, 1, 10.4);
$time = $started + 800_000_000;
$frames->frame(2);
same(
    [0.0, null, 0],
    [$motion->spaceSwipeOffset, $motion->spaceSwipeNeighbor, $motion->spaceSwipeSide],
    'a vertical gesture and missed frames cannot strand an outgoing page',
);
foreach (['reduceMotion', 'occluded'] as $flag) {
    $flick();
    $time = hrtime(true) + 8_000_000;
    $frames->rt->$flag = true;
    $frames->frame(2);
    same(
        [$destination, 0.0, null],
        [$motion->spaces->selection, $motion->spaceSwipeOffset, $motion->spaceSwipeNeighbor],
        "$flag snaps to the committed space",
    );
    $frames->rt->$flag = false;
}
$flick();
$motion->handleSidebarScroll(-18, 0, true, false, 1, 10.3);
$held = $motion->spaceSwipeOffset;
$time = hrtime(true) + 800_000_000;
$frames->frame(2);
same($held, $motion->spaceSwipeOffset, 'a horizontal re-grab owns the offset instead of the old spring');
if (getenv('AGC_BENCH_SPACE_MOTION') === '1') {
    $motion->handleSidebarScroll(0, 0, true, false, 16, 10.4);
    $frames->frame(3);
    $samples = [];
    for ($cycle = 0; $cycle < 6; ++$cycle) {
        $flick();
        $epoch = hrtime(true);
        for ($i = 0; $i <= 72; ++$i) {
            $time = $epoch + (int) round(($i * 1e9) / 120);
            $start = hrtime(true);
            $frames->frame(1);
            if ($cycle > 0 && $motion->spaceSwipeNeighbor !== null) {
                $samples[] = (hrtime(true) - $start) / 1e6;
            }
        }
        same(0.0, $motion->spaceSwipeOffset, 'a benchmark sweep reaches rest');
    }
    sort($samples);
    $n = count($samples);
    printf(
        "Space settle: %d active frames, median %.2f ms, p95 %.2f ms\n",
        $n,
        $samples[intdiv($n, 2)],
        $samples[(int) ceil(.95 * $n) - 1],
    );
}
unset($frames, $motion, $flick);

// Diagonal horizontal Space swipe + post-release momentum must never leak dy to vertical ScrollView.
$sw = new BrowserState(BrowserProfiles::memory());
$sw->spaces->create('Second', null);
check(
    $sw->handleSidebarScroll(1.2, 1.0, true, false, 1, 10.00),
    'initial small diagonal jitter with dx is absorbed before axis lock',
);
check($sw->handleSidebarScroll(6.0, 2.0, true, false, 4, 10.02), 'diagonal horizontal swipe locks horizontal');
check($sw->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.04), 'horizontal swipe end is consumed');
check(
    $sw->handleSidebarScroll(1.0, 3.0, true, true, 0, 10.06),
    'post-release diagonal momentum after horizontal swipe is swallowed',
);
check(!$sw->handleSidebarScroll(0.0, 8.0, true, false, 1, 11.00), 'new vertical scroll gesture is not swallowed');
// Horizontal trackpad Space pager: vertical scroll ignored, 1:1 live tracking, neighbor preview, continuous dot progress, edge rubber-band, and phase-ended commit.
check(
    !$m27->handleSidebarScroll(5.0, 40.0, true, false, 1, 10.0) && $m27->spaces->selection === $spA,
    'vertical scroll does not switch Spaces',
);
$m27->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.05);
// Past the first Space a touchpad's fingers draw the Library out and the strip holds still (Nook PlatformPageView onLeadingOverscroll): no rubber band, no wrapping.
$m27->handleSidebarScroll(-40.0, 0.0, true, false, 1, 10.1);
same(
    [0.0, null, 40.0, 'spaces'],
    [$m27->spaceSwipeOffset, $m27->spaceSwipeNeighbor, $m27->libraryDrag, $m27->libraryTab],
    'a pull past the first Space holds the strip and draws the Library out by the fingers\' travel, on its Spaces page',
);
$m27->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.12);
same(
    [false, null, $spA, 0.0],
    [$m27->libraryVisible, $m27->libraryDrag, $m27->spaces->selection, $m27->spaceSwipeOffset],
    'let go 40 points out with no speed it shuts again, on the same Space',
);
// A wheel without phases never draws it out: past the first Space it keeps the pager's rubber band (Nook pages by notches there).
$m27->handleSidebarScroll(-40.0, 0.0, false, false, 0, 10.14);
check(
    $m27->spaceSwipeOffset > 0
    && $m27->spaceSwipeOffset < 4
    && $m27->spaceSwipeNeighbor === null
    && $m27->libraryDrag === null,
    'a wheel past the first Space applies Arc/Nook rubber-band resistance without wrapping',
);
$m27->finishSpaceSwipe(true);
$m27->spaceSwipeOffset = 0.0;
// Swipe left toward second Space ($spB) with Nook's 0.5x stride (180 delta -> -90pt offset).
$m27->handleSidebarScroll(80.0, 1.0, true, false, 1, 10.2);
$m27->handleSidebarScroll(100.0, 1.0, true, false, 4, 10.22);
same(
    [$spB, 1, -90.0],
    [$m27->spaceSwipeNeighbor, $m27->spaceSwipeSide, $m27->spaceSwipeOffset],
    'live horizontal swipe uses Nook 0.5x stride and reveals neighbor Space',
);
check(
    $m27->spaceDotProgress($spB) > 0.3 && $m27->spaceDotProgress($spA) < 0.7,
    'bottom Space dots interpolate continuously during swipe',
);
$m27->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.24);
same($spB, $m27->spaces->selection, 'releasing swipe commits to neighbor Space');
check(
    $m27->spaceSwipeNeighbor === $spA && $m27->spaceSwipeOffset > 0,
    'committed swipe retains outgoing Space for smooth settle slide',
);
$m27->spaceSwipeOffset = 0.0;
$m27->spaceSwipeNeighbor = null;
$m27->spaceSwipeSide = 0;
// Slow drag released at rest (elapsed >= 0.1s -> velocity 0) below 50% snaps back to $spB.
$m27->handleSidebarScroll(-40.0, 0.0, true, false, 1, 10.6);
$m27->handleSidebarScroll(-4.0, 0.0, true, false, 4, 10.75);
$m27->handleSidebarScroll(0.0, 0.0, true, false, 8, 10.76);
same($spB, $m27->spaces->selection, 'slow drag below 50% snaps back without switching');
$m27->spaceSwipeOffset = 0.0;
$m27->spaceSwipeNeighbor = null;
$m27->spaceSwipeSide = 0;
// Fast flick (Nook flingVelocity = 5pt/s) commits back to $spA.
$m27->handleSidebarScroll(-14.0, 0.0, true, false, 1, 11.0);
$m27->handleSidebarScroll(-14.0, 0.0, true, false, 4, 11.025);
check($m27->spaceSwipeVelocity() < -200, 'sliding velocity window computes true pt/s velocity');
$m27->handleSidebarScroll(0.0, 0.0, true, false, 8, 11.03);
same($spA, $m27->spaces->selection, 'fast flick commits Space switch per Nook target rule');
$m27->spaceSwipeOffset = 0.0;
$m27->spaceSwipeNeighbor = null;
$m27->spaceSwipeSide = 0;
// Space header click folds pinned section while keeping active pinned tab visible, and address bar hover shows Copy Link.
$foldTab = $modelTab($m27, 'https://fold.example/');
$m27->tabs->titleChanged($foldTab, 'Folded Pin');
$m27->pinTab($foldTab, \AgcBrowser\BrowserSavedItems::PINNED);
$m27->tabs->selection = $tOrd;
$m27->selectionChanged();
$m27UI->frame(3);
check($m27UI->byText('Folded Pin') !== null, 'pinned item visible before Space fold');
$m27->togglePinnedCollapsed();
$m27UI->frame(3);
check(
    $m27->isPinnedCollapsed() && $m27UI->byText('Folded Pin') === null,
    'folding Space hides unselected pinned items',
);
$m27->tabs->selection = $foldTab;
$m27->selectionChanged();
$m27UI->frame(3);
check($m27UI->byText('Folded Pin') !== null, 'folded Space still shows currently selected pinned tab');
$m27->togglePinnedCollapsed();
$m27UI->frame(3);
$m27->addressHovered = true;
$m27UI->frame(3);
check($m27UI->byLabel('Copy Link') !== null, 'hovered address bar reveals Copy Link button');
$m27UI->rightClick(...$m27UI->middle($m27UI->byLabel('Address')));
$m27UI->frame(2);
same(['Site Settings', 'Copy Link'], $m27UI->menuLabels(), 'secondary click offers address hover commands');
$m27UI->closeMenu();
unset($m27UI, $m27);

// First-launch Onboarding & real Arc / Safari / Dia data importers.
$obFile = tempnam(sys_get_temp_dir(), 'agc-onboarding-');
unlink($obFile);
$obProfiles = BrowserProfiles::open($obFile);
$obState = new BrowserState($obProfiles, skipOnboarding: false);
check($obState->onboardingVisible && $obState->onboardingStage === 0, 'first launch shows stage 0 onboarding');
$obUI = new Headless(Content::file(__DIR__ . '/../view.php', $obState)->view, 1120, 760);
$obUI->frame(2);
check(
    $obUI->byText('Say Hi to AGC Browser') !== null && $obUI->byText('Get Started') !== null,
    'onboarding stage 0 renders welcome screen',
);
$obState->advanceOnboarding();
$obUI->frame(2);
check(
    $obState->onboardingStage === 1
    && $obUI->byText('Transition to AGC Browser') !== null
    && $obUI->byLabel('Import from Arc') !== null,
    'onboarding stage 1 renders Arc/Safari/Dia migration choices',
);
$obState->skipOnboardingImport();
$obUI->frame(2);
check(
    $obState->onboardingStage === 2 && $obUI->byText('Choose your search engine') !== null,
    'skip advances to search engine selection',
);
foreach ([375, 1120] as $width) {
    $obUI->w = $width;
    $obUI->frame(5);
    [$gx, $gy] = $obUI->middle($obUI->byText('Google'));
    [$bx, $by] = $obUI->middle($obUI->byText('Baidu'));
    check(
        $width === 375 ? $gy < $by && $gx > 0 && $bx < $width : $gx < $bx && abs($gy - $by) < 1,
        "engine fit at $width",
    );
    $obUI->click($bx, $by);
    same('baidu', $obState->searchEngine, "last engine selectable at $width");
    $obUI->click($gx, $gy);
    same('google', $obState->searchEngine, "first engine selectable at $width");
}
$obState->advanceOnboarding();
$obUI->frame(2);
check(
    $obState->onboardingStage === 3 && $obUI->byText('All done') !== null && $obUI->byText('Start browsing') !== null,
    'stage 3 renders All done screen',
);
$obState->completeOnboarding();
$obUI->frame(2);
check(
    !$obState->onboardingVisible && $obProfiles->onboardingCompleted(),
    'completing onboarding persists onboardingCompleted',
);
$obReopened = new BrowserState(BrowserProfiles::open($obFile), skipOnboarding: false);
check(!$obReopened->onboardingVisible, 'subsequent launch skips completed onboarding');

// Synthetic Arc StorableSidebar.json + Local State import.
$arcDir = sys_get_temp_dir() . '/agc-arc-fixture-' . bin2hex(random_bytes(4));
mkdir("$arcDir/User Data", 0700, true);
file_put_contents("$arcDir/User Data/Local State", json_encode([
    'profile' => ['info_cache' => ['Default' => ['name' => 'Default'], 'Profile 1' => ['name' => 'WorkArc']]],
]));
file_put_contents("$arcDir/StorableSidebar.json", json_encode([
    'sidebar' => [
        'containers' => [[
            'topAppsContainerIDs' => [['default' => true], 'fav-root'],
            'spaces' => [
                'sp-1',
                [
                    'id' => 'sp-1',
                    'title' => 'Arc Space',
                    'profile' => ['custom' => ['_0' => ['directoryBasename' => 'Profile 1']]],
                    'containerIDs' => ['pinned', 'pin-root', 'unpinned', 'unpin-root'],
                ],
            ],
            'items' => [
                'fav-root',
                ['id' => 'fav-root', 'childrenIds' => ['fav-1']],
                'fav-1',
                [
                    'id' => 'fav-1',
                    'title' => 'Arc Fav',
                    'data' => ['tab' => ['savedURL' => 'https://fav.arc.example/', 'savedTitle' => 'Fav']],
                ],
                'pin-root',
                ['id' => 'pin-root', 'childrenIds' => ['fld-1', 'bad-1']],
                'fld-1',
                ['id' => 'fld-1', 'title' => 'Arc Folder', 'childrenIds' => ['pin-1'], 'data' => ['list' => []]],
                'pin-1',
                [
                    'id' => 'pin-1',
                    'title' => '',
                    'data' => ['tab' => ['savedURL' => 'https://pinned.arc.example/', 'savedTitle' => 'Pinned Arc']],
                ],
                'bad-1',
                ['id' => 'bad-1', 'title' => 'Bad', 'data' => ['tab' => ['savedURL' => 'javascript:alert(1)']]],
                'unpin-root',
                ['id' => 'unpin-root', 'childrenIds' => ['tab-1']],
                'tab-1',
                [
                    'id' => 'tab-1',
                    'title' => 'Open Arc Tab',
                    'data' => ['tab' => ['savedURL' => 'https://open.arc.example/']],
                ],
            ],
        ]],
    ],
]));
$arcCounts = $obState->importFromArc($arcDir);
same(
    ['spaces' => 1, 'favorites' => 0, 'pinned' => 1, 'folders' => 1, 'tabs' => 1, 'history' => 0],
    $arcCounts,
    'Arc import creates Space, named Profile, nested Folder, Pinned and Unpinned tabs while rejecting unsafe URLs',
);

// Synthetic Safari Bookmarks.html + History.json import.
$safariDir = sys_get_temp_dir() . '/agc-safari-fixture-' . bin2hex(random_bytes(4));
mkdir($safariDir, 0700, true);
file_put_contents(
    "$safariDir/Bookmarks.html",
    '<DL><DT><H3>Safari Reading</H3><DL><DT><A HREF="https://safari.example/doc">Safari Doc</A><DT><A HREF="file:///etc/passwd">Unsafe</A></DL></DL>',
);
file_put_contents("$safariDir/History.json", json_encode([
    'metadata' => ['browser_name' => 'Safari'],
    'history' => [['url' => 'https://safari.example/hist', 'title' => 'Safari Visit']],
]));
$safariCounts = $obState->importFromSafari($safariDir);
same(
    ['spaces' => 0, 'favorites' => 0, 'pinned' => 1, 'folders' => 1, 'tabs' => 0, 'history' => 1],
    $safariCounts,
    'Safari import parses nested HTML bookmarks and History.json safely',
);

// Synthetic Dia StorableProfileContainers.json import.
$diaFile = sys_get_temp_dir() . '/agc-dia-fixture-' . bin2hex(random_bytes(4)) . '.json';
file_put_contents($diaFile, json_encode([
    'version' => 1,
    'containers' => [
        [
            'id' => ['profileID' => 'p1', 'container' => ['favorites' => []]],
            'tabs' => [[
                'id' => 'd1',
                'contents' => [[
                    'variant' => [
                        'webContent' => ['_0' => ['url' => 'https://dia-fav.example/', 'title' => 'Dia Fav']],
                    ],
                ]],
            ]],
        ],
        [
            'id' => ['profileID' => 'p1', 'container' => ['window' => ['_0' => 'w1']]],
            'tabs' => [[
                'id' => 'd2',
                'contents' => [[
                    'variant' => [
                        'webContent' => ['_0' => ['url' => 'https://dia-tab.example/', 'title' => 'Dia Tab']],
                    ],
                ]],
            ]],
        ],
    ],
]));
$diaCounts = $obState->importFromDia($diaFile);
same(
    ['spaces' => 0, 'favorites' => 1, 'pinned' => 0, 'folders' => 0, 'tabs' => 1, 'history' => 0],
    $diaCounts,
    'Dia import restores favorites and window tabs',
);
same(
    'Import Browser Data…',
    $appMenu->itemById('browser-import-data')?->label,
    'Import Browser Data menu item registered',
);

// M3.4: LoadErrorView, PageLoadingProgressBar, ToastView, HoverSidebar, TabSwitcher (Ctrl+Tab), Close All Above, and Multi-Tab Selection.
same(
    'offline',
    BrowserTabs::classifyLoadError(-106, 'https://offline.example/')['kind'],
    'ERR_INTERNET_DISCONNECTED classifies as offline',
);
same(
    'hostNotFound',
    BrowserTabs::classifyLoadError(-105, 'https://missing.example/')['kind'],
    'ERR_NAME_NOT_RESOLVED classifies as hostNotFound',
);
same(
    'noAnswer',
    BrowserTabs::classifyLoadError(-118, 'https://timeout.example/')['kind'],
    'ERR_CONNECTION_TIMED_OUT classifies as noAnswer',
);
$certErr = BrowserTabs::classifyLoadError(-202, 'https://badcert.example/');
same('certificate', $certErr['kind'], 'CEF -200..-219 classifies as certificate error');
check(
    str_contains($certErr['message'], 'No exception was added'),
    'certificate error message confirms strict TLS with no bypass',
);
same(
    'other',
    BrowserTabs::classifyLoadError(-300, 'https://err.example/', 'Invalid URL')['kind'],
    'unknown CEF error classifies as other',
);
// The words are Chromium's own error page's: the error's name, its heading and the summary for that error.
$wordsOf = function (int $code, string $url, string $text = ''): array {
    $error = BrowserTabs::classifyLoadError($code, $url, $text);
    return [$error['name'], String($error['title'], ...$error['words']), String($error['message'], ...$error['words'])]; // as the page's Text says them
};
same(
    [
        ['ERR_ADDRESS_UNREACHABLE', 'This site can’t be reached', 'http://192.168.1.9/ is unreachable.'],
        ['ERR_CONNECTION_TIMED_OUT', 'This site can’t be reached', 'slow.example took too long to respond.'],
        ['ERR_CONNECTION_REFUSED', 'This site can’t be reached', 'localhost refused to connect.'],
        [
            'ERR_NAME_NOT_RESOLVED',
            'This site can’t be reached',
            'missing.example’s server IP address could not be found.',
        ],
        ['ERR_INTERNET_DISCONNECTED', 'No internet', 'Check your internet connection and try again.'],
        ['ERR_EMPTY_RESPONSE', 'This page isn’t working', 'mute.example didn’t send any data.'],
        [
            'ERR_INVALID_URL',
            'This site can’t be reached',
            'The webpage at https://err.example/ might be temporarily down or it may have moved permanently to a new web address.',
        ],
        [
            'Error -999',
            'This site can’t be reached',
            'The webpage at https://err.example/ might be temporarily down or it may have moved permanently to a new web address.',
        ],
    ],
    [
        $wordsOf(-109, 'http://192.168.1.9/'),
        $wordsOf(-118, 'https://slow.example/'),
        $wordsOf(-102, 'http://localhost:9/'),
        $wordsOf(-105, 'https://missing.example/'),
        $wordsOf(-106, 'https://offline.example/'),
        $wordsOf(-324, 'https://mute.example/'),
        $wordsOf(-300, 'https://err.example/', 'ERR_INVALID_URL'),
        $wordsOf(-999, 'https://err.example/', 'something else'),
    ],
    'load error: Chromium\'s name, heading and summary for the error; its default for one it has no words for, named by the engine or by number',
);
same(
    ['certificate', 'ERR_CERT_AUTHORITY_INVALID', 'certificate'],
    [
        $certErr['kind'],
        BrowserTabs::classifyLoadError(-202, 'https://badcert.example/', 'ERR_CERT_AUTHORITY_INVALID')['name'],
        BrowserTabs::classifyLoadError(-150, 'https://pinned.example/')['kind'],
    ],
    'load error: a certificate error keeps its kind and the browser\'s words, the engine naming it; a pinned key missing is one',
);

$m34 = new BrowserState(BrowserProfiles::memory());
$m34Sp = $m34->spaces->selection;
$m34T1 = $m34->tabs->add('https://one.example/', true, null, $m34Sp);
$m34->tabs->titleChanged($m34T1, 'One');
$m34->selectionChanged();
$m34T2 = $m34->tabs->add('https://two.example/', true, null, $m34Sp);
$m34->tabs->titleChanged($m34T2, 'Two');
$m34->selectionChanged();
$m34T3 = $m34->tabs->add('https://three.example/', true, null, $m34Sp);
$m34->tabs->titleChanged($m34T3, 'Three');
$m34->selectionChanged();
$m34UI = new Headless(Content::file(__DIR__ . '/../view.php', $m34)->view, 1120, 760);
$m34UI->frame(3);

// Native LoadErrorView renders on failed load and clears on leaveFailedLoad / beginNavigation.
$m34->tabs->update($m34T3, ['loadError' => BrowserTabs::classifyLoadError(-105, 'https://missing.example/')]);
$m34UI->frame(3);
check(
    $m34UI->byText('This site can’t be reached') !== null && $m34UI->byText('ERR_NAME_NOT_RESOLVED') !== null,
    'active tab loadError mounts native LoadErrorView, with the error\'s name',
);
check(
    $m34UI->byText('Try Again') !== null && $m34UI->byText('Go Back') !== null,
    'LoadErrorView exposes Try Again and Go Back when a committed page exists',
);
$m34->leaveFailedLoad($m34T3);
$m34UI->frame(3);
check(
    $m34->tabs->items[$m34T3]['loadError'] === null && $m34UI->byText('This site can’t be reached') === null,
    'leaveFailedLoad dismisses LoadErrorView',
);
$m34->tabs->update($m34T3, ['loadError' => BrowserTabs::classifyLoadError(-106, 'https://offline.example/')]);
$m34->tabs->beginNavigation($m34T3, 'https://fresh.example/');
check($m34->tabs->items[$m34T3]['loadError'] === null, 'beginNavigation clears prior loadError');

// The page's loading indicator: the only loading indication besides Reload turning into Stop. A capsule centred in the
// inset above the page, as wide as the load is far (WebsiteLoadingIndicator's 150 and 300), gone when the load ends.
same(
    [0.0, 0.0, 150.0, 300.0],
    [
        \AgcBrowser\BrowserPageLoadingIndicator::width(null),
        \AgcBrowser\BrowserPageLoadingIndicator::width(['loading' => false, 'loadCommitted' => true]),
        \AgcBrowser\BrowserPageLoadingIndicator::width(['loading' => true, 'loadCommitted' => false]),
        \AgcBrowser\BrowserPageLoadingIndicator::width(['loading' => true, 'loadCommitted' => true]),
    ],
    'loading indicator: no width with no tab and with no load, 150 for a load not yet committed, 300 for a committed one',
);
$loadTabs = new BrowserTabs();
$loadTab = $loadTabs->add('about:blank');
$loadSteps = [[$loadTabs->items[$loadTab]['loading'], $loadTabs->items[$loadTab]['loadCommitted']]];
$loadTabs->beginNavigation($loadTab, 'https://load.example/');
$loadSteps[] = [$loadTabs->items[$loadTab]['loading'], $loadTabs->items[$loadTab]['loadCommitted']];
$loadTabs->commit($loadTab, 'about:blank');
$loadSteps[] = [$loadTabs->items[$loadTab]['loading'], $loadTabs->items[$loadTab]['loadCommitted']];
$loadTabs->commit($loadTab, 'https://load.example/');
$loadSteps[] = [$loadTabs->items[$loadTab]['loading'], $loadTabs->items[$loadTab]['loadCommitted']];
$loadTabs->beginNavigation($loadTab, 'https://next.example/');
$loadSteps[] = [$loadTabs->items[$loadTab]['loading'], $loadTabs->items[$loadTab]['loadCommitted']];
same(
    [[false, false], [true, false], [true, false], [true, true], [true, false]],
    $loadSteps,
    'a tab\'s load: requested, the blank document of a new web view does not commit it, its own document does, the next request starts over',
);
$m34Loading = new ReflectionMethod(BrowserState::class, 'loading');
$m34->tabs->update($m34T3, ['loading' => false, 'loadCommitted' => true]);
$m34Loading->invoke($m34, $m34T3, true, false, false);
same(
    [true, false],
    [$m34->tabs->items[$m34T3]['loading'], $m34->tabs->items[$m34T3]['loadCommitted']],
    'a load the page starts itself, as by a link, is not committed yet',
);
$m34Now = 2_000_000 * 1_000_000_000;
$m34UI->rt->clock = static function () use (&$m34Now): int {
    return $m34Now;
};
/** The capsule once it rests: [width, height, its middle across less the page area's, its top less the page area's]. */
$m34Capsule = static function () use ($m34UI, $keyed, &$m34Now): array {
    $m34UI->frame(2);
    $m34Now += 2_000_000_000;
    $m34UI->frame(2);
    $strip = $m34UI->rect($keyed($m34UI, 'page-loading-indicator'));
    $capsule = $m34UI->rect($keyed($m34UI, 'page-loading-capsule'));
    return [
        round($capsule[2], 2),
        $capsule[3],
        round($capsule[0] + ($capsule[2] / 2) - $strip[0] - ($strip[2] / 2), 2),
        $capsule[1] - $strip[1],
        $strip[3],
    ];
};
same(
    [150.0, 3.0, 0.0, 2.5, 8.0],
    $m34Capsule(),
    'loading indicator in the window: 150 wide while the load is not committed, 3 high, centred in the 8-point inset above the page',
);
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($m34, $m34T3, 'https://fresh.example/');
same([300.0, 3.0, 0.0, 2.5, 8.0], $m34Capsule(), 'loading indicator: 300 wide once the document is committed');
$m34Loading->invoke($m34, $m34T3, false, false, false);
same([0.0, 3.0, 0.0, 2.5, 8.0], $m34Capsule(), 'loading indicator: gone when the load ends');
$m34->tabs->update($m34T3, ['loading' => true, 'loadCommitted' => false]);
$m34UI->frame(2);
$m34Now += 100_000_000;
$m34UI->frame(1);
$m34Growing = $m34UI->rect($keyed($m34UI, 'page-loading-capsule'))[2];
check(
    $m34Growing > 0.0 && $m34Growing < 150.0,
    'loading indicator: its width grows with a spring, on its way a tenth of a second in: ' . round($m34Growing, 1),
);
$m34->tabs->update($m34T3, ['loading' => false]);
$m34Capsule();
check(
    !str_contains((string) file_get_contents(__DIR__ . '/../src/Views/BrowserWorkspacePage.php'), 'loading-progress')
    && $keyed($m34UI, 'loading-progress-bar') === null
    && !property_exists($m34, 'loadingProgress'),
    'the address field carries no progress bar',
);

// Global ToastView renders on showToast and clears on dismissToast.
$m34->showToast('link', 'Copied URL');
$m34UI->frame(3);
check($m34UI->byText('Copied URL') !== null, 'showToast mounts global ToastView');
$m34->dismissToast();
$m34UI->frame(3);
check($m34UI->byText('Copied URL') === null, 'dismissToast removes ToastView');

// HoverSidebar trigger & overlay appear only when sidebar is hidden, and reset on toggleSidebar.
check($m34UI->byLabel('Pin Sidebar') === null, 'hover sidebar overlay is hidden while sidebar is visible');
$m34->toggleSidebar();
$m34UI->frame(3);
check(
    !$m34->hoverSidebarVisible && $m34UI->byLabel('Pin Sidebar') === null,
    'hidden sidebar starts with hover drawer closed',
);
$m34->setHoverSidebarVisible(true);
$m34UI->frame(3);
check($m34UI->byLabel('Pin Sidebar') !== null, 'hovering left edge reveals floating hover sidebar overlay');
$m34->toggleSidebar();
$m34UI->frame(3);
check(
    !$m34->hoverSidebarVisible && $m34UI->byLabel('Pin Sidebar') === null,
    'showing sidebar clears hover sidebar overlay',
);

// Ctrl+Tab recent-tab switcher cycles MRU order, renders overlay, and commits or cancels cleanly.
same([$m34T3, $m34T2, $m34T1], $m34->recentTabs(8), 'recentTabs returns MRU tab order newest-first');
$m34->stepTabSwitcher(1);
$m34UI->frame(3);
check(
    $m34->tabSwitcher !== null && $m34->tabSwitcher['index'] === 1 && $m34UI->byText('Switch Tab') !== null,
    'Ctrl+Tab opens TabSwitcher overlay on second MRU tab',
);
$m34->stepTabSwitcher(1);
same(2, $m34->tabSwitcher['index'], 'repeated Ctrl+Tab advances highlight');
$m34->stepTabSwitcher(-1);
same(1, $m34->tabSwitcher['index'], 'Ctrl+Shift+Tab moves highlight backward');
$m34->commitTabSwitcher();
$m34UI->frame(3);
same($m34T2, $m34->tabs->selection, 'commitTabSwitcher activates highlighted tab');
check($m34->tabSwitcher === null && $m34UI->byText('Switch Tab') === null, 'commitTabSwitcher closes overlay');
$m34->stepTabSwitcher(1);
$m34->cancelTabSwitcher();
same($m34T2, $m34->tabs->selection, 'cancelTabSwitcher keeps current tab active');

// Multi-tab selection & batch operations + Close Tabs Above.
$m34T4 = $m34->tabs->add('https://four.example/', false, null, $m34Sp);
$m34->toggleTabSelection($m34T1);
$m34->toggleTabSelection($m34T2);
same(2, $m34->selectedTabsCount(), 'toggleTabSelection tracks multi-selected tabs');
same(2, $m34->pinSelectedTabs(), 'pinSelectedTabs pins all selected ordinary tabs and clears selection');
same(0, $m34->selectedTabsCount(), 'batch action clears multi-selection');
check(
    $m34->tabs->items[$m34T1]['savedId'] !== null && $m34->tabs->items[$m34T2]['savedId'] !== null,
    'pinned tabs received savedId records',
);
$m34T5 = $m34->tabs->add('https://five.example/', false, null, $m34Sp);
$m34T6 = $m34->tabs->add('https://six.example/', true, null, $m34Sp);
same([$m34T3, $m34T4, $m34T5], $m34->tabsAbove($m34T6), 'tabsAbove lists ordinary tabs above target');
same(3, $m34->closeTabsAbove($m34T6), 'closeTabsAbove closes all ordinary tabs above target');
check(
    !isset($m34->tabs->items[$m34T3])
    && !isset($m34->tabs->items[$m34T4])
    && !isset($m34->tabs->items[$m34T5])
    && isset($m34->tabs->items[$m34T6]),
    'closeTabsAbove keeps target tab intact',
);
check($m34->canReopenClosedTab(), 'closeTabsAbove pushes closed tabs to reopen stack');
same('Next Recent Tab', $appMenu->itemById('browser-next-recent-tab')?->label, 'Next Recent Tab menu item registered');
same(
    'Previous Recent Tab',
    $appMenu->itemById('browser-prev-recent-tab')?->label,
    'Previous Recent Tab menu item registered',
);
same(
    'Toggle Developer Tools',
    $appMenu->itemById('browser-devtools')?->label,
    'Toggle Developer Tools menu item registered',
);
unset($m34UI, $m34);

// M3.5: Per-domain persisted zoom (Nook ZoomManager ladder), Private zoom isolation, and Site Settings popover.
same(0.9, BrowserState::nextZoomPreset(1.0, -1), 'zoom out from 100% steps to 90% (Nook ladder)');
same(1.1, BrowserState::nextZoomPreset(1.0, 1), 'zoom in from 100% steps to 110%');
same(1.0, BrowserState::nextZoomPreset(1.5, 0), 'zoom reset returns 100%');
same(0.5, BrowserState::nextZoomPreset(0.5, -1), 'zoom out clamps at 50%');
same(2.0, BrowserState::nextZoomPreset(2.0, 1), 'zoom in clamps at 200%');

$zoomFile = sys_get_temp_dir() . '/agc-zoom-test-' . bin2hex(random_bytes(4)) . '.store';
$zProfiles = BrowserProfiles::open($zoomFile);
$m35 = new BrowserState($zProfiles);
$zTab = $m35->tabs->add('https://docs.example/guide', true, null, $m35->spaces->selection);
$m35->tabs->titleChanged($zTab, 'Docs');
$m35->selectionChanged();
$m35->zoom(1);
same(1.1, $m35->tabs->items[$zTab]['zoom'], 'zoom(1) updates active tab zoom to 110%');
same(1.1, $m35->savedZoomForHost('docs.example'), 'zoom(1) persists per-domain zoom for host');
same(1.1, BrowserProfiles::open($zoomFile)->siteZoom('docs.example'), 'per-domain zoom survives store reload');
$m35UI = new Headless(Content::file(__DIR__ . '/../view.php', $m35)->view, 1120, 760);
$m35UI->frame(3);
$m35->openSiteSettings();
$m35UI->frame(3);
check(
    $m35->siteSettingsVisible
    && $m35UI->byText('110%') !== null
    && $m35UI->byText('Permissions') !== null
    && $m35UI->byText('Inspect / DevTools') !== null,
    'Site Settings popover mounts host zoom, permissions and DevTools action',
);
// Site Settings lists the six permissions with the states Chromium reports, the two of Local Network Access among them.
check(
    $m35UI->byText('Local Network') !== null
    && $m35UI->byText('Apps on This Mac') !== null
    && $m35UI->byText('Notifications') !== null,
    'Site Settings lists Local Network and Apps on This Mac with the other permissions',
);
$m35->siteSettingsPermissions = [
    \MyPHP\PermissionRequest::CAMERA => \MyPHP\SitePermissionState::Allow,
    \MyPHP\PermissionRequest::LOCAL_NETWORK => \MyPHP\SitePermissionState::Block,
];
$m35UI->frame(3);
check(
    $m35UI->byText('Allow') !== null && $m35UI->byText('Block') !== null,
    'Site Settings shows the states a page reports, which are enum cases',
);
$m35->siteSettingsPermissions = [];
$m35UI->frame(3);
same(
    [
        'https://cam.example wants to use Camera and Microphone.',
        'https://home.example wants to connect to devices on your local network.',
        'https://dev.example wants to connect to apps and services on this Mac.',
        'https://both.example wants to connect to devices on your local network and to apps and services on this Mac.',
        null,
    ],
    [
        BrowserState::permissionQuestion('https://cam.example', [
            \MyPHP\PermissionRequest::CAMERA,
            \MyPHP\PermissionRequest::MICROPHONE,
        ]),
        BrowserState::permissionQuestion('https://home.example', [\MyPHP\PermissionRequest::LOCAL_NETWORK]),
        BrowserState::permissionQuestion('https://dev.example', [\MyPHP\PermissionRequest::LOOPBACK_NETWORK]),
        BrowserState::permissionQuestion('https://both.example', [
            \MyPHP\PermissionRequest::LOCAL_NETWORK,
            \MyPHP\PermissionRequest::LOOPBACK_NETWORK,
        ]),
        BrowserState::permissionQuestion('https://odd.example', [\MyPHP\PermissionRequest::CAMERA, 'clipboard']),
    ],
    'permission prompt: what a site wants to use, what it wants to connect to, and no question for a kind the browser does not know',
);
same(
    [
        'https://secure.example wants to use Camera.',
        'http://plain.example wants to use Camera.',
        'http://localhost:8080 wants to use Camera.',
        'https://odd.example:8443 wants to use Camera.',
    ],
    array_map(fn(string $origin) => BrowserState::permissionQuestion($origin, [\MyPHP\PermissionRequest::CAMERA]), [
        'https://secure.example:443',
        'http://plain.example:80',
        'http://localhost:8080',
        'https://odd.example:8443',
    ]),
    'permission prompt: the site is named without its scheme\'s own port, and with any other',
);
// A request that cannot be asked yet waits; it ends when its tab asks again or loads another document, which is when the engine withdraws it.
$waitState = new BrowserState(BrowserProfiles::memory());
$waitTab = $waitState->tabs->selection;
$waits = new ReflectionProperty(BrowserState::class, 'permissionWaits');
$waitEnded = new ReflectionMethod(BrowserState::class, 'permissionWaitEnded');
$waits->setValue($waitState, [$waitTab => 1]);
$waitBefore = [
    $waitEnded->invoke($waitState, $waitTab, 1),
    $waitEnded->invoke($waitState, $waitTab, 2),
    $waitEnded->invoke($waitState, 'another-tab', 1),
];
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($waitState, $waitTab, 'https://example.com/next');
same(
    [[false, true, true], true],
    [$waitBefore, $waitEnded->invoke($waitState, $waitTab, 1)],
    'permission wait: only the tab\'s latest request waits, and a new document ends it',
);
// An error page loads itself again, as Chrome's does: after 1 s, then 5 s, 30 s and longer while its reloads end in the same error.
same(
    [
        [1.0, 5.0, 30.0, 60.0, 300.0, 600.0, 1800.0, 1800.0],
        [true, true, true, false, false, false, false, false, false],
    ],
    [array_map(BrowserTabs::autoReloadDelay(...), [
        0,
        1,
        2,
        3,
        4,
        5,
        6,
        40,
    ]), [BrowserTabs::autoReloads(-109, 'http://192.168.1.1/'), BrowserTabs::autoReloads(-106, 'https://example.com/'), BrowserTabs::autoReloads(-105, 'HTTPS://example.com/'), BrowserTabs::autoReloads(-109, 'ftp://example.com/'), BrowserTabs::autoReloads(-202, 'https://example.com/'), BrowserTabs::autoReloads(-150, 'https://example.com/'), BrowserTabs::autoReloads(-20, 'https://example.com/'), BrowserTabs::autoReloads(-379, 'https://example.com/'), BrowserTabs::autoReloads(-385, 'https://example.com/')]],
    'error page reload: Chrome\'s delays, and not for another scheme, a certificate error, a blocked request, an HTTP status or a refused local network access',
);
$reloadState = new BrowserState(BrowserProfiles::memory());
$reloadTab = $reloadState->tabs->selection;
$reloads = new ReflectionProperty(BrowserState::class, 'autoReloads');
$failLoad = new ReflectionMethod(BrowserState::class, 'failed');
$failLoad->invoke($reloadState, $reloadTab, new \MyPHP\LoadError('http://192.168.1.1/', -109, 'unreachable'));
$first = $reloads->getValue($reloadState)[$reloadTab] ?? null;
$reloads->setValue($reloadState, [$reloadTab => ['count' => 2, 'reloading' => true] + $first]);
$failLoad->invoke($reloadState, $reloadTab, new \MyPHP\LoadError('http://192.168.1.1/', -109, 'unreachable'));
$again = $reloads->getValue($reloadState)[$reloadTab] ?? null;
$failLoad->invoke($reloadState, $reloadTab, new \MyPHP\LoadError('http://192.168.1.1/', -105, 'no such host'));
$other = $reloads->getValue($reloadState)[$reloadTab] ?? null;
$failLoad->invoke($reloadState, $reloadTab, new \MyPHP\LoadError('https://192.168.1.1/', -202, 'certificate'));
$never = $reloads->getValue($reloadState)[$reloadTab] ?? null;
$failLoad->invoke($reloadState, $reloadTab, new \MyPHP\LoadError('http://192.168.1.1/', -109, 'unreachable'));
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($reloadState, $reloadTab, 'http://192.168.1.1/');
same(
    [[0, false, 'http://192.168.1.1/'], [2, false], [0, -105], null, null],
    [
        [$first['count'], $first['reloading'], $first['url']],
        [$again['count'], $again['reloading']],
        [$other['count'], $other['code']],
        $never,
        $reloads->getValue($reloadState)[$reloadTab] ?? null,
    ],
    'error page reload: armed by a failed load, its count kept when a reload fails the same way and begun again for another error, none for a certificate error, ended by a page that loads',
);
// A page whose process ended loads again as Nook's does: 2, 4, 6, 8 seconds on, the count kept while crashes come within 30 seconds
// and begun again after a pause or the system's wake; left so after 4. A tab no window shows is unloaded instead.
same(
    [[1, 2, 1, 1, 5], [2.0, 4.0, 6.0, 8.0], 4],
    [
        [
            BrowserTabs::crashCount(null, 0, 100.0, 0.0),
            BrowserTabs::crashCount(90.0, 1, 100.0, 0.0),
            BrowserTabs::crashCount(60.0, 3, 100.0, 0.0),
            BrowserTabs::crashCount(90.0, 3, 100.0, 95.0),
            BrowserTabs::crashCount(99.0, 4, 100.0, 50.0),
        ],
        array_map(BrowserTabs::crashReloadDelay(...), [1, 2, 3, 4]),
        BrowserTabs::CRASH_RELOADS,
    ],
    'page process gone: crash bursts of 30 seconds, begun again on wake; reloads 2, 4, 6, 8 seconds on; 4 tries',
);
$goneSource =
    $flatSource(__DIR__ . '/../src/BrowserState.php')
    . $flatSource(__DIR__ . '/../src/State/BrowserStateChromium.php')
    . $flatSource(__DIR__ . '/../src/State/BrowserStatePageEvents.php');
check(
    str_contains(
        $goneSource,
        "->on('renderProcessGone', static function (string \$reason) use (\$weak, \$id): void { \$weak->get()?->rendererGone(\$id, \$reason); });",
    )
    && str_contains(
        $goneSource,
        "if (!\$this->shows(\$id) && !\$this->shownElsewhere(\$id) && \$this->unloadTab(\$id)) { return; }",
    )
    && str_contains($goneSource, "Power::onResume(static function (): void { self::\$wokeAt = hrtime(true) / 1e9; });")
    && str_contains($goneSource, "'autoReloadToken', 'rendererCrashes',")
    && str_contains($goneSource, "\$this->autoReloads[\$id], \$this->rendererCrashes[\$id],"),
    'page process gone: every page listens, a hidden tab is unloaded, the wake is watched, the counts are the tabs\' shared and dropped with the tab',
);
// Chromium's parallel downloading stays off: on CEF M158 it crashed the network thread on a real server's download (AGC-169).
check(
    !str_contains((string) file_get_contents(__DIR__ . '/../app.php'), 'ParallelDownloading'),
    'downloads: no Chromium parallel downloading',
);
$privacySource = file_get_contents(__DIR__ . '/../src/State/BrowserStateProfilesPrivacy.php');
check(
    substr_count($privacySource, 'return PermissionDecision::Dismiss;') === 2
    && str_contains($privacySource, "waits to be asked: \$busy")
    && !str_contains($privacySource, 'will be shared with'),
    'permission prompt: a hidden or unfocused tab\'s request waits instead of being dismissed, and the file panel names no site',
);
same(
    'Open websites on your local network, and let a website you approve connect to devices on it.',
    json_decode(
        (string) file_get_contents(__DIR__ . '/../myphp.json'),
        true,
    )['macos']['infoPlist']['NSLocalNetworkUsageDescription'] ?? null,
    'the bundle tells macOS why the browser reaches the local network',
);
$m35->zoom(0);
$m35UI->frame(3);
same(
    1.0,
    BrowserProfiles::open($zoomFile)->siteZoom('docs.example'),
    'resetting zoom to 100% clears stored non-default entry',
);
check($m35UI->byText('100%') !== null, 'Site Settings popover reflects reset 100% zoom');
$m35->closeSiteSettings();
$m35UI->frame(3);
check(
    !$m35->siteSettingsVisible && $m35UI->byText('Inspect / DevTools') === null,
    'closeSiteSettings dismisses popover',
);
// Private window zoom stays in memory only.
$zPriv = new BrowserState($zProfiles, $privFixture);
$zpTab = $zPriv->tabs->add('https://secret.example/', true, null, $zPriv->spaces->selection);
$zPriv->selectionChanged();
$zPriv->zoom(1);
same(1.1, $zPriv->savedZoomForHost('secret.example'), 'private window remembers host zoom in memory');
same(
    1.0,
    BrowserProfiles::open($zoomFile)->siteZoom('secret.example'),
    'private window zoom never writes to persistent store',
);
unset($m35UI, $m35, $zPriv, $zProfiles);
@unlink($zoomFile);

// M3.6: Tab Archive (30-day retention, auto-archive, restore) & unified Library panel.
$archFile = sys_get_temp_dir() . '/agc-archive-test-' . bin2hex(random_bytes(4)) . '.store';
$archProfiles = BrowserProfiles::open($archFile);
$m36 = new BrowserState($archProfiles);
$m36Sp = $m36->spaces->selection;
$aT1 = $m36->tabs->add('https://archive-one.example/post', true, null, $m36Sp);
$m36->tabs->titleChanged($aT1, 'Archive Article One');
$m36->selectionChanged();
$aT2 = $m36->tabs->add('https://archive-two.example/docs', true, null, $m36Sp);
$m36->tabs->titleChanged($aT2, 'Archive Docs Two');
$m36->selectionChanged();
// Closing an ordinary tab records it in the 30-day Archive.
$m36->closeTab($aT1);
$archList = $m36->archiveEntries();
same(1, count($archList), 'closing regular ordinary tab records it in Archive');
same('Archive Article One', $archList[0]->title, 'archived entry preserves tab title');
same(1, count(BrowserProfiles::open($archFile)->archive()->entries(null)), 'archived tab persists across reload');
same(1, count($m36->archiveEntries('article one')), 'Archive supports case-insensitive multi-word search');
same(0, count($m36->archiveEntries('nonexistent')), 'Archive search filters out non-matching entries');
// Auto-archive stale idle background tabs (protects active tab).
$aT3 = $m36->tabs->add('https://stale.example/', false, null, $m36Sp);
$m36->tabs->titleChanged($aT3, 'Stale Tab');
$m36->touchTab($aT3, 1000.0);
$m36->setAutoArchiveHours(24);
same(24, BrowserProfiles::open($archFile)->autoArchiveHours(), 'autoArchiveHours persists across reload');
same(0, $m36->autoArchiveStaleTabs(1000.0 + (12 * 3600.0)), 'autoArchiveStaleTabs spares tabs younger than threshold');
same(
    1,
    $m36->autoArchiveStaleTabs(1000.0 + (25 * 3600.0)),
    'autoArchiveStaleTabs archives idle background ordinary tab',
);
check(
    !isset($m36->tabs->items[$aT3]) && isset($m36->tabs->items[$aT2]),
    'autoArchiveStaleTabs closes stale tab while protecting active tab',
);
// Restore archived tab removes from archive and opens in space.
$restId = $m36->archiveEntries('stale')[0]->archiveId;
$m36->restoreArchivedTab($restId);
// No window here to open the tab in: the entry leaves the Archive, and the tab showing keeps its own title (it used to be given the restored one's).
same(
    'Archive Docs Two',
    $m36->tabs->active()['title'] ?? '',
    'restoreArchivedTab leaves the tab showing as it was when the restored one cannot open',
);
same(0, count($m36->archiveEntries('stale')), 'restoreArchivedTab removes restored entry from Archive');
$m36->showError = false;
// The Library under the browser shows the Archive, and a click on a row restores it and shuts the Library (Nook SidebarMenuArchiveTab).
$m36UI = new Headless(Content::file(__DIR__ . '/../view.php', $m36)->view, 1200, 720);
$m36UI->frame(3);
check($m36UI->byLabel('Archive') === null, 'shut, none of the Library is built');
$m36->openLibrary('archive');
$m36UI->frame(3);
check(
    $m36->libraryVisible
    && $m36UI->byText('Archive Article One') !== null
    && $m36UI->byText('archive-one.example') !== null
    && $m36UI->byText('Search Archive') !== null,
    'the Library\'s Archive page lists what was archived, a title over its host',
);
$m36UI->clickText('Archive Article One');
\MyPHP\App::dispatch();
$m36UI->frame(3);
check(
    !$m36->libraryVisible && $m36->archiveEntries() === [] && $m36UI->byLabel('Archive') === null,
    'a click on an archived tab restores it and shuts the Library',
);
$m36->showError = false;
// Private window never writes to Archive.
$aPriv = new BrowserState($archProfiles, $privFixture);
$apTab = $aPriv->tabs->add('https://priv-archive.example/', true, null, $aPriv->spaces->selection);
$aPriv->closeTab($apTab);
same(0, count($m36->archiveEntries('priv-archive')), 'private window closed tabs never enter persistent Archive');
same('Library…', $appMenu->itemById('browser-library')?->label, 'Library menu item registered');
unset($m36UI, $m36, $aPriv, $archProfiles);
@unlink($archFile);

// The Library, uncovered as the whole browser slides aside (Arc's, by Nook v1.7.0 d4cc502: LibraryOverlay.swift,
// LibrarySwipeDecision.swift, SidebarMenu*.swift, and PlatformPageView+macOS.swift's pull past the first page).
// Its rules: how wide it is, and where a swipe lets it go.
same([840.0, 420.0, 420.0, 420.0], array_map(static fn(string $tab) => BrowserState::libraryWidth($tab, 1200.0), [
    'spaces',
    'history',
    'archive',
    'downloads',
]), 'the Library is 840 wide for its Spaces and 420 for a list, in a window with room');
same(
    [744.0, 300.0, 400.0],
    [
        BrowserState::libraryWidth('spaces', 800.0),
        BrowserState::libraryWidth('spaces', 300.0),
        BrowserState::libraryWidth('history', 400.0),
    ],
    'reserve the edge gap where possible and never exceed the window width',
);
same(
    [true, false, true, false],
    [
        BrowserState::libraryOpens(10.0, 200.0, 840.0, false),
        BrowserState::libraryOpens(800.0, -200.0, 840.0, true),
        BrowserState::libraryOpens(41.0, 0.0, 840.0, false),
        BrowserState::libraryOpens(40.0, 100.0, 840.0, false),
    ],
    'a flick faster than 150 points a second decides by its direction alone; slower, a pull opens it past 40 points',
);
same(
    [true, false],
    [BrowserState::libraryOpens(801.0, -100.0, 840.0, true), BrowserState::libraryOpens(799.0, 0.0, 840.0, true)],
    'and from open, it shuts once it is more than 40 points in',
);
// Where everything stands as it comes out (LibraryPushContainer, LibraryFade, LibraryPanel, TrafficLights), beside a 260-point sidebar.
$stand = static fn(float $width, float $shown, float $sidebar): array => array_map(
    static fn(float $v): float => round($v, 6),
    \AgcBrowser\BrowserLibraryOverlay::stand($width, $shown, $sidebar),
);
same(
    [
        'progress' => 0.25,
        'push' => 40.0,
        'sidebarOpacity' => 0.5,
        'panelOffset' => -94.5,
        'panelOpacity' => 0.5,
        'lights' => 0.5,
    ],
    $stand(420.0, 105.0, 260.0),
    'a quarter out: the browser has gone 40 points as the sidebar fades into the Library, which trails it in, half there; the window buttons are half gone',
);
same(
    [
        'progress' => 0.5,
        'push' => 290.0,
        'sidebarOpacity' => 0.0,
        'panelOffset' => -126.0,
        'panelOpacity' => 1.0,
        'lights' => 0.0,
    ],
    $stand(840.0, 420.0, 260.0),
    'half out: the sidebar is gone, the Library whole, and the window buttons between the two',
);
same(
    [
        'progress' => 1.0,
        'push' => 160.0,
        'sidebarOpacity' => 0.0,
        'panelOffset' => 0.0,
        'panelOpacity' => 1.0,
        'lights' => 1.0,
    ],
    $stand(420.0, 420.0, 260.0),
    'out: the page sits beside the Library, the browser 160 points aside, and the window buttons are the Library\'s',
);
same(
    [420.0, 0.0],
    [$stand(420.0, 420.0, 0.0)['push'], $stand(420.0, 0.0, 260.0)['push']],
    'with no sidebar showing the browser goes the whole of the Library\'s width; shut, nowhere',
);
// Its pages' own rules: where a visit is filed, the days of the Archive and of the downloads, what a file is.
$libNoon = mktime(12, 0, 0, 6, 17, 2026); // a Wednesday
same(
    [
        'Today',
        'Yesterday',
        'This Week',
        'Last Week',
        '2 weeks ago',
        '4 weeks ago',
        'Last Month',
        '3 months ago',
        'Last Year',
        '2 years ago',
    ],
    array_map(
        static fn(int $ago): string => \AgcBrowser\BrowserSidebarMenuHistoryTab::sectionTitle(
            $libNoon - $ago,
            $libNoon,
            1,
        ),
        [3600, 86400, 2 * 86400, 5 * 86400, 14 * 86400, 30 * 86400, 45 * 86400, 100 * 86400, 400 * 86400, 800 * 86400],
    ),
    'History files a visit under today, yesterday, this week, then whole weeks, months and years gone by',
);
same(
    ['This Week', 'Last Week'],
    [
        \AgcBrowser\BrowserSidebarMenuHistoryTab::sectionTitle($libNoon - (3 * 86400), $libNoon, 0),
        \AgcBrowser\BrowserSidebarMenuHistoryTab::sectionTitle($libNoon - (3 * 86400), $libNoon, 1),
    ],
    'the week begins where the region\'s does: the Sunday before a Wednesday is this week when weeks begin on Sunday, last week when they begin on Monday',
);
same(
    [['Today', 2], ['Last Week', 1]],
    array_map(
        static fn(array $section): array => [$section['title'], count($section['entries'])],
        \AgcBrowser\BrowserSidebarMenuHistoryTab::sections(
            [['visited' => $libNoon - (5 * 86400)], ['visited' => $libNoon - 60], ['visited' => $libNoon - 30]],
            $libNoon,
            1,
        ),
    ),
    'its sections come newest first, their entries too',
);
same(
    ['Today', 'Yesterday', date('l, F j', $libNoon - (3 * 86400))],
    array_column(\AgcBrowser\BrowserSidebarMenuArchiveTab::sections([
        ['archived' => $libNoon - (3 * 86400)],
        ['archived' => $libNoon - 10],
        ['archived' => $libNoon - 86400],
    ], $libNoon), 'title'),
    'the Archive is by day, the newest first: today, yesterday, then the day by its name',
);
same(
    ['Today', '3 days ago', date('F j, Y', $libNoon - (9 * 86400))],
    array_column(\AgcBrowser\BrowserSidebarMenuDownloadsTab::days([
        ['started' => $libNoon * 1000],
        ['started' => ($libNoon - (3 * 86400)) * 1000],
        ['started' => ($libNoon - (9 * 86400)) * 1000],
    ], $libNoon), 'title'),
    'downloads are by day in the order they come: days ago for a week, then the date',
);
same(
    ['Disk Image', 'PDF', 'Image', 'Archive', 'Video', 'Audio', 'Document', 'Download'],
    array_map(\AgcBrowser\BrowserSidebarMenuDownloadsTab::kind(...), [
        'a.dmg',
        'B.PDF',
        'c.png',
        'd.tar.gz',
        'e.mov',
        'f.mp3',
        'g.docx',
        'h.bin',
    ]),
    'a download is named for what its file is',
);

// Opened and shut from a button, a menu or a key: on the page it showed last, History at first (Nook's sidebarMenuSelectedTab).
$lib = new BrowserState(BrowserProfiles::memory());
$libA = $lib->spaces->selection;
$libB = $lib->spaces->create('Second Library Space', null);
same(
    ['history', false, 0.0],
    [$lib->libraryTab, $lib->libraryVisible, $lib->libraryShown(420.0)],
    'the Library starts shut, on History',
);
$lib->toggleLibrary();
same(
    [true, 'history', 420.0],
    [$lib->libraryVisible, $lib->libraryTab, $lib->libraryShown(420.0)],
    'its button opens it',
);
$lib->toggleLibrary('downloads');
same(
    [true, 'downloads'],
    [$lib->libraryVisible, $lib->libraryTab],
    'asked for another page while it is out, it shows that page',
);
$lib->toggleLibrary('downloads');
$lib->toggleLibrary();
same(
    [true, 'downloads'],
    [$lib->libraryVisible, $lib->libraryTab],
    'shut and opened again, it is on the page it showed last',
);
$lib->openLibrary('nowhere');
same('history', $lib->libraryTab, 'a page it has not is not shown');
$lib->closeLibrary();
$libPriv = new BrowserState(BrowserProfiles::memory(), $privFixture);
$libPriv->openLibrary('spaces');
same(
    [['history', 'downloads'], 'history', true],
    [$libPriv->libraryTabs(), $libPriv->libraryTab, $libPriv->libraryVisible],
    'a private window\'s Library has no Archive and no Spaces',
);
check(
    !$libPriv->handleSidebarScroll(-60.0, 0.0, true, false, 1, 5.0) && $libPriv->libraryDrag === null,
    'and no swipe draws it out there',
);
unset($libPriv);
// Pulled out past the first Space (SpacesSideBarView.onPageOverscrollLeading): the fingers' travel, one to one, on the Spaces page.
$lib->libraryWindowWidth = 1200.0;
check(
    $lib->handleSidebarScroll(-20.0, 0.0, true, false, 1, 20.0),
    'a swipe to the right on the first Space is the pager\'s',
);
$lib->handleSidebarScroll(-40.0, 0.0, true, false, 4, 20.05);
same(
    [60.0, 60.0, 0.0, 'spaces', $libA, false],
    [
        $lib->libraryDrag,
        $lib->libraryShown(840.0),
        $lib->spaceSwipeOffset,
        $lib->libraryTab,
        $lib->spaces->selection,
        $lib->libraryVisible,
    ],
    'past the first Space the Library is under the fingers, as far out as they have gone, and the strip holds still',
);
$lib->handleSidebarScroll(80.0, 0.0, true, false, 4, 20.06);
same(
    [null, false, -10.0, $libB],
    [$lib->libraryDrag, $lib->libraryVisible, $lib->spaceSwipeOffset, $lib->spaceSwipeNeighbor],
    'back past where it began the other way, the Library is let go and the strip follows the fingers again',
);
$lib->handleSidebarScroll(0.0, 0.0, true, false, 16, 20.07);
$lib->spaceSwipeOffset = 0.0;
$lib->spaceSwipeNeighbor = null;
$lib->spaceSwipeSide = 0;
// Let go: a flick opens it whatever its distance; slowly, 40 points decide (LibrarySwipeDecision).
$lib->handleSidebarScroll(-20.0, 0.0, true, false, 1, 21.0);
$lib->handleSidebarScroll(-30.0, 0.0, true, false, 4, 21.02);
check($lib->handleSidebarScroll(0.0, 0.0, true, false, 8, 21.03), 'the end of the pull is the pager\'s');
same(
    [true, null, 'spaces', $libA],
    [$lib->libraryVisible, $lib->libraryDrag, $lib->libraryTab, $lib->spaces->selection],
    'a flick past the first Space opens the Library on its Spaces page',
);
check(
    $lib->handleSidebarScroll(3.0, 1.0, true, true, 0, 21.05),
    'the momentum of the swipe that opened it stays the pager\'s: it scrolls nothing it uncovered',
);
check(
    !$lib->handleSidebarScroll(-30.0, 0.0, true, false, 1, 22.0),
    'while it is out a swipe is not the Space pager\'s',
);
$lib->closeLibrary();
$lib->handleSidebarScroll(-10.0, 0.0, true, false, 1, 23.0);
$lib->handleSidebarScroll(-20.0, 0.0, true, false, 4, 23.2);
$lib->handleSidebarScroll(0.0, 0.0, true, false, 8, 23.4);
same([false, null], [$lib->libraryVisible, $lib->libraryDrag], 'a slow pull let go 30 points out shuts again');
$lib->handleSidebarScroll(-10.0, 0.0, true, false, 1, 24.0);
$lib->handleSidebarScroll(-50.0, 0.0, true, false, 4, 24.2);
same(60.0, $lib->libraryDrag, 'a second pull');
$lib->handleSidebarScroll(0.0, 0.0, true, false, 8, 24.4);
same([true, null], [$lib->libraryVisible, $lib->libraryDrag], 'and one let go 60 points out opens');
$lib->closeLibrary();
$lib->handleSidebarScroll(-100.0, 0.0, true, false, 1, 25.0);
$lib->handleSidebarScroll(0.0, 0.0, true, false, 16, 25.2);
same(
    [false, null, 0.0],
    [$lib->libraryVisible, $lib->libraryDrag, $lib->spaceSwipeOffset],
    'a pull the system takes from the fingers shuts it, however far it was',
);
// A window of one Space has a pager for this alone; its wheel, which has nothing to page, is left alone.
$libOne = new BrowserState(BrowserProfiles::memory());
check(
    $libOne->handleSidebarScroll(-60.0, 0.0, true, false, 1, 30.0) && $libOne->libraryDrag === 60.0,
    'with one Space the pull past it draws the Library out all the same',
);
$libOne->handleSidebarScroll(0.0, 0.0, true, false, 8, 30.5);
check($libOne->libraryVisible, 'and opens it');
$libOne->closeLibrary();
check(
    !$libOne->handleSidebarScroll(-60.0, 0.0, false, false, 0, 31.0)
    && $libOne->libraryDrag === null
    && $libOne->spaceSwipeOffset === 0.0,
    'a wheel without phases does nothing in a window of one Space',
);
check(
    $libOne->handleSidebarScroll(60.0, 0.0, true, false, 1, 32.0) && $libOne->spaceSwipeOffset < 0.0,
    'the other way its one page rubber-bands',
);
$libOne->handleSidebarScroll(0.0, 0.0, true, false, 16, 32.1);
unset($libOne);
// Pushed shut by a sideways swipe anywhere over it (LibrarySwipeSurface): a touchpad's, once it shows itself sideways.
$lib->openLibrary('spaces');
check(
    !$lib->swipeLibrary(0.0, 0.0, true, false, 1, 840.0, 40.0)
    && !$lib->swipeLibrary(0.0, 15.0, true, false, 4, 840.0, 40.02)
    && !$lib->swipeLibrary(30.0, 0.0, true, false, 4, 840.0, 40.04),
    'a swipe that shows itself vertical is left to what is beneath, whatever it does after',
);
$lib->swipeLibrary(0.0, 0.0, true, false, 8, 840.0, 40.05);
same([true, null], [$lib->libraryVisible, $lib->libraryDrag], 'and leaves the Library as it was');
check(!$lib->swipeLibrary(30.0, 0.0, false, false, 0, 840.0, 40.5), 'a mouse wheel is never the Library\'s');
$lib->swipeLibrary(0.0, 0.0, true, false, 1, 840.0, 41.0);
check(
    !$lib->swipeLibrary(6.0, 1.0, true, false, 4, 840.0, 41.01) && $lib->libraryDrag === null,
    'under 10 points sideways it is not the Library\'s yet',
);
check(
    $lib->swipeLibrary(6.0, 1.0, true, false, 4, 840.0, 41.02) && $lib->libraryDrag === 828.0,
    'past 10 it is, and the Library is under the fingers from where they are, 12 points in',
);
$lib->swipeLibrary(300.0, 0.0, true, false, 4, 840.0, 41.5);
same([528.0, 528.0], [$lib->libraryDrag, $lib->libraryShown(840.0)], 'and follows them');
check($lib->swipeLibrary(0.0, 0.0, true, false, 8, 840.0, 41.9), 'its end is the Library\'s too');
same([false, null], [$lib->libraryVisible, $lib->libraryDrag], 'let go more than 40 points in, it shuts');
$lib->openLibrary('spaces');
$lib->swipeLibrary(0.0, 0.0, true, false, 1, 840.0, 42.0);
$lib->swipeLibrary(12.0, 0.0, true, false, 4, 840.0, 42.02);
$lib->swipeLibrary(0.0, 0.0, true, false, 8, 840.0, 42.5);
same([true, null], [$lib->libraryVisible, $lib->libraryDrag], 'a nudge of 12 points leaves it open');
check($lib->swipeLibrary(2.0, 0.0, true, true, 0, 840.0, 42.52), 'the momentum of a swipe it kept is its own');
$lib->swipeLibrary(0.0, 0.0, true, false, 1, 840.0, 43.0);
$lib->swipeLibrary(-12.0, 0.0, true, false, 4, 840.0, 43.02);
check(
    abs($lib->libraryShown(840.0) - (840.0 + ((12.0 * 0.55 * 840.0) / (840.0 + (0.55 * 12.0))))) < 1e-9
    && $lib->libraryShown(840.0) < 852.0,
    'pulled past open it follows at 0.55 of the fingers at first, and less the further',
);
$lib->swipeLibrary(0.0, 0.0, true, false, 16, 840.0, 43.1);
same([true, null], [$lib->libraryVisible, $lib->libraryDrag], 'and settles open');
$lib->swipeLibrary(0.0, 0.0, true, false, 1, 840.0, 44.0);
$lib->swipeLibrary(100.0, 0.0, true, false, 4, 840.0, 44.02);
$lib->interruptLibrarySwipe();
same(
    [false, null],
    [$lib->libraryVisible, $lib->libraryDrag],
    'a swipe cut short by the window losing the keyboard settles where it was heading by distance alone',
);
// In the window (1200 x 720, Nook's own size here): the browser, sidebar and page, slides off the Library, which lies on the window's background.
$lib->spaceSwipeOffset = 0.0;
$lib->spaceSwipeNeighbor = null;
$lib->spaceSwipeSide = 0;
$libTab = $modelTab($lib, 'https://lib-open.example/');
$lib->tabs->titleChanged($libTab, 'Library Open Tab');
$libPinned = $lib->saved->create(
    $libA,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://lib-pinned.example/',
    'Library Pinned Tab',
);
$libNowMs = (int) (microtime(true) * 1000);
$lib->history->recordVisit(null, 'https://lib-today.example/page', 'Library Visit Today', $libNowMs - 60_000);
$lib->history->recordVisit(
    null,
    'https://lib-old.example/page',
    'Library Visit Long Ago',
    $libNowMs - (40 * 86400_000),
);
$libClock = 5_000_000_000_000;
$libUI = new Headless(Content::file(__DIR__ . '/../view.php', $lib)->view, 1200, 720);
$libUI->rt->clock = function () use (&$libClock): int {
    return $libClock;
};
$libUI->frame(3);
/** Whether a view stands posed $x across and faded by $fade (1 is gone), as the browser, its sidebar and the Library do while it moves. */
$libPosed = static function (float $x, float $fade) use ($libUI): bool {
    foreach ($libUI->rt->poses as $pose) {
        if (abs($pose['ch'][0]->value - $x) < 0.05 && abs($pose['ch'][4]->value - $fade) < 0.005) {
            return true;
        }
    }
    return false;
};
$libRect = static fn(string $label): ?array => ($n = $libUI->byLabel($label)) === null
    ? null
    : array_map(static fn(float $v): float => round($v, 1), $libUI->rect($n));
check(
    $libUI->byLabel('Archive') === null && $libUI->byText('Search history...') === null,
    'shut, none of the Library is built',
);
$lib->openLibrary('history');
$libUI->frame(1);
check(
    $libUI->byLabel('Archive') !== null
    && $libUI->byText('Search history...') !== null
    && $libUI->byText('Library Visit Today') !== null,
    'opened from its button the Library is there at once, whole, under the browser',
);
$libClock += 40_000_000;
$libUI->frame(1);
// The pager's spring (response 0.25, critically damped) after 40 ms: 1 - (1 + wt)e^(-wt).
$libW = (2 * M_PI) / 0.25;
$libY = 1 - ((1 + ($libW * 0.04)) * exp(-$libW * 0.04));
check(
    $libPosed(160.0 * $libY, 0.0),
    'the browser slides aside along the pager\'s spring, ' . round(160.0 * $libY, 2) . ' of its 160 points after 40 ms',
);
check($libPosed(0.0, $libY), 'and its sidebar fades away along the same spring');
$libClock += 900_000_000;
$libUI->frame(3);
check(
    $libPosed(160.0, 0.0) && $libPosed(0.0, 1.0),
    'at rest the page sits beside the 420-point Library and the sidebar is gone',
);
same(
    [
        [8.0,  152.0, 94.0, 80.0],
        [8.0,  252.0, 94.0, 80.0],
        [8.0,  352.0, 94.0, 80.0],
        [8.0,  452.0, 94.0, 80.0],
        [16.0, 676.0, 28.0, 28.0],
    ],
    [$libRect('History'), $libRect('Archive'), $libRect('Spaces'), $libRect('Downloads'), $libRect('Back')],
    'its tabs are Nook\'s: a 110-point column, four tabs 80 high and 20 apart in its middle, the way back at its foot',
);
// The column's empty parts move the window, as the window's background under Nook's Library does; its tabs keep their presses.
$libDrags = [];
$libUI->rt->dragWindow = function (int $clicks) use (&$libDrags): void {
    $libDrags[] = $clicks;
};
$libUI->click(55.0, 30.0);
$libUI->click(55.0, 600.0, 0, 2);
same([1, 2], $libDrags, 'a press on an empty part of the tab column moves the window, and a double click zooms it');
$libUI->clickLabel('History');
$libUI->click(300.0, 500.0);
$libUI->frame(1);
same(
    [[1, 2], true, 'history'],
    [$libDrags, $lib->libraryVisible, $lib->libraryTab],
    'a tab keeps its press, and the page beside the column is no handle',
);
$libUI->rt->dragWindow = null;
// History: the week's visits, the filters, a click opens in the tab showing and the Library stays.
check(
    $libUI->byText('Today') !== null
    && $libUI->byText('lib-today.example') !== null
    && $libUI->byText('Library Visit Long Ago') === null,
    'History shows the last week, a title over its host, under the day',
);
$libUI->clickText('Filters');
$libUI->frame(2);
check($libUI->byText('When was the tab closed?') !== null && $lib->libraryFiltersShown, 'its filters unfold');
$libUI->clickText('All time');
$libUI->frame(2);
check(
    $lib->libraryRange === 'all'
    && $libUI->byText('Library Visit Long Ago') !== null
    && $libUI->byText('Last Month') !== null,
    'All time shows what is older, under how long ago it was',
);
$lib->tabs->selection = '';
$libUI->clickText('Library Visit Today');
\MyPHP\App::dispatch();
$libUI->frame(2);
check($lib->libraryVisible, 'a click on a visit opens it and leaves the Library out');
$lib->showError = false;
$lib->tabs->selection = $libTab;
[$libX, $libYy] = $libUI->middle($libUI->byText('lib-today.example'));
$libUI->hover($libX, $libYy);
$libUI->frame(2);
check(
    $libUI->byLabel('Remove from history') !== null && $libUI->byLabel('Open in a new tab') !== null,
    'under the pointer a visit shows its two buttons',
);
$libUI->clickLabel('Remove from history');
\MyPHP\App::dispatch();
$libUI->frame(2);
check(
    $libUI->byText('Library Visit Today') === null && count($lib->history->search(null, 'lib-today')) === 0,
    'the first forgets the visit',
);
$libUI->hover(1100.0, 700.0);
$libUI->frame(2);
$libUI->clickText('Search history...');
$libUI->type('long ago');
$libUI->frame(2);
check(
    $lib->libraryQuery === 'long ago' && $lib->libraryQueryFocused && $libUI->byText('Library Visit Long Ago') !== null,
    'the search field takes the typing and searches all that is kept',
);
// Spaces: every Space a column of its own sidebar's top, 300 wide; a click opens the Space.
$libUI->clickLabel('Spaces');
$libUI->frame(1);
$libClock += 900_000_000;
$libUI->frame(3);
same(
    ['spaces', '', 'week', false],
    [$lib->libraryTab, $lib->libraryQuery, $lib->libraryRange, $lib->libraryFiltersShown],
    'another page starts with its own search and filters as they begin',
);
check($libPosed(580.0, 0.0), 'and the browser makes room for its 840 points');
same(
    [
        [122.0, 12.0,  300.0, 696.0],
        [434.0, 12.0,  300.0, 696.0],
        [746.0, 344.0, 32.0,  32.0],
    ],
    [$libRect('Personal'), $libRect('Second Library Space'), $libRect('New Space')],
    'the Spaces are Nook\'s columns, 300 wide and 12 apart down the window, with the round button after the last',
);
same(
    [
        [180.0, ...\AgcBrowser\BrowserSpaceChrome::containerGradient($systemAccent, $systemDark)],
        [180.0, ...\AgcBrowser\BrowserSpaceChrome::containerGradient($systemAccent, $systemDark)],
    ],
    [$gradientIn($libUI, [122.0, 12.0, 300.0, 696.0]), $gradientIn($libUI, [434.0, 12.0, 300.0, 696.0])],
    'a column of a Space without a theme is filled as that Space\'s window is while it is the key window',
);
check(
    $libUI->byText('Library Pinned Tab') !== null
    && $libUI->byText('Library Open Tab') !== null
    && $libUI->byText('Default') !== null,
    'a column shows its Space\'s pinned and open tabs, and its profile',
);
$libUI->clickLabel('Second Library Space');
\MyPHP\App::dispatch();
$libUI->frame(1);
same(
    [$libB, false],
    [$lib->spaces->selection, $lib->libraryVisible],
    'a click on a column opens its Space and shuts the Library',
);
check($libUI->byLabel('Archive') === null, 'shut, it is gone at once, as the browser starts back');
$libClock += 40_000_000;
$libUI->frame(1);
check($libPosed(580.0 * (1 - $libY), 0.0), 'and the browser comes back along the same spring');
$libClock += 900_000_000;
$libUI->frame(3);
$lib->switchSpace($libA);
$libUI->frame(2);
// Downloads: what is coming down, then the history; a finished download is the history's alone.
$lib->downloadProgressed(
    $libTab,
    new DownloadProgress(
        31,
        DownloadStatus::AwaitingDestination,
        'https://lib.example/big.iso',
        '/tmp/agc-lib/big.iso',
        'big.iso',
        0,
        4194304,
    ),
);
$lib->downloadProgressed(
    $libTab,
    new DownloadProgress(
        31,
        DownloadStatus::Downloading,
        'https://lib.example/big.iso',
        '/tmp/agc-lib/big.iso',
        'big.iso',
        1048576,
        4194304,
    ),
);
usleep(3000); // the next starts later, to the millisecond
$lib->downloadProgressed(
    $libTab,
    new DownloadProgress(
        32,
        DownloadStatus::AwaitingDestination,
        'https://user:secret@files.lib.example:8443/get/done.dmg?token=abc#part',
        '/tmp/agc-lib/done.dmg',
        'done.dmg',
        0,
        10,
    ),
);
$lib->downloadProgressed(
    $libTab,
    new DownloadProgress(32, DownloadStatus::Completed, '', '/tmp/agc-lib/done.dmg', 'done.dmg', 10, 10, 0, true),
);
$lib->openLibrary('downloads');
$libUI->frame(1);
$libClock += 900_000_000;
$libUI->frame(3);
same(
    [
        ['done.dmg', 'completed',   'Disk Image from files.lib.example'],
        ['big.iso',  'downloading', 'Downloading · 1.0 MiB / 4.0 MiB'],
    ],
    array_map(static fn(array $d): array => [
        $d['name'],
        $d['state'],
        $d['detail'],
    ], \AgcBrowser\BrowserSidebarMenuDownloadsTab::downloads($lib)),
    'Downloads lists what is coming down and what the history keeps, once each, the one started last first',
);
check(
    $libUI->byText('big.iso') !== null
    && $libUI->byText('Disk Image from files.lib.example') !== null
    && $libUI->byText('Today') !== null,
    'and shows them by day, a name over what the file is and where it came from',
);
$libDone = array_key_first($lib->profiles->downloadHistory()->items);
$libDoneRecord = $lib->profiles->downloadHistory()->items[$libDone];
same(
    ['https://files.lib.example:8443/get/done.dmg', $lib->downloads->items[32]['started']],
    [$libDoneRecord->url, $libDoneRecord->startedAt],
    'the history keeps where a download came from, less its query, fragment and credentials, and when it started',
);
check(
    $libDoneRecord->startedAt > $lib->downloads->items[31]['started']
    && $libDoneRecord->startedAt <= $libDoneRecord->finishedAt
    && $libDoneRecord->startedAt > 1_700_000_000_000,
    'a download starts when it is first heard of, in milliseconds, not when it ends',
);
same(
    ['Download', 'PDF from example.com', 'Image', 'mailto:someone', 'https://example.com/a/b.zip'],
    [
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::subtitle('file', ''),
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::subtitle('a.pdf', 'https://example.com/x/a.pdf'),
        \AgcBrowser\BrowserSidebarMenuDownloadsTab::subtitle('a.png', 'blob:null/1234'),
        \AgcBrowser\BrowserDownloadHistory::strippingQuery('mailto:someone'),
        \AgcBrowser\BrowserDownloadHistory::strippingQuery('https://u:p@example.com/a/b.zip?sig=1#x'),
    ],
    'a row says what the file is and the host it came from, what it is alone without a host; an address that is no URL with a host is kept as it is',
);
$libUI->clickText('Search downloads...');
$libUI->type('DONE');
$libUI->frame(2);
check(
    $libUI->byText('done.dmg') !== null && $libUI->byText('big.iso') === null,
    'its search is of names, whatever their case',
);
$lib->libraryQuery = 'FILES.LIB';
$libUI->frame(2);
check(
    $libUI->byText('done.dmg') !== null && $libUI->byText('big.iso') === null,
    'and of the addresses the files came from',
);
$lib->libraryQuery = 'DONE';
$libUI->frame(2);
$lib->openDownloadedFile($libDone);
$lib->copyDownloadedFile($libDone);
$lib->revealDownloadedFile($libDone);
check(!$lib->showError, 'a file that is gone is neither opened, copied nor shown, and that is no error');
$lib->trashDownload($libDone);
same([], $lib->pastDownloads(), 'Move to Trash forgets a download whose file is gone already');
$lib->trashDownload(31);
check(isset($lib->downloads->items[31]), 'and one still coming down is cancelled, not forgotten');
// A finished download opens in place: a Quick Look card over the window (DownloadPreviewOverlay), stepping through those still on disk.
$pvDir = sys_get_temp_dir() . '/agc-preview-' . getmypid();
if (!is_dir($pvDir)) {
    mkdir($pvDir);
}
file_put_contents("$pvDir/one.pdf", '%PDF-1.4');
file_put_contents("$pvDir/two.png", 'png');
$pv = new BrowserState(BrowserProfiles::memory());
$pvTab = $pv->tabs->selection;
foreach ([41 => 'one.pdf', 42 => 'two.png', 43 => 'gone.zip'] as $pvId => $pvName) {
    $pv->downloadProgressed(
        $pvTab,
        new DownloadProgress(
            $pvId,
            DownloadStatus::AwaitingDestination,
            "https://pv.example/$pvName",
            "$pvDir/$pvName",
            $pvName,
            0,
            8,
        ),
    );
    $pv->downloadProgressed(
        $pvTab,
        new DownloadProgress($pvId, DownloadStatus::Completed, '', "$pvDir/$pvName", $pvName, 8, 8, 0, true),
    );
    usleep(3000);
}
$pvKey = array_column(
    array_map(static fn(\AgcBrowser\BrowserDownloadRecord $r): array => [$r->name, $r->recordId], $pv->pastDownloads()),
    1,
    0,
);
same(
    ['two.png', 'one.pdf'],
    array_column($pv->previewableDownloads(), 'name'),
    'the preview steps through the finished downloads whose file is there, the one started last first',
);
$pv->libraryQuery = 'nothing';
same(2, count($pv->previewableDownloads()), 'whatever the Library\'s search holds');
$pv->libraryQuery = '';
$pvUI = new Headless(Content::file(__DIR__ . '/../view.php', $pv)->view, 1120, 760);
$pvUI->rt->quickLookViews = true; // as a macOS window's
$pvNow = 4_000_000 * 1_000_000_000;
$pvUI->rt->clock = static function () use (&$pvNow): int {
    return $pvNow;
};
$pvSettle = static function () use ($pvUI, &$pvNow): void {
    $pvUI->frame(2);
    \MyPHP\App::dispatch();
    $pvNow += 2_000_000_000;
    $pvUI->frame(2);
};
$pv->openLibrary('downloads');
$pvSettle();
$pv->previewDownload($pvKey['gone.zip']);
same(null, $pv->previewingDownload, 'a download whose file is gone does not open');
$pvUI->clickText('one.pdf');
$pvSettle();
same(
    [$pvKey['one.pdf'], true],
    [$pv->previewingDownload, $pv->downloadPreviewAppeared],
    'a click on a row opens its download in the preview, which comes in',
);
$pvCard = $pvUI->rect($keyed($pvUI, 'download-preview'));
same(
    [112.0, 83.6, 896.0, 592.8],
    array_map(static fn(float $v): float => round($v, 1), $pvCard),
    'the card: four fifths of the window wide, 78% of it high, in its middle',
);
$pvUI->paint();
$pvPlace = $pvUI->rt->previewPlaces[0] ?? null;
same(
    ["$pvDir/one.pdf", [0xe6e6e6, 1.0], [112.0, 148.0, 896.0, 516.0]],
    [
        $pvPlace['path'] ?? null,
        $pvPlace['color'] ?? null,
        array_map(static fn(float $v): float => round($v, 1), $pvPlace['frame'] ?? []),
    ],
    'the file in the system\'s Quick Look view under the 52-point bar, 12 points from it and from the card\'s foot to the nearest pixel, on the card\'s pale gray',
);
$pvOpenTitle = \MyPHP\App::isMacOS() ? 'Open in Preview' : 'Open';
check(
    $keyed($pvUI, 'download-preview-name') !== null
    && $pvUI->byLabel('Previous') !== null
    && $pvUI->byLabel('Next') !== null
    && $pvUI->byText($pvOpenTitle) !== null,
    'the bar: close, previous, next, the name, Open',
);
$pv->stepDownloadPreview(1);
same($pvKey['one.pdf'], $pv->previewingDownload, 'the oldest has no next');
$pvUI->key(123, 'moveLeft:');
$pvSettle();
$pvUI->paint();
same(
    [$pvKey['two.png'], "$pvDir/two.png", $pvPlace['id']],
    [$pv->previewingDownload, $pvUI->rt->previewPlaces[0]['path'] ?? null, $pvUI->rt->previewPlaces[0]['id'] ?? null],
    'the left arrow steps to the one started after it, shown in the same view',
);
$pvUI->escape();
$pvSettle();
same(
    [null, false, true, true],
    [
        $pv->previewingDownload,
        $pv->downloadPreviewAppeared,
        $keyed($pvUI, 'download-preview') === null,
        $pv->libraryVisible,
    ],
    'Escape closes the preview, and the Library under it stays',
);
$pv->previewDownload($pvKey['two.png']);
$pvSettle();
$pvUI->click(20.0, 20.0);
$pvSettle();
same(null, $pv->previewingDownload, 'so does a click on the window beside the card');
// A finished download's row drags out as the file itself (Download.dragItemProvider); one whose file is gone does not drag.
check(
    $pv->downloadDragData($pvKey['one.pdf']) instanceof \MyPHP\Transfer\Data
    && $pv->downloadDragData($pvKey['gone.zip']) === null,
    'a download with its file gives the file to a drag, one without gives nothing',
);
same(
    [true, false],
    [
        $keyed($pvUI, 'library-download-' . $pvKey['one.pdf'])->dataSource !== null,
        $keyed($pvUI, 'library-download-' . $pvKey['gone.zip'])->dataSource !== null,
    ],
    'and so its row drags, the other\'s does not',
);
// The preview's Open names where the file opens (openTitle): Preview for a PDF or a picture; else the application the system gives, asked on a Mac alone.
same(
    [true, true, false, $pvOpenTitle],
    [
        BrowserState::opensInPreview('a.PDF'),
        BrowserState::opensInPreview('/x/b.heic'),
        BrowserState::opensInPreview('c.zip'),
        $pv->downloadOpenTitle("$pvDir/one.pdf"),
    ],
    'a PDF and a picture open in Preview on a Mac, by the file\'s kind; elsewhere the button says Open',
);
same([true, true, false, false], array_map(BrowserState::wantsThumbnail(...), [
    'a.JPG',
    '/x/b.docx',
    'c.dmg',
    'noextension',
]), 'Quick Look is asked for a thumbnail of the kinds it draws, and of no other');
// Each download belongs to the profile of the tab that started it; the Downloads page lists one profile's when asked (filterMenu).
same(
    ['default', 'default', null],
    [
        $pv->downloads->items[41]['profile'],
        $pv->profiles->downloadHistory()->items[$pvKey['one.pdf']]->profileId,
        $keyed($pvUI, 'library-downloads-filter'),
    ],
    'a download of a tab of the original profile is that profile\'s, in the list and in the history; with one profile there is nothing to filter by',
);
$pvWork = $pv->profiles->create('Work');
$pvWorkTab = $pv->tabs->add('https://work.example/', false, $pvWork, $pv->spaces->selection);
$pv->downloadProgressed(
    $pvWorkTab,
    new DownloadProgress(
        44,
        DownloadStatus::AwaitingDestination,
        'https://work.example/report.pdf',
        "$pvDir/report.pdf",
        'report.pdf',
        0,
        8,
    ),
);
$pv->downloadProgressed(
    $pvWorkTab,
    new DownloadProgress(44, DownloadStatus::Completed, '', "$pvDir/report.pdf", 'report.pdf', 8, 8, 0, true),
);
$pvNames = static fn(): array => array_column(\AgcBrowser\BrowserSidebarMenuDownloadsTab::downloads($pv), 'name');
$pvSettle();
same(
    [['report.pdf', 'gone.zip', 'two.png', 'one.pdf'], true, 'Filter'],
    [
        $pvNames(),
        $keyed($pvUI, 'library-downloads-filter') !== null,
        $pvUI->byText('Filter') !== null ? 'Filter' : null,
    ],
    'with a second profile the page offers the filter, and lists all downloads until one is chosen',
);
$pv->libraryDownloadsProfile = $pvWork;
$pvSettle();
same(
    [['report.pdf'], true, false],
    [$pvNames(), $pvUI->byText('Work') !== null, $pvUI->byText('one.pdf') !== null],
    'one profile chosen, its downloads alone are listed, and the filter says which',
);
$pv->libraryDownloadsProfile = 'default';
same(
    [['gone.zip', 'two.png', 'one.pdf'], 4],
    [$pvNames(), count(\AgcBrowser\BrowserSidebarMenuDownloadsTab::downloads($pv, filtered: false))],
    'the original profile is one of the choices; the preview\'s list is of all profiles',
);
$pv->libraryDownloadsProfile = $pvWork;
$pv->libraryQuery = 'nothing-like-it';
$pvSettle();
check($pvUI->byText('No downloads found') !== null, 'a profile with no download that matches says none was found');
// Under the Library the sidebar takes no pointer; it is not read or pressed by assistive technology either.
$pvRead = static fn(): array => array_map(static fn($n): string => $n->label, $pvUI->rt->automationTree()[0]->nodes);
check(
    $pvUI->byText('New Tab') !== null && !in_array('New Tab', $pvRead(), true) && in_array('History', $pvRead(), true),
    'with the Library open the sidebar\'s New Tab is built but not read, the Library\'s own tabs are',
);
$pv->closeLibrary();
$pvSettle();
check(in_array('New Tab', $pvRead(), true), 'and it is read again once the Library has closed');
same('', $pv->libraryDownloadsProfile, 'the choice is the page\'s: gone as the Library closes');
$pv->openLibrary('downloads');
$pvSettle();
unlink("$pvDir/one.pdf");
$pv->previewDownload($pvKey['two.png']);
$pvSettle();
$pv->stepDownloadPreview(1);
same(
    [$pvKey['two.png'], ['two.png']],
    [$pv->previewingDownload, array_column($pv->previewableDownloads(), 'name')],
    'a file deleted meanwhile is no longer stepped to',
);
$pv->closeDownloadPreview();
$pvSettle();
unlink("$pvDir/two.png");
rmdir($pvDir);
same(
    [
        'now',
        '1 second ago',
        '59 seconds ago',
        '1 minute ago',
        '5 minutes ago',
        '1 hour ago',
        '23 hours ago',
        'yesterday',
        '3 days ago',
        'last week',
        '3 weeks ago',
        'last month',
        '11 months ago',
        'last year',
        '2 years ago',
    ],
    array_map(
        static fn(int $s): string => \AgcBrowser\BrowserDownloadPreviewOverlay::ago(1_800_000_000 - $s, 1_800_000_000),
        [0, 1, 59, 60, 300, 3600, 82800, 86400, 259200, 604800, 1814400, 2592000, 28512000, 31536000, 63072000],
    ),
    'how long ago a download started, in the largest whole unit, by name where one unit has one',
);
unset($pv, $pvUI);
// A click on the page beside the Library brings the page back; Escape and the way back shut it too.
$libUI->click(1000.0, 300.0);
$libUI->frame(2);
check(!$lib->libraryVisible, 'a click on the page beside the Library shuts it');
$lib->openLibrary();
$libUI->frame(2);
$libUI->escape();
$libUI->frame(2);
check(!$lib->libraryVisible, 'Escape shuts it');
$lib->openLibrary();
$libUI->frame(2);
$libUI->clickLabel('Back');
$libUI->frame(2);
check(!$lib->libraryVisible, 'and so does the way back at the foot of its tabs');
$libClock += 900_000_000;
$libUI->frame(3);
$libUI->clickLabel('Library');
$libUI->frame(2);
check(
    $lib->libraryVisible && $lib->libraryTab === 'downloads',
    'home again, the sidebar takes its clicks: its Library button opens the page shown last',
);
$lib->closeLibrary();
$lib->selectLibraryTab('history');
$libUI->frame(1);
$libClock += 900_000_000;
$libUI->frame(3);
$lib->showDownloads();
$libUI->frame(2);
same(
    [true, 'downloads'],
    [$lib->libraryVisible, $lib->libraryTab],
    'showDownloads() opens the Library on its Downloads page, as Nook\'s (the sidebar has no Downloads button: Nook\'s and Arc\'s have none)',
);
$lib->closeLibrary();
unset($libUI, $lib);
// END of the Library's checks

// M3.7: Split View, Peek overlay, and External Mini Window mode.
$m37 = new BrowserState(BrowserProfiles::memory());
$m37Sp = $m37->spaces->selection;
$sT1 = $m37->tabs->add('https://left.example/', true, null, $m37Sp);
$m37->tabs->titleChanged($sT1, 'Left Page');
$m37->selectionChanged();
$sT2 = $m37->tabs->add('https://right.example/', false, null, $m37Sp);
$m37->tabs->titleChanged($sT2, 'Right Page');
$m37->enterSplit($sT2, 'right');
check(
    $m37->isSplit() && $m37->splitLeftId === $sT1 && $m37->splitRightId === $sT2,
    'enterSplit pairs active tab on left with target on right',
);
same('left', $m37->splitSideOf($sT1), 'splitSideOf identifies left pane');
same('right', $m37->splitSideOf($sT2), 'splitSideOf identifies right pane');
$m37UI = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37UI->frame(3);
// Arc's pane toolbar: back, forward, the link and the domain alone, close; reload only on the pane in use.
check(
    $m37UI->byLabel('Back') !== null
    && $m37UI->byLabel('Close Split Pane') !== null
    && $m37UI->byText('left.example') !== null
    && $m37UI->byText('right.example') !== null,
    'each split pane has Arc\'s toolbar: back, forward, its domain, close',
);
check(
    $m37UI->byText('https://left.example/') === null && $m37UI->byLabel('Swap Panes') === null,
    'the toolbar shows the domain alone, no swap button',
);
// Nook's SplitTabRow: the pair is one sidebar row, the two titles side by side.
$m37Count = function (\MyPHP\UI\Node $n, string $text) use (&$m37Count): int {
    $c = ($n->kind === \MyPHP\UI\Node::RICH ? $n->plainText() : $n->text) === $text ? 1 : 0;
    foreach ($n->kids as $k) {
        $c += $m37Count($k, $text);
    }
    return $c;
};
$m37Root = new \ReflectionProperty($m37UI, 'root')->getValue($m37UI);
same(
    [2, 2],
    [$m37Count($m37Root, 'Left Page'), $m37Count($m37Root, 'Right Page')],
    'each title shows twice: in the sidebar\'s one row of the pair, and in its pane, which shows it until the page loads',
);
// Arc's measures, taken from its screenshot: 28pt buttons 36pt apart from 7.5pt in, 10pt around and between the panes.
$m37All = function (\MyPHP\UI\Node $n, string $label) use (&$m37All): array {
    $out = $n->label === $label ? [$n] : [];
    foreach ($n->kids as $k) {
        $out = [...$out, ...$m37All($k, $label)];
    }
    return $out;
};
$m37Paned = fn(string $label) => array_values(array_filter(
    $m37All($m37Root, $label),
    fn($n) => $n->x > $m37->sidebarWidth,
));
[$m37Back, $m37Fwd] = [$m37Paned('Back')[0] ?? null, $m37Paned('Forward')[0] ?? null];
$m37Close = $m37Paned('Close Split Pane');
same(
    [28.0, 28.0, 36.0],
    [$m37Back?->w, $m37Back?->h, $m37Fwd === null || $m37Back === null ? null : $m37Fwd->x - $m37Back->x],
    'the pane toolbar\'s buttons are Arc\'s: 28pt, 36pt apart',
);
$m37RightBack = $m37Paned('Back')[1] ?? null;
same(
    [10.0, 10.0],
    count($m37Close) === 2 && $m37RightBack !== null
        ? [
            round($m37RightBack->x - 7.5 - ($m37Close[0]->x + 28 + 7.5), 1),
            round(1120 - ($m37Close[1]->x + 28 + 7.5), 1),
        ] : null,
    'the panes have Arc\'s 10pt between them and at the window\'s edge',
);
// The panes clip what they hold to their 6pt corners (the toolbar's background showed past them), and the one in use glows with
// Arc's soft light, white at 20% blurred over 8pt, the other not.
$m37Panes = [];
$m37Find = function (\MyPHP\UI\Node $n) use (&$m37Find, &$m37Panes, $m37): void {
    if ($n->x > $m37->sidebarWidth && $n->radius === 6.0 && $n->h > 400) {
        $m37Panes[] = $n;
    }
    foreach ($n->kids as $k) {
        $m37Find($k);
    }
};
$m37Find($m37Root);
$m37Glow = array_map(static fn($n) => array_values(array_filter(
    new \ReflectionProperty($n, 'shadows')->getValue($n),
    static fn(array $sh) => $sh[5] > 0,
)), $m37Panes);
same(
    [2, true, true],
    [count($m37Panes), ($m37Panes[0]->clip ?? 0) !== 0, ($m37Panes[1]->clip ?? 0) !== 0],
    'both panes clip to their 6pt corners',
);
same(
    [[[0.0, 0.0, 16.0, 0.0, 0xFFFFFF, 0.2, false]]],
    array_values(array_filter($m37Glow, static fn(array $g) => $g !== [])),
    'one pane glows: Arc\'s light, white at 20%, blurred over 8pt',
);
unset($m37Count, $m37All, $m37Find);
// After Arc's launch no page is chosen but the pair stays: a click on a half of its row opens that tab (MyPHP's sidebar wrote
// back the empty choice it started the frame with over the row's own, UI-26).
$m37->tabs->selection = '';
$m37->selectionChanged();
$m37Pick = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Pick->frame(3);
$m37Pick->clickText('Right Page');
\MyPHP\App::dispatch();
$m37Pick->frame(3);
same($sT2, $m37->tabs->selection, 'a click on a half of the pair\'s row opens that tab');
check(
    !str_contains((string) file_get_contents(__DIR__ . '/../src/BrowserApplication.php'), '->setBounds('),
    'a saved window is made where it was, not moved there after its first frame told readyToShow to nobody',
);
unset($m37Pick);
// The pair's row has Arc's four looks: not chosen, no close button; not chosen under the pointer, one at its end for the pair;
// chosen (so on entering the split), the halves as tiles and no close button; chosen under the pointer, one on each tile.
$m37Look = function (string $selection, bool $hovered) use ($m37): array {
    $m37->tabs->selection = $selection;
    $m37->hoveredSplitRow = $hovered;
    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
    $ui->frame(3);
    return [
        $ui->byLabel('Close: Left Page') !== null,
        $ui->byLabel('Close: Right Page') !== null,
        $ui->byLabel('Close: Left Page · Right Page') !== null,
    ];
};
same([false, false, false], $m37Look('', false), 'the pair\'s row not chosen has no close button');
same([false, false, true], $m37Look('', true), 'not chosen under the pointer, one at its end closes the pair');
same([false, false, false], $m37Look($sT2, false), 'chosen, its halves are tiles with none');
same([true, true, false], $m37Look($sT2, true), 'chosen and under the pointer, each tile has its own');
$m37->tabs->selection = $sT2;
$m37->hoveredSplitRow = true;
$m37Tiles = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Tiles->frame(3);
$m37X = $m37Tiles->byLabel('Close: Left Page');
same(
    [16.0, 16.0],
    [$m37X?->w, $m37X?->h],
    'a tile\'s close button keeps its size in a narrow tile: the title is cut short, not the button',
);
$m37TileOf = function (\MyPHP\UI\Node $n, \MyPHP\UI\Node $x) use (&$m37TileOf): ?\MyPHP\UI\Node {
    foreach ($n->kids as $k) {
        if ($k === $x) {
            return $n;
        }
        if (($f = $m37TileOf($k, $x)) !== null) {
            return $f;
        }
    }
    return null;
};
$m37Row = $m37X === null ? null : $m37TileOf(new ReflectionProperty($m37Tiles, 'root')->getValue($m37Tiles), $m37X);
while ($m37Row !== null && $m37Row->radius !== 8.0) {
    $m37Row = $m37TileOf(new ReflectionProperty($m37Tiles, 'root')->getValue($m37Tiles), $m37Row);
}
same(
    13.0,
    $m37Row === null ? null : round($m37Row->x + $m37Row->w - ($m37X->x + ($m37X->w / 2)), 1),
    'a tile\'s close button sits as Arc\'s, its middle 13pt in from the tile\'s edge',
);
unset($m37TileOf, $m37Row);
unset($m37Tiles, $m37X);
$m37->tabs->selection = '';
$m37->hoveredSplitRow = true;
$m37Row = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Row->frame(3);
$m37X = $m37Row->byLabel('Close: Left Page · Right Page');
same(
    [20.0, 18.0],
    [$m37X?->w, $m37X === null ? null : round($m37->sidebarWidth - 10 - ($m37X->x + $m37X->w) + ($m37X->w / 2), 2)],
    'the pair\'s close button keeps its 20pt, Arc\'s cross 18pt in from the row\'s edge (MyPHP squeezed it under its background, UI-29)',
);
unset($m37Row, $m37X);
$m37->hoveredSplitRow = false;
$m37->tabs->selection = $sT2;
// A click in a pane's page (MyPHP's Page 'mouseDown') makes that pane the one in use, as Nook's; a page outside the split changes nothing.
$m37->tabs->selection = $sT1;
$m37->selectionChanged();
$m37->pageMouseDown($sT2);
same($sT2, $m37->tabs->selection, 'a click in the other pane\'s page makes it the one in use');
$m37Outside = $m37->tabs->add('https://outside.example/', false, null, $m37Sp);
$m37->pageMouseDown($m37Outside);
same($sT2, $m37->tabs->selection, 'a page outside the split getting the focus chooses nothing');
check(
    str_contains(
        $flatSource(__DIR__ . '/../src/State/BrowserStatePageEvents.php'),
        "->on('mouseDown', static function () use (\$weak, \$id): void { \$weak->get()?->pageMouseDown(\$id); });",
    )
    && !str_contains(
        $flatSource(__DIR__ . '/../src/State/BrowserStateChromium.php')
            . $flatSource(__DIR__ . '/../src/State/BrowserStatePageEvents.php'),
        "->on('focus', static function () use (\$weak, \$id)",
    ),
    'each page reports a press in it to the window it is in, not its focus: the focus also moves by itself as the pair shows again',
);
$m37->closeTab($m37Outside);
// After Arc's launch nothing is chosen and the pair waits, its pages unloaded: a page of it getting the focus then chooses
// nothing, and the window loads the pair only with a half of it chosen.
// The pair's halves share the row evenly, a long title cut short, a short one whole (MyPHP UI-33): Grok beside a long title.
$m37Titles = [$m37->tabs->items[$sT1]['title'], $m37->tabs->items[$sT2]['title']];
$m37->tabs->update($sT1, ['title' => 'pig — AI coding agent for terminal and browser']);
$m37->tabs->update($sT2, ['title' => 'Grok']);
$m37->tabs->selection = '';
$m37->selectionChanged();
$m37->hoveredSplitRow = false;
$m37Even = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Even->frame(3);
$m37Grok = $m37Even->byText('Grok');
check(
    $m37Grok !== null && $m37Grok->w >= 26.0,
    'beside a long title the short one shows whole in its half of the pair',
);
$m37->hoveredSplitRow = true;
$m37Hover = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Hover->frame(3);
same(
    [$m37Grok?->x, $m37Even->byText('pig — AI coding agent for terminal and browser')?->x],
    [$m37Hover->byText('Grok')?->x, $m37Hover->byText('pig — AI coding agent for terminal and browser')?->x],
    'the pair\'s cross comes over the row as Arc\'s: neither half moves',
);
$m37->hoveredSplitRow = false;
unset($m37Hover);
$m37->tabs->update($sT1, ['title' => $m37Titles[0]]);
$m37->tabs->update($sT2, ['title' => $m37Titles[1]]);
unset($m37Even, $m37Grok, $m37Titles);
// Arc's: back to the pair from another tab, either half of its row brings back the pane last in use; a half chooses itself
// only with the pair chosen (a second click).
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
$m37Away = $m37->tabs->add('https://away.example/', true, null, $m37Sp);
$m37->selectionChanged();
$m37Back = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Back->frame(3);
$m37Back->clickText($m37->tabLabel($m37->tabs->items[$sT1]));
\MyPHP\App::dispatch();
$m37Back->frame(3);
same($sT2, $m37->tabs->selection, 'back to the pair by its left half, the right pane last in use is chosen again');
$m37Back->clickText($m37->tabLabel($m37->tabs->items[$sT1]));
\MyPHP\App::dispatch();
$m37Back->frame(3);
same($sT1, $m37->tabs->selection, 'and a second click on the left half chooses it');
$m37->closeTab($m37Away);
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
unset($m37Back, $m37Away);
// Coming to the pair from another tab, its first frame lays the panes out beside the sidebar, not across the window over it
// (the split's GeometryReader was built for the window's width first: MyPHP UI-34).
$m37Other = $m37->tabs->add('https://other.example/', true, null, $m37Sp);
$m37->selectionChanged();
$m37Jump = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Jump->frame(3);
$m37->tabs->selection = $sT1;
$m37->selectionChanged();
$m37Jump->frame(1);
$m37Xs = [];
$m37Walk = function (\MyPHP\UI\Node $n) use (&$m37Walk, &$m37Xs): void {
    if ($n->text === 'left.example') {
        $m37Xs[] = $n->x;
    }
    foreach ($n->kids as $k) {
        $m37Walk($k);
    }
};
$m37Walk(new ReflectionProperty($m37Jump, 'root')->getValue($m37Jump));
$m37PaneX = $m37Xs === [] ? null : max($m37Xs); // the left pane's toolbar, its domain: right of the sidebar's address
$m37First = $m37PaneX;
$m37Xs = [];
$m37Jump->frame(3);
$m37Walk(new ReflectionProperty($m37Jump, 'root')->getValue($m37Jump));
same(
    [true, max($m37Xs)],
    [$m37First !== null, $m37First],
    'coming from another tab, the pair\'s first frame lays its panes where they stay, not wider across the window and over the sidebar',
);
$m37->closeTab($m37Other);
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
unset($m37Jump, $m37Xs, $m37Walk, $m37PaneX, $m37First, $m37Other);
$m37->tabs->selection = '';
$m37->selectionChanged();
$m37->pageMouseDown($sT2);
same('', $m37->tabs->selection, 'with nothing chosen, a press in a page of the pair chooses nothing');
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/BrowserState.php'),
        'if ($this->isInSplit($this->tabs->selection)) { // the pair loads only when it is on screen',
    ),
    'the window loads the pair\'s pages only with a half of it chosen',
);
// Crash-loop guard: a run that never quit leaves its marker; the next launch reads the last sites from it and loads no tab.
$guardDir = sys_get_temp_dir() . '/agc-crash-guard-' . getmypid();
@mkdir($guardDir);
file_put_contents("$guardDir/running.json", json_encode(['hosts' => ['chatgpt.com', 'mail.google.com']]));
\AgcBrowser\BrowserCrashGuard::start($guardDir);
check(
    \AgcBrowser\BrowserCrashGuard::takeUncleanExit() === ['chatgpt.com', 'mail.google.com']
    && \AgcBrowser\BrowserCrashGuard::takeUncleanExit() === null,
    'a launch after a crash learns the last sites once, for the first window only',
);
\AgcBrowser\BrowserCrashGuard::committed('https://chatgpt.com/c/1');
\AgcBrowser\BrowserCrashGuard::committed('https://news.example/a');
\AgcBrowser\BrowserCrashGuard::committed('https://chatgpt.com/c/2');
check(
    json_decode((string) file_get_contents("$guardDir/running.json"), true) === ['hosts' => [
        'chatgpt.com',
        'news.example',
    ]],
    'the marker keeps only hosts, the newest first, each once',
);
// Even when Arc launch has the Command Palette open, the crash toast stays visible above it.
$m37->openTab();
\MyPHP\App::dispatch();
$m37->showToast('exclamationmark.triangle', 'AGC Browser quit unexpectedly', 'Last sites opened: chatgpt.com', 12.0);
$m37ToastUI = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37ToastUI->frame(3);
same(
    [true, true],
    [$m37->addressPanelVisible(), $m37ToastUI->byText('AGC Browser quit unexpectedly') !== null],
    'crash notice toast stays visible while the Command Palette is open',
);
$m37->dismissToast();
$m37->dismissAddress();
unset($m37ToastUI);
$guardSrc = $flatSource(__DIR__ . '/../src/BrowserApplication.php');
check(
    str_contains(
        $guardSrc,
        'if (!$state->restoreAfterCrash()) { $state->ensureActiveLoaded(); $state->startBackgroundLoads(); }',
    ),
    'after a crash the window neither loads the shown tab nor warms the restored ones',
);
$guardSrc = $flatSource(__DIR__ . '/../src/BrowserState.php');
check(
    str_contains($guardSrc, 'CrashReporter::canShare() ? $this->confirmCrashShare($title,')
    && str_contains(
        $flatSource(__DIR__ . '/../src/State/BrowserStateProfilesPrivacy.php'),
        'if ($choice->button !== 0) { return; } $link = CrashReporter::shareLatest();',
    ),
    'the notice after a crash offers its report through the one sharing consent; nothing is sent without Share Report',
);
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
unset($m37Look);
// A tab dragged from the sidebar over the page shows Nook's two split cards (SplitPreviewOverlay): 20pt in from each side,
// centered, the drop taking a card's 237 x 394 and its magnet drawing it 45% of the way toward the pointer.
$m37At = \AgcBrowser\BrowserSplitPreviewOverlay::locate([260.0, 8.0, 852.0, 744.0], 300.0, 380.0);
same(
    ['left', 'left'],
    [$m37At['drop'], $m37At['magnet']],
    'over the left card, a drop takes the left side and its magnet holds the tab',
);
same(
    [[round((300 - (280 + 157.5)) * 0.45, 2), round((380 - (8 + 372)) * 0.45, 2)], [0.0, 0.0]],
    [array_map(fn($v) => round($v, 2), $m37At['pull']['left']), $m37At['pull']['right']],
    'the left card is drawn 45% of the way toward the pointer, the right one stays',
);
$m37At = \AgcBrowser\BrowserSplitPreviewOverlay::locate([260.0, 8.0, 852.0, 744.0], 1112.0 - 20.0 - 100.0, 380.0);
same(['right', 'right'], [$m37At['drop'], $m37At['magnet']], 'over the right card, the right side');
$m37At = \AgcBrowser\BrowserSplitPreviewOverlay::locate([260.0, 8.0, 852.0, 744.0], 686.0, 380.0);
same([null, null], [$m37At['drop'], $m37At['magnet']], 'between the cards, neither');
$m37Drag = $m37->tabs->add('https://dragged.example/', false, null, $m37Sp);
$m37Resolve = new ReflectionMethod($m37, 'resolvePointerDrop');
$m37Commit = new ReflectionMethod($m37, 'commitPointerDrop');
$m37->recordDropRect('sidebar', [0.0, 0.0, 260.0, 760.0]);
$m37->recordDropRect('new-tab', [8.0, 300.0, 244.0, 36.0]);
$m37->recordDropRect('page', [260.0, 8.0, 852.0, 744.0]);
$m37Resolve->invoke($m37, $m37Drag, 'ordinary', 686.0, 380.0);
same(
    [true, null, 'split'],
    [$m37->splitPreview, $m37->splitPreviewSide, $m37->dropTargetSection],
    'over the page, the cards show, neither under the pointer',
);
$m37Cards = new Headless(Content::file(__DIR__ . '/../view.php', $m37)->view, 1120, 760);
$m37Cards->frame(3);
same(
    [true, true],
    [$m37Cards->byText('Replace left split') !== null, $m37Cards->byText('Replace right split') !== null],
    'with a split, the cards replace a side of it',
);
unset($m37Cards);
$m37Commit->invoke($m37, $m37Drag, 'ordinary');
same(
    [false, $sT1, $sT2],
    [$m37->splitPreview, $m37->splitLeftId, $m37->splitRightId],
    'dropped between the cards, nothing changes and the cards go',
);
$m37Resolve->invoke($m37, $m37Drag, 'ordinary', 300.0, 380.0);
same(
    ['left', 'left'],
    [$m37->splitPreviewSide, $m37->splitDropSide],
    'over the left card it is the one under the pointer',
);
$m37Commit->invoke($m37, $m37Drag, 'ordinary');
same(
    [$m37Drag, $sT2, $m37Drag, false],
    [$m37->splitLeftId, $m37->splitRightId, $m37->tabs->selection, $m37->splitPreview],
    'dropped on the left card, the tab replaces the left pane and is chosen',
);
$m37->enterSplit($sT1, 'left');
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
$m37Resolve->invoke($m37, $m37Drag, 'ordinary', 120.0, 380.0);
same(false, $m37->splitPreview, 'back over the sidebar, the cards go');
// Nook's SplitHalfTab: a half of the sidebar's pair row is its tab's drag source, dimmed while dragged, dropping as any tab.
$m37UI->frame(3);
[$m37Hx, $m37Hy] = $m37UI->middle($m37UI->find($m37UI->byText($m37->tabLabel($m37->tabs->items[$sT2]))->id));
$m37UI->press($m37Hx, $m37Hy);
$m37UI->drag($m37Hx, $m37Hy + 20);
$m37UI->frame(2);
same($sT2, $m37->draggingRowId, 'dragging the right half of the pair row drags its tab');
$m37UI->release($m37Hx, $m37Hy + 20);
$m37UI->frame(2);
same(
    [null, $sT1, $sT2],
    [$m37->draggingRowId, $m37->splitLeftId, $m37->splitRightId],
    'let go on the row, the pair stays as it was',
);
$m37Resolve->invoke($m37, $sT2, 'ordinary', 300.0, 380.0);
$m37Commit->invoke($m37, $sT2, 'ordinary');
same(
    [$sT1, $sT2],
    [$m37->splitLeftId, $m37->splitRightId],
    'the right half dropped on the left card leaves the pair, a tab cannot be both panes',
);
same(count($m37->ordinaryOutline()) - 1, count($m37->shownOrdinaryOutline()), 'the pair is one row of the sidebar');
$m37Resolve->invoke($m37, $sT1, 'ordinary', 120.0, 300.0 + 30.5 + (38.0 * count($m37->shownOrdinaryOutline())) + 10.0);
same(
    ['ordinary', count($m37->ordinaryOutline())],
    [$m37->dropTargetSection, $m37->dropIndex],
    'below the last row drawn is past the last tab, the pair counted as one row',
);
$m37Commit->invoke($m37, $sT1, 'ordinary');
same(
    'tab:' . $sT1,
    array_column($m37->ordinaryOutline(), 'key')[count($m37->ordinaryOutline()) - 1],
    'the left half dropped there moves its tab to the end',
);
same(
    [$sT1, $sT2, $sT1],
    [$m37->splitLeftId, $m37->splitRightId, $m37->splitAnchorId()],
    'the pair stays, its row now with the left tab at the end',
);
unset($m37Hx, $m37Hy);
// Nook's SpaceView.splitPair looks at every row drawn: with both tabs pinned, the pair is one row in the pinned section.
$m37->pinTab($sT1, \AgcBrowser\BrowserSavedItems::PINNED);
$m37->pinTab($sT2, \AgcBrowser\BrowserSavedItems::PINNED);
$m37S1 = $m37->tabs->items[$sT1]['savedId'];
$m37S2 = $m37->tabs->items[$sT2]['savedId'];
same(
    [$sT1, $sT2, count($m37->saved->pinnedOutline($m37Sp)) - 1],
    [$m37->splitAnchorId(), $m37->splitHiddenHalf(), count($m37->shownPinnedOutline())],
    'both pinned: the pair takes the pinned row of the left tab, the right has none',
);
$m37UI->frame(3);
same(
    [true, true, false],
    [
        $keyed($m37UI, 'split-row') !== null,
        $keyed($m37UI, 'saved-row-' . $m37S1) === null,
        $keyed($m37UI, 'saved-row-' . $m37S2) !== null,
    ],
    'drawn as one row, neither pinned row on its own',
);
$m37->removeSaved($m37S1);
$m37->removeSaved($m37S2);
same([$sT1, $sT2], [$m37->splitLeftId, $m37->splitRightId], 'unpinned again, the pair stays');
unset($m37S1, $m37S2);
// Reading the top color keeps Chromium drawing the page (its screencast): only the split's panes read it, not every tab (42% of a
// core idle with five tabs); the split's setters turn it on and off, a pane loaded later turns it on.
$m37Src =
    (string) file_get_contents(__DIR__ . '/../src/BrowserState.php')
    . file_get_contents(__DIR__ . '/../src/State/BrowserStateChromium.php');
same(
    1,
    substr_count($m37Src, "->on('topColorChanged'"),
    'the top color is listened to in one place, the sync of the split panes',
);
check(
    str_contains(
        $flatSource(__DIR__ . '/../src/BrowserState.php'),
        'public ?string $splitLeftId = null { set { $this->splitLeftId = $value; $this->syncTopColor(); } }',
    )
    && str_contains($m37Src, '$this->syncTopColor(); // a pane of the split, loaded now'),
    'setting a pane, and loading one, syncs the top color readers',
);
$m37Stops = new \ReflectionProperty($m37, 'topColorStops');
same([], $m37Stops->getValue($m37), 'panes with no page loaded read no top color');
unset($m37Src, $m37Stops);
// Arc's split pane toolbar takes the color along its page's top edge (Page::topColor): white icons and text on a dark one, black on a light one.
$m37Ink = function () use ($m37UI, $keyed): ?array {
    $m37UI->frame(2);
    $bar = $keyed($m37UI, 'split-toolbar-left');
    $n = $bar === null ? null : $m37UI->byText('left.example', $bar);
    return $n?->ts === null ? null : [$n->ts->color, round($n->ts->alpha, 2)];
};
$m37->tabs->update($sT1, ['topColor' => 0x102030]);
same([0xffffff, 0.76], $m37Ink(), 'a dark top color: the pane toolbar is in it, its domain white at 76%');
$m37->tabs->update($sT1, ['topColor' => 0xf0f0e0]);
same([0x000000, 0.76], $m37Ink(), 'a light one: black');
$m37->tabs->update($sT1, ['topColor' => null]);
$m37None = $m37Ink();
check(
    $m37None !== null && $m37None[1] === 0.76 && !in_array($m37None[0], [0x000000, 0xffffff], true),
    'none: the window background, the primary text color',
);
unset($m37None);
unset($m37Ink);
// Arc's divider handle, measured: 2 by 24pt in the middle of the 10pt gap.
$m37Handle = $keyed($m37UI, 'split-handle');
$m37Gap = $keyed($m37UI, 'split-divider');
$m37HR = $m37Handle === null ? null : $m37UI->rect($m37Handle);
$m37GR = $m37Gap === null ? null : $m37UI->rect($m37Gap);
same(
    [2.0, 24.0, 4.0],
    $m37HR === null || $m37GR === null
        ? null
        : [round($m37HR[2], 1), round($m37HR[3], 1), round($m37HR[0] - $m37GR[0], 1)],
    'the split handle is 2 by 24pt, 4pt into the 10pt gap',
);
unset($m37Handle, $m37Gap, $m37HR, $m37GR);
// A pinned tab (as one in a folder) splits as well, as Nook's tab of it; a folder does not.
$m37->pinTab($m37Drag, \AgcBrowser\BrowserSavedItems::PINNED);
$m37Pinned = $m37->tabs->items[$m37Drag]['savedId'];
$m37Resolve->invoke($m37, $m37Pinned, \AgcBrowser\BrowserSavedItems::FOLDER, 300.0, 380.0);
same(false, $m37->splitPreview, 'a folder dragged over the page shows no cards');
$m37Resolve->invoke($m37, $m37Pinned, \AgcBrowser\BrowserSavedItems::PINNED, 1000.0, 380.0);
same(
    ['right', 'split'],
    [$m37->splitDropSide, $m37->dropTargetSection],
    'a pinned tab over the right card shows it under the pointer',
);
$m37Commit->invoke($m37, $m37Pinned, \AgcBrowser\BrowserSavedItems::PINNED);
same(
    [$sT1, $m37Drag, $m37Drag],
    [$m37->splitLeftId, $m37->splitRightId, $m37->tabs->selection],
    'dropped there, its tab takes the right pane',
);
$m37->enterSplit($sT2, 'right');
$m37->tabs->selection = $sT2;
$m37->selectionChanged();
// A Favorite does not go into the split itself, as Arc's: a copy of its tab does (an open tab, at its page with its back list), the
// Favorite staying as it was. Without a window no tab opens here, so the split is left as it was too.
$m37Fav = $m37->tabs->add('https://fav.example/', false, null, $m37Sp);
$m37->pinTab($m37Fav, \AgcBrowser\BrowserSavedItems::FAVORITE);
$m37FavId = $m37->tabs->items[$m37Fav]['savedId'];
$m37Resolve->invoke($m37, $m37FavId, \AgcBrowser\BrowserSavedItems::FAVORITE, 300.0, 380.0);
$m37Commit->invoke($m37, $m37FavId, \AgcBrowser\BrowserSavedItems::FAVORITE);
same(
    [$sT1, $sT2, $m37FavId],
    [$m37->splitLeftId, $m37->splitRightId, $m37->tabs->items[$m37Fav]['savedId']],
    'a Favorite dropped on a card does not put its own tab in the split',
);
$m37->removeSaved($m37FavId);
$m37->closeTab($m37Fav);
unset($m37Fav, $m37FavId);
$m37->removeSaved($m37Pinned);
$m37->cancelDrag();
$m37->closeTab($m37Drag);
unset($m37At, $m37Drag, $m37Resolve, $m37Commit, $m37Pinned);
$m37->resizeSplit(1000.0, 800.0);
same(0.8, $m37->splitFraction, 'resizeSplit clamps maximum fraction at 0.8');
$m37->finishSplitResize();
$m37->resetSplitFraction();
same(0.5, $m37->splitFraction, 'resetSplitFraction restores 50/50 split');
$m37->swapSplitPanes();
same([$sT2, $sT1], [$m37->splitLeftId, $m37->splitRightId], 'swapSplitPanes exchanges left and right panes');
$m37->closeTab($sT2);
check(
    !$m37->isSplit() && $m37->tabs->selection === $sT1,
    'closing a split pane exits Split View cleanly and selects survivor',
);
// Peek overlay: safe URL filter, same-URL toggle, Expand to Tab, Expand to Split.
$m37->openPeek('javascript:alert(1)');
check($m37->peek === null, 'Peek rejects unsafe non-http(s) URLs');
$m37->openPeek('https://peek.example/article', 'Peek Article');
$m37UI->frame(3);
check(
    $m37->peek !== null && $m37UI->byLabel('Expand to Tab') !== null && $m37UI->byLabel('Open in Split') !== null,
    'Peek exposes the icon-only Expand to Tab and Open in Split actions',
);
$m37->openPeek('https://peek.example/article');
check($m37->peek === null, 'opening Peek with the same URL toggles it closed');
$m37->openPeek('https://peek-split.example/', 'Peek Split');
$m37->expandPeekToSplit();
check(
    $m37->peek === null && $m37->isSplit() && ($m37->tabs->items[$m37->splitRightId]['title'] ?? '') === 'Peek Split',
    'expandPeekToSplit adopts Peek page into right Split View pane',
);
// Mini Window adopt callback.
$adopted = null;
$m37Mini = new BrowserState(BrowserProfiles::memory());
$m37Mini->miniMode = true;
$m37Mini->visibility = \NavigationSplitViewVisibility::detailOnly;
$m37Mini->tabs->add('https://external.example/link', true, null, $m37Mini->spaces->selection);
$m37Mini->onAdoptMini = static function (string $url, ?string $sp) use (&$adopted): void {
    $adopted = [$url, $sp];
};
$m37Mini->adoptMiniIntoSpace('sp-target');
same(
    ['https://external.example/link', 'sp-target'],
    $adopted,
    'Mini Window adoptMiniIntoSpace forwards URL and target Space',
);
same('Add Split View', $appMenu->itemById('browser-split-add')?->label, 'Add Split View menu item registered');
same('Swap Split Panes', $appMenu->itemById('browser-split-swap')?->label, 'Swap Split Panes menu item registered');
same('Exit Split View', $appMenu->itemById('browser-split-exit')?->label, 'Exit Split View menu item registered');
unset($m37UI, $m37, $m37Mini);

// M3.8: Media Controls bar, Tab Mute, Active-Media hibernation/archive protection, Print & PDF detection.
$m38 = new BrowserState(BrowserProfiles::memory());
$m38Sp = $m38->spaces->selection;
$m38Music = $m38->tabs->add('https://music.example/playlist', true, null, $m38Sp);
$m38->tabs->titleChanged($m38Music, 'Focus Radio');
$m38->selectionChanged();
$m38->setTabAudible($m38Music, true);
$m38Pdf = $m38->tabs->add('https://docs.example/manual.pdf', true, null, $m38Sp);
$m38->tabs->titleChanged($m38Pdf, 'Manual PDF');
$m38->selectionChanged();
check($m38->isCurrentPagePdf(), 'isCurrentPagePdf detects .pdf URL path');
same(
    [
        'https://a.example/x.pdf',
        'https://a.example/x.pdf?v=1#page=3',
        'https://a.example/x.pdf#nameddest=intro',
        'https://a.example/page#toolbar=1',
        'https://a.example/q?a=1&toolbar=0',
    ],
    array_map(BrowserTabs::withoutPdfToolbarParameter(...), [
        'https://a.example/x.pdf#toolbar=0',
        'https://a.example/x.pdf?v=1#page=3&toolbar=0',
        'https://a.example/x.pdf#nameddest=intro&toolbar=0',
        'https://a.example/page#toolbar=1',
        'https://a.example/q?a=1&toolbar=0',
    ]),
    'an address a page reports loses the PDF viewer\'s toolbar parameter the engine added, and nothing else',
);
new ReflectionMethod(BrowserState::class, 'navigated')->invoke(
    $m38,
    $m38Pdf,
    'https://docs.example/manual.pdf#toolbar=0',
);
same(
    ['https://docs.example/manual.pdf', true],
    [$m38->tabs->items[$m38Pdf]['url'], $m38->isCurrentPagePdf()],
    'a PDF\'s tab keeps the address the user asked for, not the one with the parameter',
);
check(
    str_contains((string) file_get_contents(__DIR__ . '/../app.php'), "putenv('MYPHP_CEF_HIDE_PDF_TOOLBAR=1');"),
    'the app asks the engine for the PDF viewer without its toolbar',
);
$m38->saveCurrentPdf();
check(!$m38->showError, 'Save PDF on a tab whose page is not loaded does nothing, and that is no error');
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/State/BrowserStateWindowing.php'),
        '$view->page()->downloadURL($view->page()->url());',
    ),
    'Save PDF downloads the address the page shows',
);
// The PDF controls (Nook's PDFControlsView): five buttons in one group, centred over the bottom of the page.
$pdfReveals = $m38->pdfControlsReveal;
$m38->pdfControlsHovered = true; // left over from a PDF whose controls went away under the pointer
$pdfUI = new Headless(
    fn(\MyPHP\UI\Context $c) => Content::render(fn() => \AgcBrowser\BrowserPdfControls::view($m38), $c),
    800,
    600,
);
$pdfUI->frame(3);
$pdfBar = $pdfUI->rect($keyed($pdfUI, 'pdf-controls-bar'));
same(
    [324.0, 544.0, 152.0, 32.0],
    $pdfBar,
    'the group: five 28-point buttons 2 apart with 2 around them, centred, 24 above the bottom',
);
same([true, true, true, true, true], array_map(static fn(string $l): bool => $pdfUI->byLabel($l) !== null, [
    'Zoom Out',
    'Zoom In',
    'Open in Preview',
    'Print',
    'Save PDF',
]), 'Zoom Out, Zoom In, Open in Preview, Print, Save PDF');
same(
    [$pdfReveals + 1, false, 0.0],
    [$m38->pdfControlsReveal, $m38->pdfControlsHovered, $keyed($pdfUI, 'pdf-controls-bar')->pose->fade],
    'the controls show as they appear, the pointer not on them',
); // a declarative opacity is the pose's fade: 0 shown, 1 gone
$m38->autoHidePdfControls($pdfReveals);
check($m38->pdfControlsVisible(), 'the three seconds of an earlier reveal ending do not hide them');
$m38->autoHidePdfControls($pdfReveals + 1);
$pdfUI->frame(2);
same(
    [false, 1.0],
    [$m38->pdfControlsVisible(), $keyed($pdfUI, 'pdf-controls-bar')->pose->fade],
    'three seconds after the last reveal they are gone',
);
$m38->pointerMovedOverPage(100.0);
$m38->pointerMovedOverPage(100.2);
$m38->pointerMovedOverPage(100.3);
same(
    [$pdfReveals + 3, true],
    [$m38->pdfControlsReveal, $m38->pdfControlsVisible()],
    'the pointer moving over the page shows them again, at most every quarter of a second',
);
$m38->autoHidePdfControls($pdfReveals + 3);
$m38->pdfControlsHovered = true;
check($m38->pdfControlsVisible(), 'and they stay while the pointer is on them');
$m38->pdfControlsHovered = false;
$m38->tabs->selection = $m38Music;
$m38->pointerMovedOverPage(200.0);
same($pdfReveals + 3, $m38->pdfControlsReveal, 'on a page that is no PDF the pointer shows nothing');
$m38->tabs->selection = $m38Pdf;
new ReflectionMethod(BrowserState::class, 'navigated')->invoke($m38, $m38Pdf, 'https://docs.example/manual.pdf');
same(
    [$pdfReveals + 4, true],
    [$m38->pdfControlsReveal, $m38->pdfControlsVisible()],
    'a PDF that loads shows its controls',
);
check(
    str_contains(
        $flatSource(__DIR__ . '/../src/Views/BrowserWorkspacePage.php'),
        '$this->isCurrentPagePdf() ? \AgcBrowser\BrowserPdfControls::view($this) : null',
    )
    && str_contains(
        $flatSource(__DIR__ . '/../src/Views/BrowserWorkspacePage.php'),
        '->onContinuousHover(function (\MyPHP\UI\Declarative\HoverPhase $phase): void { if ($phase->location !== null) { $this->pointerMovedOverPage(); } })->id(\'page\')',
    ),
    'the window puts the controls over a page that is a PDF, and the page reports the pointer\'s moves',
);
// Open in Preview: the PDF is fetched as a download that is not listed, into a folder of its own, and is not opened unless it carries the quarantine mark.
$pdfOpening = new ReflectionProperty(BrowserState::class, 'pdfOpening');
$pdfOpening->setValue($m38, [$m38Pdf => ['url' => 'https://docs.example/manual.pdf', 'id' => null, 'chosen' => false]]);
$pdfDestination = new ReflectionMethod(BrowserState::class, 'pdfOpenDestination');
$pdfAsked = new \MyPHP\DownloadEvent('https://docs.example/manual.pdf#toolbar=0', 'manual', '');
same(
    null,
    $pdfDestination->invoke($m38, $m38Pdf, $pdfAsked),
    'before the engine has started the download, no destination is given for it',
);
$listed = count($m38->downloads->items);
$m38->downloadProgressed(
    $m38Pdf,
    new DownloadProgress(
        9101,
        DownloadStatus::AwaitingDestination,
        'https://docs.example/manual.pdf#toolbar=0',
        suggestedName: 'manual',
    ),
);
same(
    [$listed, 9101],
    [count($m38->downloads->items), $pdfOpening->getValue($m38)[$m38Pdf]['id']],
    'the download fetching the PDF for Open in Preview is not listed',
);
$pdfPath = $pdfDestination->invoke($m38, $m38Pdf, $pdfAsked);
check(
    is_string($pdfPath)
    && preg_match('~/AGCBrowserPDFs/[0-9a-f]{32}/manual\.pdf$~', $pdfPath) === 1
    && is_dir(dirname($pdfPath)),
    'it goes to a new folder under the temporary files, named as the engine suggests, with .pdf',
);
same(
    null,
    $pdfDestination->invoke($m38, $m38Pdf, $pdfAsked),
    'and another download of the same address, a Save PDF, is asked where to go as usual',
);
$m38->downloadProgressed(
    $m38Pdf,
    new DownloadProgress(
        9102,
        DownloadStatus::AwaitingDestination,
        'https://docs.example/manual.pdf',
        suggestedName: 'manual.pdf',
    ),
);
same($listed + 1, count($m38->downloads->items), 'which is listed');
$m38->downloadProgressed(
    $m38Pdf,
    new DownloadProgress(
        9101,
        DownloadStatus::Downloading,
        'https://docs.example/manual.pdf',
        $pdfPath,
        received: 10,
        total: 20,
    ),
);
same([$listed + 1, null], [count($m38->downloads->items), $m38->toast], 'its progress is not listed either');
$m38->downloadProgressed(
    $m38Pdf,
    new DownloadProgress(
        9101,
        DownloadStatus::Completed,
        'https://docs.example/manual.pdf',
        $pdfPath,
        received: 20,
        total: 20,
    ),
);
same(
    [[], 'The PDF could not be opened'],
    [$pdfOpening->getValue($m38), $m38->toast['text'] ?? null],
    'a fetched PDF without the system\'s quarantine mark is not opened, and the toast says so',
);
rmdir(dirname($pdfPath));
unset($pdfUI);
check($m38->audibleBackgroundTab()['id'] === $m38Music, 'audibleBackgroundTab returns playing background tab');
check(!$m38->unloadTab($m38Music), 'unloadTab protects audible tab from unloading');
$m38->touchTab($m38Music, 100.0);
same(
    0,
    $m38->autoArchiveStaleTabs(100.0 + (48 * 3600.0)),
    'autoArchiveStaleTabs protects audible tab from auto-archiving',
);
$m38UI = new Headless(Content::file(__DIR__ . '/../view.php', $m38)->view, 1120, 760);
$m38UI->frame(3);
check(
    $m38UI->byLabel('Return to Tab') !== null && $m38UI->byText('Focus Radio') !== null,
    'Media Controls bar renders in sidebar for audible background tab',
);
$m38->toggleTabMute($m38Music);
check($m38->tabs->items[$m38Music]['muted'] === true, 'toggleTabMute mutes target tab');
$m38->returnToMediaTab($m38Music);
$m38UI->frame(3);
same($m38Music, $m38->tabs->selection, 'returnToMediaTab switches to media tab');
check(
    $m38->audibleBackgroundTab() === null && $m38UI->byLabel('Return to Tab') === null,
    'Media Controls bar hides when media tab is active',
);
same('Print…', $appMenu->itemById('browser-print')?->label, 'Print menu item registered');
same('Mute / Unmute Tab', $appMenu->itemById('browser-mute-tab')?->label, 'Mute / Unmute Tab menu item registered');
unset($m38UI, $m38);

// M3.9: Air Traffic Control (Site Routing), Site Search keywords, and opt-in agc-browser:// launcher URLs.
same(
    'github.com',
    \AgcBrowser\BrowserRouting::normalizeDomain('https://www.GitHub.com/owner888'),
    'normalizeDomain strips scheme/www/path',
);
check(
    \AgcBrowser\BrowserRouting::isLikelyOAuth('https://accounts.example/oauth/authorize?client_id=1'),
    'isLikelyOAuth detects OAuth sign-in URLs',
);
check(
    !\AgcBrowser\BrowserRouting::isLikelyOAuth('https://github.com/owner888/myphp'),
    'isLikelyOAuth ignores normal pages',
);
// Nook's OAuthDetectorCheck: ordinary links are no sign-in popups, sign-ins are.
foreach ([
    'https://l.facebook.com/l.php?u=https%3A%2F%2Fwww.foxnews.com%2Fpolitics&h=AT0x',
    'https://www.facebook.com/groups/123',
    'https://github.com/nook-browser/Nook/pull/400',
    'https://www.reddit.com/r/macapps/comments/abc',
    'https://x.com/someone/status/1',
    'https://www.notion.so/Team-Notes-abc123',
    'https://www.figma.com/file/abc/Design',
    'https://www.linkedin.com/in/someone',
] as $link) {
    check(
        !\AgcBrowser\BrowserRouting::isLikelyOAuthPopup($link),
        "an ordinary link is no sign-in popup (Nook's OAuthDetectorCheck): $link",
    );
}
foreach ([
    'https://accounts.google.com/o/oauth2/v2/auth?client_id=1&redirect_uri=x&response_type=code',
    'https://www.facebook.com/v19.0/dialog/oauth?client_id=1&redirect_uri=https%3A%2F%2Fexample.com',
    'https://github.com/login/oauth/authorize?client_id=1',
    'https://slack.com/oauth/v2/authorize?client_id=1&scope=chat',
    'https://www.reddit.com/api/v1/authorize?client_id=1&response_type=code',
    'https://api.twitter.com/oauth/authenticate?oauth_token=abc',
    'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?client_id=1',
    'https://appleid.apple.com/auth/authorize?client_id=1',
] as $link) {
    check(
        \AgcBrowser\BrowserRouting::isLikelyOAuthPopup($link),
        "a sign-in is a sign-in popup (Nook's OAuthDetectorCheck): $link",
    );
}
$popupState = new BrowserState(BrowserProfiles::memory());
$popupTab = $modelTab($popupState, 'https://x.com/i/flow/login');
$popupWin = $popupState->windowOpenRequested(
    $popupTab,
    new \MyPHP\WindowOpenRequest('https://accounts.google.com/gsi/select?client_id=1', '', 520, 640, true),
);
same(
    [520, 640],
    [$popupWin?->width, $popupWin?->height],
    'X\'s Google sign-in popup opens in its own window at the size the page asked, its opener kept (Nook\'s createWebViewWith)',
);
same(
    null,
    $popupState->windowOpenRequested($popupTab, new \MyPHP\WindowOpenRequest('https://x.com/help', '', 0, 0, true)),
    'a popup that is no sign-in opens as a tab instead',
);
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/State/BrowserStateChromium.php'),
        '$view->page()->setWindowOpenHandler(',
    ),
    'every tab\'s page hands its popups to the browser',
);
// Arc's "Back to tab": a video out of picture in picture still playing shows its tab; the window's close (it pauses) does not.
$backState = new BrowserState(BrowserProfiles::memory());
$backVideo = $modelTab($backState, 'https://www.youtube.com/watch?v=abc');
$backOther = $modelTab($backState, 'https://docs.example/');
$backState->tabs->selection = $backOther;
$backState->selectionChanged();
$backPip = new ReflectionMethod(BrowserState::class, 'pictureInPictureChanged');
$backPip->invoke($backState, $backVideo, false, false);
same(
    $backOther,
    $backState->tabs->selection,
    'closing the picture in picture window (the video paused) leaves the tab shown as it is',
);
$backPip->invoke($backState, $backVideo, false, true);
same($backVideo, $backState->tabs->selection, '"Back to tab" (the video playing on) shows the video\'s tab, as Arc\'s');
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/State/BrowserStateChromium.php'),
        "\$view->page()->on('pictureInPictureChanged',",
    ),
    'every tab\'s page tells its picture in picture',
);
$rRules = [
    ['id' => 'r1', 'domain' => 'example.com', 'spaceId' => 'sp-a', 'enabled' => true],
    ['id' => 'r2', 'domain' => 'docs.example.com', 'spaceId' => 'sp-b', 'enabled' => true],
    ['id' => 'r3', 'domain' => 'off.example.com', 'spaceId' => 'sp-b', 'enabled' => false],
];
same(
    'sp-b',
    \AgcBrowser\BrowserRouting::matchSpace('https://api.docs.example.com/v1', $rRules, ['sp-a', 'sp-b']),
    'matchSpace prefers longest subdomain match',
);
same(
    'sp-a',
    \AgcBrowser\BrowserRouting::matchSpace('https://off.example.com/', $rRules, ['sp-a', 'sp-b']),
    'matchSpace skips disabled rule and falls back to parent domain',
);

$m39File = sys_get_temp_dir() . '/agc-m39-test-' . bin2hex(random_bytes(4)) . '.store';
$m39Profiles = BrowserProfiles::open($m39File);
$m39 = new BrowserState($m39Profiles);
$m39Sp1 = $m39->spaces->selection;
$m39Sp2 = $m39->spaces->create('Work', null);
$ruleId = $m39->addRoutingRule('github.com', $m39Sp2);
check(
    $ruleId !== null && count(BrowserProfiles::open($m39File)->routingRules()) === 1,
    'Air Traffic Control rule persists across reload',
);
check(
    !$m39->routeUrl('https://github.com/login/oauth/authorize?client_id=abc', true),
    'Air Traffic Control does not hijack page-initiated OAuth sign-ins',
);
check($m39->routeUrl('https://gist.github.com/abc', true), 'Air Traffic Control routes subdomain to target Space');
same($m39Sp2, $m39->spaces->selection, 'Air Traffic Control switches to target Space');
// Custom Site Search keyword resolution.
check($m39->addSiteSearch('bad', 'Bad', 'javascript:alert({q})') === null, 'Site Search rejects non-http(s) templates');
$ssId = $m39->addSiteSearch('gh', 'GitHub', 'https://github.com/search?q={q}');
check(
    $ssId !== null && count(BrowserProfiles::open($m39File)->siteSearches()) === 1,
    'Site Search entry persists across reload',
);
same(
    'https://github.com/search?q=myphp%20cef',
    NavigationInput::resolve('gh myphp cef', 'google', $m39->siteSearches()),
    'NavigationInput::resolve expands Site Search keyword',
);
// Opt-in agc-browser:// launcher URLs.
$m39App = new BrowserApplication($m39Profiles);
check(
    !$m39App->handleLauncherUrl('agc-browser://space?name=Work', $m39),
    'agc-browser:// links are blocked by default until enabled',
);
$m39->setAllowLauncherUrls(true);
same(true, BrowserProfiles::open($m39File)->allowLauncherUrls(), 'allowLauncherUrls persists across reload');
check(
    $m39App->handleLauncherUrl('agc-browser://space?name=Personal', $m39),
    'agc-browser://space switches Space by name when enabled',
);
same($m39Sp1, $m39->spaces->selection, 'launcher switched to Personal Space');
check(
    $m39App->handleLauncherUrl('agc-browser://open?url=https%3A%2F%2Fdocs.github.com%2Fen&reuse=1', $m39),
    'agc-browser://open respects Air Traffic Control routing',
);
same($m39Sp2, $m39->spaces->selection, 'launcher open routed github.com into Work Space');
check(
    !$m39App->handleLauncherUrl('agc-browser://open?url=javascript%3Aalert(1)', $m39),
    'launcher open rejects non-http(s) URLs',
);
// Settings UI mounts Links & Air Traffic Control and Site Search sections.
[$m39Set, $m39UI] = $settingsUI($m39, 'links');
$m39UI->frame(3);
$m39Links = $m39UI->byText('Links & Air Traffic Control') !== null;
$m39Set->select('general');
$m39UI->frame(3);
check(
    $m39Links && $m39UI->byText('Site Search') !== null,
    'Settings renders Links & Air Traffic Control (Links) and Site Search (General)',
);
unset($m39UI, $m39Set, $m39Links, $m39, $m39App, $m39Profiles);
@unlink($m39File);

// M3.10: Built-in Ad & Tracker Blocker, tracking param stripper, redirect skipper, allowlist, and native BlockedPageView.
check(
    \AgcBrowser\BrowserContentBlocker::shouldBlockNavigation('https://ad.doubleclick.net/track', true, []),
    'ad & tracker blocker blocks known tracker subdomain',
);
check(
    !\AgcBrowser\BrowserContentBlocker::shouldBlockNavigation(
        'https://ad.doubleclick.net/track',
        true,
        ['doubleclick.net'],
    ),
    'allowlist domain exempts matching subdomain',
);
check(
    !\AgcBrowser\BrowserContentBlocker::shouldBlockNavigation('https://ad.doubleclick.net/track', false, []),
    'disabled ad blocker allows all requests',
);
same(
    'https://example.com/post?id=42#top',
    \AgcBrowser\BrowserContentBlocker::stripTrackingParams(
        'https://example.com/post?utm_source=x&id=42&fbclid=abc#top',
    ),
    'stripTrackingParams removes utm/fbclid while preserving functional query and fragment',
);
same(
    'https://target.example/page',
    \AgcBrowser\BrowserContentBlocker::unwrapRedirect(
        'https://l.facebook.com/l.php?u=' . rawurlencode('https://target.example/page'),
    ),
    'unwrapRedirect skips Facebook redirect wrapper',
);
same(
    'https://l.facebook.com/l.php?u=javascript%3Aalert(1)',
    \AgcBrowser\BrowserContentBlocker::unwrapRedirect('https://l.facebook.com/l.php?u=javascript%3Aalert(1)'),
    'unwrapRedirect refuses non-http(s) target',
);

$m310File = sys_get_temp_dir() . '/agc-m310-test-' . bin2hex(random_bytes(4)) . '.store';
$m310Profiles = BrowserProfiles::open($m310File);
$m310 = new BrowserState($m310Profiles);
$m310Tab = $m310->tabs->add('https://news.example/', true, null, $m310->spaces->selection);
$m310->selectionChanged();
check($m310->isHostBlockingAds('news.example'), 'ad blocker is active for normal host by default');
$m310->setHostBlockingAds('news.example', false);
check(!$m310->isHostBlockingAds('news.example'), 'pausing ad blocker adds host to allowlist');
same(
    ['news.example'],
    BrowserProfiles::open($m310File)->adBlockerAllowlist(),
    'ad blocker allowlist persists across reload',
);
$m310->setHostBlockingAds('news.example', true);
check($m310->isHostBlockingAds('news.example'), 're-enabling ad blocker removes host from allowlist');
// Native BlockedPageView renders when tab has blockedUrl, and clears on continue/leave.
$m310->tabs->update($m310Tab, ['blockedUrl' => 'https://doubleclick.net/promo']);
$m310UI = new Headless(Content::file(__DIR__ . '/../view.php', $m310)->view, 1120, 760);
$m310UI->frame(3);
check(
    $m310UI->byText('AGC Browser blocked this page') !== null
    && $m310UI->byText('Continue to doubleclick.net') !== null,
    'BlockedPageView mounts native card with Continue and Go Back',
);
$m310->continueBlockedPage($m310Tab);
$m310UI->frame(3);
check(
    $m310->tabs->items[$m310Tab]['blockedUrl'] === null && $m310UI->byText('AGC Browser blocked this page') === null,
    'continueBlockedPage dismisses BlockedPageView and records session bypass',
);
[, $m310Set] = $settingsUI($m310, 'adBlocker');
$m310Set->frame(3);
check($m310Set->byText('Ad & Tracker Blocker') !== null, 'Settings renders Ad & Tracker Blocker section');
unset($m310UI, $m310Set, $m310, $m310Profiles);
@unlink($m310File);

// M3.11: Boosts (per-site CSS/font/scale) & Site Tweaks (YouTube/Reddit cleanup).
$bCss = \AgcBrowser\BrowserBoosts::compileCss(
    [[
        'id' => 'b1',
        'host' => 'docs.example',
        'name' => 'Reader',
        'enabled' => true,
        'fontFamily' => 'Georgia, serif',
        'fontScale' => 115,
        'customCss' => 'article { max-width: 720px; }',
    ]],
    'sub.docs.example',
);
check(
    str_contains($bCss, 'Georgia, serif')
    && str_contains($bCss, 'font-size: 115%')
    && str_contains($bCss, 'max-width: 720px'),
    'BrowserBoosts compiles font, scale and custom CSS for matching subdomain',
);
same(
    '',
    \AgcBrowser\BrowserBoosts::compileCss([[
        'id' => 'b1',
        'host' => 'docs.example',
        'name' => 'Reader',
        'enabled' => true,
        'fontFamily' => 'Georgia, serif',
        'fontScale' => 115,
        'customCss' => '',
    ]], 'other.example'),
    'Boost does not leak onto unrelated host',
);
$ytCss = \AgcBrowser\BrowserBoosts::compileCss([], 'www.youtube.com', [
    'youtubeHideShorts' => true,
    'redditHidePromoted' => true,
]);
check(
    str_contains($ytCss, 'ytd-reel-shelf-renderer') && !str_contains($ytCss, 'shreddit-ad-post'),
    'Site Tweaks apply only to matching host',
);

$m311File = sys_get_temp_dir() . '/agc-m311-test-' . bin2hex(random_bytes(4)) . '.store';
$m311Profiles = BrowserProfiles::open($m311File);
$m311 = new BrowserState($m311Profiles);
$m311Tab = $m311->tabs->add('https://docs.example/page', true, null, $m311->spaces->selection);
$m311->selectionChanged();
$m311->openBoostEditor();
$m311UI = new Headless(Content::file(__DIR__ . '/../view.php', $m311)->view, 1120, 760);
$m311UI->frame(3);
check(
    $m311->boostEditorVisible
    && $m311UI->byText('Save Boost') !== null
    && $m311UI->byText('Boost · docs.example') !== null,
    'Boost editor panel mounts for current host',
);
$m311->boostDraftFont = 'Georgia, serif';
$m311->boostDraftScale = 110;
$m311->boostDraftCss = 'body { line-height: 1.7; }';
$bId = $m311->saveBoostDraft();
check(
    $bId !== null && !$m311->boostEditorVisible && count(BrowserProfiles::open($m311File)->boosts()) === 1,
    'saveBoostDraft persists Boost across reload and closes editor',
);
$m311->setSiteTweak('youtubeHideShorts', true);
same(
    ['youtubeHideShorts' => true],
    BrowserProfiles::open($m311File)->siteTweaks(),
    'Site Tweaks persist across reload',
);
[, $m311Set] = $settingsUI($m311, 'tweaks');
$m311Set->frame(3);
check(
    $m311Set->byText('Site Tweaks, Boosts & Live Folders') !== null && $m311Set->byText('Hide YouTube Shorts') !== null,
    'Settings renders Site Tweaks, Boosts & Live Folders section',
);
$m311->deleteBoost($bId);
same(0, count(BrowserProfiles::open($m311File)->boosts()), 'deleteBoost removes saved Boost');
unset($m311UI, $m311Set, $m311, $m311Profiles);
@unlink($m311File);

// M5.2 & M5.3: AI Sidebar Assistant & local DevMCPServer.
check(
    \AgcBrowser\BrowserAIAssistant::validEndpoint('https://api.openai.com/v1/chat/completions'),
    'AI allows HTTPS endpoint',
);
check(
    \AgcBrowser\BrowserAIAssistant::validEndpoint('http://127.0.0.1:11434/v1/chat/completions'),
    'AI allows loopback Ollama endpoint',
);
check(
    !\AgcBrowser\BrowserAIAssistant::validEndpoint('http://evil.example/v1/chat'),
    'AI rejects non-loopback plain HTTP endpoint',
);
same(
    'Hello!',
    \AgcBrowser\BrowserAIAssistant::parseReply(json_encode(['choices' => [['message' => ['content' => 'Hello!']]]])),
    'AI parses OpenAI-compatible reply',
);

$m5File = sys_get_temp_dir() . '/agc-m5-test-' . bin2hex(random_bytes(4)) . '.store';
$m5Tok = sys_get_temp_dir() . '/agc-devmcp-token-' . bin2hex(random_bytes(4));
$m5Profiles = BrowserProfiles::open($m5File);
$m5 = new BrowserState($m5Profiles);
check(!$m5->aiAssistantEnabled && !$m5->devMcpEnabled, 'AI Assistant and DevMCPServer are disabled by default');
$m5->toggleAiSidebar();
check(!$m5->aiSidebarVisible, 'AI sidebar cannot open while disabled');
$m5->setAiAssistantEnabled(true);
$m5->setAiConfig('ollama', 'http://127.0.0.1:11434/v1/chat/completions', 'llama3.2');
same(
    ['ollama', 'llama3.2'],
    [BrowserProfiles::open($m5File)->aiProvider(), BrowserProfiles::open($m5File)->aiModel()],
    'AI config persists across reload',
);
$m5->toggleAiSidebar();
$m5->aiDraft = 'Summarize this page';
$m5->sendAiMessage('Here is a concise summary.');
$m5UI = new Headless(Content::file(__DIR__ . '/../view.php', $m5)->view, 1120, 760);
$m5UI->frame(3);
check(
    $m5->aiSidebarVisible
    && $m5UI->byText('AI Assistant') !== null
    && $m5UI->byText('Here is a concise summary.') !== null,
    'AI sidebar mounts chat bubbles when enabled',
);
$m5->clearAiChat();
same(0, count($m5->aiMessages), 'clearAiChat clears conversation');
same(
    'Toggle AI Assistant',
    $appMenu->itemById('browser-ai-toggle')?->label,
    'Toggle AI Assistant menu item registered',
);

// DevMCPServer protocol, 0600 bearer token auth, and tool execution (regular window only).
$m5App = new BrowserApplication($m5Profiles);
$refWins = new \ReflectionProperty($m5App, 'windows');
$refWins->setValue($m5App, [1 => $m5]);
$mcp = new \AgcBrowser\BrowserDevMcpServer($m5App, $m5Tok, 47899);
$tok = $mcp->loadOrCreateToken();
check(strlen($tok) === 64 && is_file($m5Tok), 'DevMCPServer creates 64-char bearer token file');
same(0600, fileperms($m5Tok) & 0777, 'DevMCPServer token file has strict 0600 permissions');
same(401, $mcp->handleHttpRequest('POST', '/mcp', [], '{}')['status'], 'DevMCPServer rejects unauthenticated request');
same(
    401,
    $mcp->handleHttpRequest('POST', '/mcp', ['Authorization' => 'Bearer wrong'], '{}')['status'],
    'DevMCPServer rejects wrong bearer token',
);
same(
    404,
    $mcp->handleHttpRequest('POST', '/unknown', ['Authorization' => "Bearer $tok"], '{}')['status'],
    'DevMCPServer rejects unknown path',
);
$authHdr = ['Authorization' => "Bearer $tok"];
$initResp = $mcp->handleHttpRequest('POST', '/mcp', $authHdr, json_encode([
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
]));
same(200, $initResp['status'], 'DevMCPServer initialize succeeds with valid bearer token');
same('agc-browser-devmcp', $initResp['body']['result']['serverInfo']['name'] ?? '', 'DevMCPServer returns serverInfo');
$badOpen = $mcp->handleHttpRequest('POST', '/mcp', $authHdr, json_encode([
    'jsonrpc' => '2.0',
    'id' => 2,
    'method' => 'tools/call',
    'params' => ['name' => 'open_tab', 'arguments' => ['url' => 'javascript:alert(1)']],
]));
check(isset($badOpen['body']['error']), 'DevMCPServer open_tab rejects unsafe non-http(s) URL');
$goodOpen = $mcp->handleHttpRequest('POST', '/mcp', $authHdr, json_encode([
    'jsonrpc' => '2.0',
    'id' => 3,
    'method' => 'tools/call',
    'params' => ['name' => 'open_tab', 'arguments' => ['url' => 'https://mcp.example/']],
]));
$openedPayload = json_decode($goodOpen['body']['result']['content'][0]['text'] ?? '{}', true);
check(
    isset($openedPayload['tabId']) && isset($m5->tabs->items[$openedPayload['tabId']]),
    'DevMCPServer open_tab creates regular tab',
);
$mcp->handleHttpRequest('POST', '/mcp', $authHdr, json_encode([
    'jsonrpc' => '2.0',
    'id' => 4,
    'method' => 'tools/call',
    'params' => ['name' => 'close_tab', 'arguments' => ['tabId' => $openedPayload['tabId']]],
]));
check(!isset($m5->tabs->items[$openedPayload['tabId']]), 'DevMCPServer close_tab closes target tab');
unset($m5UI, $mcp, $m5App, $m5, $m5Profiles);
@unlink($m5File);
@unlink($m5Tok);

// M3.10b: Full Ad-Blocker Filter List Subscriptions (ABP/uBO parser) + Cosmetic Element Hiding (##, domain##, #@#, ~negation).
$fl = new \AgcBrowser\BrowserFilterLists();
$fl->parseText(implode("\n", [
    '! Comment line',
    '||ads.tracker.example^',
    '||kept.example^',
    '@@||kept.example^',
    '0.0.0.0 hosts-ad.example',
    '##.global-ad-banner',
    'news.example##.sponsored-card',
    'news.example#@#.global-ad-banner',
    '~safe.example##.cookie-wall',
]));
$blockedList = $fl->blockedDomains();
check(
    in_array('ads.tracker.example', $blockedList, true) && in_array('hosts-ad.example', $blockedList, true),
    'filter parser extracts ABP ||domain^ and hosts-file domains',
);
check(!in_array('kept.example', $blockedList, true), '@@|| exception rule exempts network domain');
$newsCss = $fl->cosmeticCssForHost('sub.news.example');
check(
    str_contains($newsCss, '.sponsored-card')
    && !str_contains($newsCss, '.global-ad-banner')
    && str_contains($newsCss, '.cookie-wall'),
    'cosmetic compiler applies domain rules, honors #@# exception and includes non-excluded generic rules',
);
$safeCss = $fl->cosmeticCssForHost('safe.example');
check(
    str_contains($safeCss, '.global-ad-banner') && !str_contains($safeCss, '.cookie-wall'),
    'cosmetic compiler honors ~domain negation',
);

// M5.1: Browser Extensions (Manifest V3 validation, permission consent sheet, staging, private opt-in, uninstall).
$extSrc = sys_get_temp_dir() . '/agc-ext-src-' . bin2hex(random_bytes(4));
$extStage = sys_get_temp_dir() . '/agc-ext-stage-' . bin2hex(random_bytes(4));
$extStore = sys_get_temp_dir() . '/agc-ext-store-' . bin2hex(random_bytes(4)) . '.store';
mkdir($extSrc, 0700, true);
file_put_contents("$extSrc/manifest.json", json_encode([
    'manifest_version' => 3,
    'name' => 'Demo Shield',
    'version' => '1.2.0',
    'description' => 'Sample MV3 extension',
    'permissions' => ['storage', 'tabs'],
    'host_permissions' => ['https://*.example.com/*'],
]));
$extProfiles = BrowserProfiles::open($extStore);
$m51 = new BrowserState($extProfiles);
check(
    $m51->beginInstallExtension($extSrc) && $m51->pendingExtensionConsent !== null,
    'beginInstallExtension validates MV3 manifest and opens consent sheet',
);
$m51UI = new Headless(Content::file(__DIR__ . '/../view.php', $m51)->view, 1120, 760);
$m51UI->frame(3);
check(
    $m51UI->byText('Add "Demo Shield"?') !== null && $m51UI->byText('Install Extension') !== null,
    'Extension permission consent sheet renders name and Install button',
);
$extId = $m51->confirmInstallExtension($extStage, true);
check(
    $extId !== null
    && $m51->pendingExtensionConsent === null
    && count(BrowserProfiles::open($extStore)->extensions()) === 1,
    'confirmInstallExtension stages extension and persists metadata',
);
same(
    1,
    count(BrowserProfiles::open($extStore)->activeExtensionPaths()),
    'activeExtensionPaths returns shared enabled MV3 path for CEF --load-extension',
);
[$sharedExtension] = $extProfiles->extensions();
$extProfiles->setExtensions([array_replace($sharedExtension, ['shared' => false])]);
same([], $extProfiles->activeExtensionPaths(), 'profile-only extension never enters the process-wide flag');
$extProfiles->setExtensions([array_replace($sharedExtension, ['manifestVersion' => 2])]);
same([], $extProfiles->activeExtensionPaths(), 'legacy MV2 never enters the process-wide flag');
$extProfiles->setExtensions([$sharedExtension]);
// Product metadata excludes extensions from Private settings until explicitly opted in.
$m51Priv = new BrowserState($extProfiles, $privFixture);
same(0, count($m51Priv->extensionsForCurrentProfile()), 'extensions are disabled in Private windows by default');
$m51->setExtensionAllowInPrivate($extId, true);
same(
    1,
    count($m51Priv->extensionsForCurrentProfile()),
    'per-extension Private opt-in changes product metadata (not CEF activation)',
);
$m51->setExtensionEnabled($extId, false);
same(
    0,
    count(BrowserProfiles::open($extStore)->activeExtensionPaths()),
    'disabling extension removes it from activeExtensionPaths',
);
$m51->uninstallExtension($extId);
same(
    0,
    count(BrowserProfiles::open($extStore)->extensions()),
    'uninstallExtension removes metadata and staged directory',
);
file_put_contents("$extSrc/manifest.json", '{"manifest_version":2,"name":"MV2 fixture","version":"1.0"}');
check(
    !$m51->beginInstallExtension($extSrc)
    && $m51->pendingExtensionConsent === null
    && $m51->error === 'This version of AGC Browser cannot run Manifest V2 extensions.',
    'unsupported MV2 cannot be staged and reports an actionable error',
);
\AgcBrowser\BrowserExtensions::removeDirectory($extSrc);
\AgcBrowser\BrowserExtensions::removeDirectory($extStage);
unset($m51UI, $m51, $m51Priv, $extProfiles);
@unlink($extStore);
gc_collect_cycles();

// M3.13: Custom Keyboard Shortcuts, Floating/Docked PiP, Link Preview Card & Page Screenshot Capture.
same(
    'CmdOrCtrl+Shift+K',
    \AgcBrowser\BrowserShortcuts::normalize('cmd + shift + k'),
    'BrowserShortcuts normalizes modifier+key',
);
same(null, \AgcBrowser\BrowserShortcuts::normalize('k'), 'BrowserShortcuts rejects bare single-key shortcut');
same(
    'new_tab',
    \AgcBrowser\BrowserShortcuts::conflict('close_tab', 'CmdOrCtrl+T', []),
    'BrowserShortcuts detects conflict with existing action',
);
$lpParsed = \AgcBrowser\BrowserLinkPreview::parseHtml(
    'https://docs.example/intro',
    '<html><head><title>Intro Guide</title><meta property="og:description" content="Fast overview of AGC."></head></html>',
);
same(
    ['Intro Guide', 'Fast overview of AGC.'],
    [$lpParsed['title'], $lpParsed['summary']],
    'BrowserLinkPreview parses title and og:description',
);

$m313File = sys_get_temp_dir() . '/agc-m313-test-' . bin2hex(random_bytes(4)) . '.store';
$m313Profiles = BrowserProfiles::open($m313File);
$m313 = new BrowserState($m313Profiles);
$m313->startEditShortcut('toggle_pip');
$m313->shortcutDraft = 'CmdOrCtrl+T';
check(
    !$m313->saveShortcutDraft() && str_contains($m313->shortcutError, 'Conflicts'),
    'rebind refuses conflicting accelerator',
);
$m313->shortcutDraft = 'CmdOrCtrl+Alt+V';
check(
    $m313->saveShortcutDraft() && BrowserProfiles::open($m313File)->shortcutFor('toggle_pip') === 'CmdOrCtrl+Alt+V',
    'custom shortcut persists across reload',
);
$m313App = new BrowserApplication(BrowserProfiles::open($m313File));
same(
    'CmdOrCtrl+Alt+V',
    $m313App->menu()->itemById('browser-pip')?->accelerator,
    'BrowserApplication menu applies custom rebound accelerator',
);
same(
    'Capture Page Screenshot…',
    $m313App->menu()->itemById('browser-capture-page')?->label,
    'Capture Page Screenshot menu item registered',
);
same(
    'Collapse All Folders',
    $m313App->menu()->itemById('browser-collapse-folders')?->label,
    'Collapse All Folders menu item registered',
);
same(
    'Expand All Folders',
    $m313App->menu()->itemById('browser-expand-folders')?->label,
    'Expand All Folders menu item registered',
);
same('Extensions', $m313App->menu()->itemById('browser-extensions')?->label, 'top-level Extensions menu registered');
same(
    'Install Unpacked Extension…',
    $m313App->menu()->itemById('browser-ext-install')?->label,
    'Install Unpacked Extension menu item registered',
);
same('Appearance', $m313App->menu()->itemById('browser-appearance')?->label, 'top-level Appearance menu registered');
same(
    'Edit Space Theme…',
    $m313App->menu()->itemById('browser-appearance-theme')?->label,
    'Edit Space Theme menu item registered',
);
same(
    'Boost This Site…',
    $m313App->menu()->itemById('browser-appearance-boost')?->label,
    'Boost This Site menu item registered',
);
same(
    'Clear Tab Archive',
    $m313App->menu()->itemById('clear-tab-archive')?->label,
    'Clear Tab Archive menu item registered',
);
same(
    'Clear Download History',
    $m313App->menu()->itemById('clear-download-history')?->label,
    'Clear Download History menu item registered',
);
$m313->resetAllShortcuts();
same(
    'CmdOrCtrl+Shift+V',
    BrowserProfiles::open($m313File)->shortcutFor('toggle_pip'),
    'resetAllShortcuts restores default accelerator',
);

// Link Preview Card.
$m313UI = new Headless(Content::file(__DIR__ . '/../view.php', $m313)->view, 1120, 760);
$m313->showLinkPreview('https://preview.example/doc', 'Preview Doc', 'Short summary line');
$m313UI->frame(3);
check(
    $m313UI->byText('Preview Doc') !== null && $m313UI->byText('Open in Peek') !== null,
    'Link Preview card renders title, summary and Open in Peek',
);
$m313->openLinkPreviewInPeek();
check(
    $m313->linkPreview === null && $m313->peek !== null && $m313->peek['url'] === 'https://preview.example/doc',
    'openLinkPreviewInPeek transitions preview into Peek overlay',
);
$m313->dismissPeek();
// Organize Tabs (dedup + domain folder grouping), Translate Page / Show Original, Privacy Cleanup sheet & menus.
$org1 = $m313->tabs->add('https://github.com/owner888/myphp', true, null, $m313->spaces->selection);
$org2 = $m313->tabs->add('https://github.com/owner888/myphp/', false, null, $m313->spaces->selection); // duplicate
$org3 = $m313->tabs->add('https://github.com/owner888/agc-browser', false, null, $m313->spaces->selection); // same domain
$m313->selectionChanged();
$orgRes = $m313->organizeCurrentSpaceTabs();
same(
    ['deduped' => 1, 'grouped' => 2, 'folders' => 1],
    $orgRes,
    'organizeCurrentSpaceTabs removes duplicate URL and groups same-domain tabs into a folder',
);
// Translate Page & Show Original round-trip.
$m313->toggleTranslatePage('zh-CN');
check(
    $m313->isCurrentTabTranslated() && str_contains($m313->tabs->displayAddress(), 'translate.google.com'),
    'toggleTranslatePage switches to translation URL',
);
$m313->toggleTranslatePage();
check(
    !$m313->isCurrentTabTranslated() && $m313->tabs->displayAddress() === 'https://github.com/owner888/myphp',
    'toggleTranslatePage restores original URL',
);
// Privacy Cleanup sheet mounts and clears selected stores while keeping Spaces/Pinned.
$m313->history->recordVisit(null, 'https://cleanme.example/', 'Clean Me');
$m313->openPrivacyCleanup();
$m313UI->frame(3);
check(
    $m313->privacyCleanupVisible
    && $m313UI->byText('Privacy Cleanup') !== null
    && $m313UI->byText('Clean Selected') !== null,
    'Privacy Cleanup sheet mounts with granular toggles',
);
$cleaned = $m313->runPrivacyCleanup();
check(
    in_array('history', $cleaned, true) && $m313->history->search(null) === [] && !$m313->privacyCleanupVisible,
    'runPrivacyCleanup clears history and closes sheet',
);
$m313Menu = $m313App->menu();
same('Organize Tabs…', $m313Menu->itemById('browser-organize-tabs')?->label, 'Organize Tabs menu item registered');
same(
    'Undo Last Organize',
    $m313Menu->itemById('browser-undo-organize')?->label,
    'Undo Last Organize menu item registered',
);
same(
    'Reload Without Ad Blocker',
    $m313Menu->itemById('browser-reload-no-blocker')?->label,
    'Reload Without Ad Blocker menu item registered',
);
same(
    'Translate Page / Show Original',
    $m313Menu->itemById('browser-translate-page')?->label,
    'Translate Page menu item registered',
);
same('Clear Cookies', $m313Menu->itemById('clear-cookies-menu')?->label, 'Clear Cookies submenu registered');
same('Privacy Cleanup…', $m313Menu->itemById('privacy-cleanup')?->label, 'Privacy Cleanup menu item registered');
same(
    'Make AGC Browser Default Browser',
    $m313Menu->itemById('browser-default-browser')?->label,
    'Make Default Browser menu item registered',
);

// M3.14: Time-Range Privacy Cleanup, Site Cookie Inspector, Organize Preview + Undo, & Boost Zap / JSON Import-Export.
$m314 = new BrowserState(BrowserProfiles::memory());
$m314Sp = $m314->spaces->selection;
$now = 1_800_000_000;
$m314->history->recordVisit(null, 'https://old.example/', 'Old Visit', ($now - (48 * 3600)) * 1000);
$m314->history->recordVisit(null, 'https://recent.example/', 'Recent Visit', ($now - 1800) * 1000);
$m314->cleanupRange = '1h';
$m314->cleanupHistory = true;
$m314->cleanupArchive = false;
$m314->cleanupDownloads = false;
$m314->cleanupFavicons = false;
$m314->cleanupCookies = false;
$m314->runPrivacyCleanup($now);
$leftHist = $m314->history->search(null);
same(1, count($leftHist), '1h time-range cleanup deletes only recent history and preserves older entries');
same('Old Visit', $leftHist[0]->title, 'older history entry survives 1h cleanup');

// Organize Preview + Apply + One-Click Undo.
$o1 = $m314->tabs->add('https://docs.example/a', true, null, $m314Sp);
$o2 = $m314->tabs->add('https://docs.example/a/', false, null, $m314Sp);
$o3 = $m314->tabs->add('https://docs.example/b', false, null, $m314Sp);
$m314->selectionChanged();
$prev = $m314->previewOrganizeTabs();
check(
    $prev !== null && count($prev['duplicates']) === 1 && count($prev['groups']) === 1,
    'previewOrganizeTabs computes dry-run plan without mutating tabs',
);
$m314UI = new Headless(Content::file(__DIR__ . '/../view.php', $m314)->view, 1120, 760);
$m314UI->frame(3);
check(
    $m314UI->byText('Organize Tabs Preview') !== null && $m314UI->byText('Apply Organization') !== null,
    'Organize Preview sheet mounts before applying',
);
$m314->applyOrganizePreview();
check(
    $m314->lastOrganizeUndo !== null && count($m314->saved->foldersInSpace($m314Sp)) === 1,
    'applyOrganizePreview executes plan and records undo snapshot',
);
check(
    $m314->undoLastOrganize() && count($m314->saved->foldersInSpace($m314Sp)) === 0,
    'undoLastOrganize reverts grouped folders and restores deduplicated tabs',
);

// Site Cookie Inspector panel + Boost Zap selectors & JSON export/import.
$m314->openCookieInspector();
$m314UI->frame(3);
check(
    $m314->cookieInspectorVisible && $m314UI->byText('Clear All') !== null,
    'Cookie Inspector mounts for current host',
);
$m314->inspectedCookies = [[
    'name' => '_session',
    'domain' => 'docs.example',
    'path' => '/',
    'secure' => true,
    'httponly' => true,
]];
$m314UI->frame(3);
check($m314UI->byText('_session') !== null, 'Cookie Inspector renders live visited cookie rows');
$m314->deleteNamedSiteCookie('_session');
same(0, count($m314->inspectedCookies), 'deleteNamedSiteCookie removes cookie from live list');
$m314->closeCookieInspector();

// Per-Space Light/Dark/System Appearance persistence (M2.2c3), SSE chunk parsing, and .zip extension inspectSource.
same(
    true,
    new \AgcBrowser\BrowserTheme(appearance: 'dark')->effectiveDark(false),
    'dark Space appearance overrides light system',
);
same(
    false,
    new \AgcBrowser\BrowserTheme(appearance: 'light')->effectiveDark(true),
    'light Space appearance overrides dark system',
);
same(
    true,
    new \AgcBrowser\BrowserTheme(appearance: 'system')->effectiveDark(true),
    'system Space appearance follows system',
);
$m314->openThemeEditor();
$m314->setThemeAppearance('dark');
same('dark', $m314->activeTheme()?->appearance, 'setThemeAppearance persists per-Space appearance');
$m314->closeThemeEditor();
same(
    'Hello',
    \AgcBrowser\BrowserAIAssistant::parseSseLine('data: {"choices":[{"delta":{"content":"Hello"}}]}'),
    'AI SSE parser extracts incremental delta',
);
same(null, \AgcBrowser\BrowserAIAssistant::parseSseLine('data: [DONE]'), 'AI SSE parser ignores [DONE] sentinel');
if (class_exists(\ZipArchive::class)) {
    $zipPath = sys_get_temp_dir() . '/agc-ext-zip-' . bin2hex(random_bytes(4)) . '.zip';
    $z = new \ZipArchive();
    $z->open($zipPath, \ZipArchive::CREATE);
    $z->addFromString('manifest.json', json_encode([
        'manifest_version' => 3,
        'name' => 'Zipped Ext',
        'version' => '2.0.0',
        'permissions' => ['storage'],
    ]));
    $z->close();
    $zMeta = \AgcBrowser\BrowserExtensions::inspectSource($zipPath);
    same(
        ['Zipped Ext', '2.0.0'],
        [$zMeta['name'], $zMeta['version']],
        'BrowserExtensions::inspectSource unpacks and validates .zip extension',
    );
    \AgcBrowser\BrowserExtensions::removeDirectory($zMeta['sourcePath']);
    @unlink($zipPath);
}

// CRX3 unpacking, Extension Toolbar Popup, MCP Client & Look It Up multi-page research.
if (class_exists(\ZipArchive::class)) {
    $crxZip = sys_get_temp_dir() . '/agc-crx-inner-' . bin2hex(random_bytes(4)) . '.zip';
    $crxPath = sys_get_temp_dir() . '/agc-ext-pkg-' . bin2hex(random_bytes(4)) . '.crx';
    $cz = new \ZipArchive();
    $cz->open($crxZip, \ZipArchive::CREATE);
    $cz->addFromString('manifest.json', json_encode([
        'manifest_version' => 3,
        'name' => 'CRX Pop',
        'version' => '3.1.0',
        'action' => ['default_popup' => 'popup.html'],
    ]));
    $cz->addFromString('popup.html', '<html><body><h1>CRX Popup Body</h1></body></html>');
    $cz->close();
    $hdr = 'dummy-crx3-proto';
    file_put_contents($crxPath, 'Cr24' . pack('VV', 3, strlen($hdr)) . $hdr . file_get_contents($crxZip));
    $crxMeta = \AgcBrowser\BrowserExtensions::inspectSource($crxPath);
    same(
        ['CRX Pop', 'popup.html'],
        [$crxMeta['name'], $crxMeta['popup']],
        'CRX3 package unpacks manifest and default_popup',
    );
    $crxStore = sys_get_temp_dir() . '/agc-crx-store-' . bin2hex(random_bytes(4)) . '.store';
    $crxStage = sys_get_temp_dir() . '/agc-crx-stage-' . bin2hex(random_bytes(4));
    $crxState = new BrowserState(BrowserProfiles::open($crxStore));
    check($crxState->beginInstallExtension($crxPath), 'beginInstallExtension accepts .crx file directly');
    $crxId = $crxState->confirmInstallExtension($crxStage, true);
    check($crxId !== null && $crxState->openExtensionPopup($crxId), 'openExtensionPopup loads extension popup HTML');
    $crxUI = new Headless(Content::file(__DIR__ . '/../view.php', $crxState)->view, 1120, 760);
    $crxUI->frame(3);
    check(
        $crxUI->byLabel('Close Extension Popup') !== null && $crxUI->byText('CRX Pop') !== null,
        'Extension toolbar popup panel mounts with title and close button',
    );
    $crxState->closeExtensionPopup();
    \AgcBrowser\BrowserExtensions::removeDirectory($crxMeta['sourcePath']);
    \AgcBrowser\BrowserExtensions::removeDirectory($crxStage);
    @unlink($crxZip);
    @unlink($crxPath);
    unset($crxUI, $crxState);
    @unlink($crxStore);
}

// MCP Client response parser + external MCP server persistence.
same(
    ['tools' => [['name' => 'ping']]],
    \AgcBrowser\BrowserMcpClient::parseResponse(json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'result' => ['tools' => [['name' => 'ping']]],
    ])),
    'BrowserMcpClient parses JSON-RPC result',
);
check(
    $m314->addMcpServer('Bad', 'http://evil.example/mcp') === null,
    'MCP server config rejects non-loopback plain HTTP',
);
$mcpSrvId = $m314->addMcpServer('Local Nook', 'http://127.0.0.1:47823/mcp');
check($mcpSrvId !== null && count($m314->mcpServers()) === 1, 'addMcpServer stores loopback MCP server');
$m314->deleteMcpServer($mcpSrvId);
same(0, count($m314->mcpServers()), 'deleteMcpServer removes configured MCP server');

// Look It Up HTML parser & digest panel.
$ddgHtml = '<a class="result__a" href="https://php.net/releases/8.5">PHP 8.5 Release</a><a class="result__snippet">New pipe operator and URI extension.</a>';
$ddgParsed = \AgcBrowser\BrowserLookItUp::parseDuckDuckGoHtml($ddgHtml, 4);
same(1, count($ddgParsed), 'BrowserLookItUp parses DuckDuckGo result links');
same('PHP 8.5 Release', $ddgParsed[0]['title'], 'BrowserLookItUp extracts title and snippet');
$m314->runLookItUp('PHP 8.5', $ddgParsed);
$m314UI->frame(3);
check(
    $m314->lookupResult !== null
    && $m314UI->byText('Look It Up · PHP 8.5') !== null
    && $m314UI->byText('PHP 8.5 Release') !== null,
    'Look It Up panel renders synthesized digest and clickable sources',
);
$m314->dismissLookItUp();

// M6.1: Tidy Tab Titles, Tidy Downloads, Auto-PiP, Media Mini-Player controls, and Ask on Page (Cmd+F AI).
same(
    'Architecture Review',
    \AgcBrowser\BrowserTidy::tidyTitle('(4) Architecture Review | Notion'),
    'BrowserTidy strips unread counter and site suffix',
);
same(
    'Q4-Budget-Report.pdf',
    \AgcBrowser\BrowserTidy::tidyDownloadFilename('387494876.pdf', 'Q4 Budget Report | Notion', 'https://notion.so/q4'),
    'BrowserTidy renames cryptic numeric PDF from page title',
);
same(
    'myphp-1.213.0-arm64.dmg',
    \AgcBrowser\BrowserTidy::tidyDownloadFilename('myphp-1.213.0-arm64.dmg', 'Releases · GitHub'),
    'BrowserTidy preserves already-meaningful filenames',
);
check(
    !\AgcBrowser\BrowserTidy::allowsAutoPiP('https://www.youtube.com/shorts/abc'),
    'Auto-PiP skips YouTube Shorts feed',
);
same(
    'gray',
    \AgcBrowser\BrowserTidy::unreadBadge('https://x.com/home', '(3) Home / X'),
    'X with unread notifications gets Arc\'s gray dot',
);
same(null, \AgcBrowser\BrowserTidy::unreadBadge('https://x.com/home', 'Home / X'), 'X with none gets no dot');
same(
    'red',
    \AgcBrowser\BrowserTidy::unreadBadge('https://web.whatsapp.com/', '(12) WhatsApp'),
    'WhatsApp unread gets Arc\'s red dot',
);
same(
    'red',
    \AgcBrowser\BrowserTidy::unreadBadge(
        'https://mail.google.com/mail/u/0/#inbox',
        'Inbox (1,204) - me@example.com - Gmail',
    ),
    'Gmail counts after the mailbox name',
);
same(
    null,
    \AgcBrowser\BrowserTidy::unreadBadge('https://mail.google.com/mail/u/0/#inbox', 'Inbox - me@example.com - Gmail'),
    'Gmail with none gets no dot',
);
same(
    null,
    \AgcBrowser\BrowserTidy::unreadBadge('https://www.notion.so/x', '(4) Architecture Review | Notion'),
    'a site Arc does not badge gets no dot, whatever its title',
);
$unreadState = new BrowserState(BrowserProfiles::memory());
$unreadTab = $modelTab($unreadState, 'https://x.com/home');
$unreadState->tabs->titleChanged($unreadTab, 'Home / X');
$unreadState->pinTab($unreadTab, \AgcBrowser\BrowserSavedItems::FAVORITE);
$unreadFav = $unreadState->tabs->items[$unreadTab]['savedId'];
same(null, $unreadState->savedUnreadBadge($unreadFav), 'a favorite whose page has nothing unread has no dot');
$unreadState->tabs->titleChanged($unreadTab, '(2) Home / X');
same('gray', $unreadState->savedUnreadBadge($unreadFav), 'the favorite\'s dot follows its open page\'s title');
$unreadUI = new Headless(Content::file(__DIR__ . '/../view.php', $unreadState)->view, 1120, 760);
$unreadUI->frame(3);
check($unreadUI->byLabel('(2) Home / X') !== null, 'the favorite tile with its unread dot renders');

// The sidebar's bottom bar as Nook's SidebarBottomBar: one Library button (archivebox) with Arc's hint, New Space, no Downloads button.
check(
    $unreadUI->byLabel('Library') !== null && $unreadUI->byLabel('Actions') !== null,
    'the bottom bar has the Library button and the + menu',
);
// The + is Arc's create menu: a popover above it, the + an × while it is open, each row's shortcut beside it.
[$ax, $ay] = $unreadUI->middle($unreadUI->byLabel('Actions'));
$unreadUI->click($ax, $ay);
$unreadUI->frame(3);
$createRows = array_map(fn(string $t) => $unreadUI->byLabel($t), [
    'New Space',
    'New Folder',
    'New Easel',
    'New Boost',
    'New Split',
    'New Tab',
]);
check(
    $unreadState->createMenuVisible && !in_array(null, $createRows, true),
    'the + opens Arc\'s create menu: New Space, New Folder, New Easel, New Boost, New Split, New Tab',
);
$createYs = array_map(fn($n) => $unreadUI->rect($n)[1], array_slice($createRows, 0, 5)); // New Tab's label is the sidebar's row's too
$sortedYs = $createYs;
sort($sortedYs);
same($sortedYs, $createYs, 'its rows in Arc\'s order');
check(
    $unreadUI->byText(\MyPHP\UI\DrawnMenu::shortcutText(str_replace(
        'CmdOrCtrl',
        PHP_OS_FAMILY === 'Darwin' ? 'Super' : 'Ctrl',
        $unreadState->shortcutFor('new_tab'),
    ))) !== null,
    'a row shows the shortcut that does the same, as Arc\'s',
);
$unreadUI->click($ax, $ay);
$unreadUI->frame(3);
check(!$unreadState->createMenuVisible, 'the × closes it');
same(
    ['Ctrl+Shift+=', 'Ctrl+Shift+E'],
    [
        \AgcBrowser\BrowserShortcuts::ACTIONS['split_add']['default'],
        \AgcBrowser\BrowserShortcuts::ACTIONS['new_easel']['default'],
    ],
    'New Split and New Easel have Arc\'s shortcuts',
);
check($unreadUI->byText('View Library') === null, 'the Library hint is hidden until the pointer is on the button');
$unreadState->libraryHover = 'sidebar-library';
$unreadUI->frame(3);
check($unreadUI->byText('View Library') !== null, 'the pointer on the Library button shows Arc\'s View Library hint');
$unreadState->libraryHover = '';
$unreadUI->frame(3);
$ringStore = new \AgcBrowser\DownloadStore();
same(
    null,
    \AgcBrowser\BrowserSidebarLibraryButton::downloadProgress($ringStore),
    'no download ring with nothing downloading',
);
$ringStore->items = [
    1 => [
        'id' => 1,
        'tab' => 't',
        'profile' => '',
        'name' => 'a',
        'path' => '',
        'url' => '',
        'started' => 10,
        'status' => \MyPHP\DownloadStatus::Downloading,
        'received' => 10,
        'total' => 100,
        'reason' => 0,
        'quarantined' => false,
    ],
    2 => [
        'id' => 2,
        'tab' => 't',
        'profile' => '',
        'name' => 'b',
        'path' => '',
        'url' => '',
        'started' => 20,
        'status' => \MyPHP\DownloadStatus::Downloading,
        'received' => 30,
        'total' => 40,
        'reason' => 0,
        'quarantined' => false,
    ],
];
same(
    0.75,
    \AgcBrowser\BrowserSidebarLibraryButton::downloadProgress($ringStore),
    'the ring shows the newest active download, as Nook\'s DownloadIndicator',
);

// Arc's Favorite menu, item for item (Change Icon… left for later; Share a submenu of macOS's services on a Mac); Close Tab only while it has a tab.
$favTile = $unreadUI->byLabel('(2) Home / X');
[$fx, $fy] = $unreadUI->middle($favTile);
$unreadUI->rightClick($fx, $fy);
$unreadUI->frame(2);
same(
    [
        'Copy Link',
        'Share',
        '-',
        'Rename…',
        'Mute',
        'Customize Page…',
        'Edit Pinned Page',
        '-',
        'Add Split View',
        'Duplicate',
        'Move to',
        '-',
        'Close Tab',
        'Remove Favorite',
    ],
    $unreadUI->menuLabels(),
    'a Favorite\'s menu is Arc\'s, and has no Unload',
);
$muteItem =
    array_values(array_filter($unreadUI->menu['items'] ?? [], fn(\MyPHP\MenuItem $it) => $it->label === 'Mute'))[0]
    ?? null;
check($muteItem !== null && $muteItem->disabled, 'Mute is greyed out for a page making no sound, as Arc\'s');
$unreadUI->closeMenu();
// Arc 1.178.1's Pinned Tab menu: no Unload and no Close Tab; Customize Page… only while loaded; Add/Open in Split View follows selection; Edit Pinned Page ▸ [Replace, Edit…]; Move to ▸ [Spaces + New Space…]; Remove Pin.
$pinnedMenuId = $unreadState->saved->create(
    $unreadState->spaces->selection,
    \AgcBrowser\BrowserSavedItems::PINNED,
    'https://pinned-arc.example/',
    'Pinned Arc',
);
$unreadUI->frame(3);
$pinRow = $unreadUI->byText('Pinned Arc');
[$px, $py] = $unreadUI->middle($pinRow);
$unreadUI->rightClick($px, $py);
$unreadUI->frame(2);
same(
    [
        'Copy Link',
        'Share',
        '-',
        'Rename…',
        'Mute',
        'Edit Pinned Page',
        '-',
        'Open in Split View',
        'Duplicate',
        'Move to',
        '-',
        'Remove Pin',
    ],
    $unreadUI->menuLabels(),
    'an unloaded Pinned tab\'s menu matches Arc 1.178.1 (no Customize Page…, no Unload, no Close Tab)',
);
$editSub = array_values(array_filter(
    $unreadUI->menu['items'] ?? [],
    fn(\MyPHP\MenuItem $it) => $it->label === 'Edit Pinned Page',
))[0]?->submenu ?? [];
same(
    ['Replace Pinned URL with Current', 'Edit…'],
    array_map(fn(\MyPHP\MenuItem $it) => $it->label, $editSub),
    'Edit Pinned Page submenu matches Arc\'s order and labels',
);
$moveSub = array_values(array_filter(
    $unreadUI->menu['items'] ?? [],
    fn(\MyPHP\MenuItem $it) => $it->label === 'Move to',
))[0]?->submenu ?? [];
same(
    ['Personal', '-', 'New Space…'],
    array_map(fn(\MyPHP\MenuItem $it) => $it->type === \MyPHP\MenuItem::SEPARATOR ? '-' : $it->label, $moveSub),
    'Move to submenu lists Spaces and New Space…, as Arc\'s',
);
check(($moveSub[0] ?? null)?->disabled === true, 'Move to disables the Pinned tab\'s current Space');
$unreadUI->closeMenu();
$pinnedLive = $unreadState->tabs->add(
    'https://pinned-arc.example/',
    false,
    null,
    $unreadState->spaces->selection,
    $pinnedMenuId,
);
$unreadState->tabs->update($pinnedLive, ['showWeb' => true]);
$unreadUI->frame(3);
$unreadUI->rightClick($px, $py);
$unreadUI->frame(2);
same(
    [
        'Copy Link',
        'Share',
        '-',
        'Rename…',
        'Mute',
        'Customize Page…',
        'Edit Pinned Page',
        '-',
        'Open in Split View',
        'Duplicate',
        'Move to',
        '-',
        'Remove Pin',
    ],
    $unreadUI->menuLabels(),
    'a loaded inactive Pinned tab shows Customize Page… and Open in Split View, still no Unload/Close Tab',
);
$unreadUI->closeMenu();
$unreadState->tabs->selection = $pinnedLive;
$unreadState->selectionChanged();
$unreadUI->frame(3);
$unreadUI->rightClick($px, $py);
$unreadUI->frame(2);
same(
    [
        'Copy Link',
        'Share',
        '-',
        'Rename…',
        'Mute',
        'Customize Page…',
        'Edit Pinned Page',
        '-',
        'Add Split View',
        'Duplicate',
        'Move to',
        '-',
        'Remove Pin',
    ],
    $unreadUI->menuLabels(),
    'the active Pinned tab switches Open in Split View to Add Split View, matching Arc',
);
$unreadUI->closeMenu();
$unreadState->tabs->selection = $unreadTab;
$unreadState->selectionChanged();
$unreadState->tabs->update($unreadTab, ['url' => 'https://x.com/notifications']);
$unreadState->replaceSavedURLWithCurrent($unreadFav);
same(
    'https://x.com/notifications',
    $unreadState->saved->get($unreadFav)->url,
    'Replace Pinned URL with Current makes the page the tab shows the one it opens first',
);
$badURL = false;
try {
    $unreadState->saved->setUrl($unreadFav, 'ftp://x.com/');
} catch (\Throwable) {
    $badURL = true;
}
check(
    $badURL && $unreadState->saved->get($unreadFav)->url === 'https://x.com/notifications',
    'Edit Pinned URL takes only an HTTP(S) address',
);
// Duplicate is a copy of the Favorite's tab shown, as a drop on a split side makes one (a model state has no window to open it in).
$dupSrc = (string) file_get_contents(__DIR__ . '/../src/State/BrowserStateDragDrop.php');
check(
    str_contains($dupSrc, '$copy = $this->closed ? null : $this->favoriteCopy($id);')
    && str_contains($dupSrc, "\$this->tabs->selection = \$copy;\n        \$this->selectionChanged();"),
    'Duplicate opens a copy of the Favorite\'s tab and shows it, the Favorite staying as it is',
);
check(
    \AgcBrowser\BrowserTidy::allowsAutoPiP('https://www.youtube.com/watch?v=abc'),
    'Auto-PiP allows normal YouTube videos',
);

$m61 = new BrowserState(BrowserProfiles::memory());
$m61Sp = $m61->spaces->selection;
$m61Vid = $m61->tabs->add('https://www.youtube.com/watch?v=xyz', true, null, $m61Sp);
$m61->tabs->titleChanged($m61Vid, '(2) Deep Dive Into CEF - YouTube');
$m61->selectionChanged();
check(
    $m61->tidyTabTitle($m61Vid) && $m61->tabLabel($m61->tabs->items[$m61Vid]) === 'Deep Dive Into CEF',
    'tidyTabTitle cleans verbose tab title in-place',
);
$m61->setTidyDownloads(true);
same(
    'Deep-Dive-Into-CEF.pdf',
    $m61->suggestedDownloadName('download.pdf', $m61Vid),
    'suggestedDownloadName applies Tidy Downloads when enabled',
);
$m61->setAutoPiP(true);
$m61->setTabAudible($m61Vid, true);
$m61Other = $m61->tabs->add('https://docs.example/', true, null, $m61Sp);
$m61->selectionChanged();
$m61UI = new Headless(Content::file(__DIR__ . '/../view.php', $m61)->view, 1120, 760);
$m61UI->frame(3);
check(
    $m61UI->byLabel('Play / Pause') !== null
    && $m61UI->byLabel('Next Track') !== null
    && $m61UI->byLabel('Previous Track') !== null,
    'Media Mini-Player renders Play/Pause and Previous/Next track controls',
);
// Ask on Page inside Cmd+F bar.
$m61->setAiAssistantEnabled(true);
$m61->find->visible = true;
$m61->find->query = 'What is the main takeaway?';
$m61->askOnPage('CEF runs isolated renderer processes.');
same('CEF runs isolated renderer processes.', $m61->find->askAnswer, 'askOnPage populates FindState askAnswer');
unset($m61UI, $m61);
gc_collect_cycles();

// M6.2 & M6.3: Multi-Window Live Workspace Sync + Built-in Notes & Easels (SQLite FetchDescriptor).
$m63File = sys_get_temp_dir() . '/agc-m63-test-' . bin2hex(random_bytes(4)) . '.store';
$m63Profiles = BrowserProfiles::open($m63File);
$m63App = new BrowserApplication($m63Profiles);
$winA = new BrowserState($m63Profiles);
$winB = new BrowserState($m63Profiles);
$syncedB = false;
$winA->onWorkspaceMutated = static function () use (&$syncedB, $winB): void {
    $syncedB = true;
    $winB->syncFromSiblingWindow();
};
$noteId = $winA->createNote('Sprint Plan');
check($noteId !== null && $syncedB, 'creating a Note broadcasts workspace mutation to sibling windows');
same(1, count($winB->spaceNotes()), 'sibling window immediately sees newly created Note');
$winA->noteDraftBody = '- Ship M6.2\n- Ship M6.3';
$winA->saveActiveNote();
$m63UI = new Headless(Content::file(__DIR__ . '/../view.php', $winA)->view, 1120, 760);
$m63UI->frame(3);
check($m63UI->byText('Save Note') !== null, 'Note editor mounts in detail pane');
$easelId = $winA->createEasel('Design Board');
$cardId = $winA->addCardToActiveEasel('Hero Spec', 'Use 260pt sidebar', 'https://example.com');
// Arc Easel advanced drawing: freehand Pen strokes, Arrow & Box shapes, draggable card position, Live Capture, and Undo/Clear.
$winA->easelTool = 'pen';
$winA->easelColor = 0xdc2626;
$winA->easelStrokeWidth = 4.0;
$winA->dragEaselDraw(10.0, 20.0, 80.0, 90.0);
$winA->dragEaselDraw(10.0, 20.0, 140.0, 110.0);
$winA->endEaselDraw();
$winA->easelTool = 'arrow';
$winA->dragEaselDraw(20.0, 20.0, 200.0, 120.0);
$winA->endEaselDraw();
$winA->easelTool = 'box';
$winA->dragEaselDraw(40.0, 40.0, 180.0, 140.0);
$winA->endEaselDraw();
$winA->moveEaselCard($cardId, 160.0, 95.0);
$easelDoc = BrowserProfiles::open($m63File)->notes()->get($easelId)->easelDoc();
same(1, count($easelDoc['strokes']), 'Easel persists freehand pen stroke');
same(2, count($easelDoc['shapes']), 'Easel persists arrow and box shapes');
same(
    [160.0, 95.0],
    [$easelDoc['cards'][0]['x'], $easelDoc['cards'][0]['y']],
    'moveEaselCard persists dragged card coordinates',
);
check(
    $winA->undoEaselDrawing()
    && count(BrowserProfiles::open($m63File)->notes()->get($easelId)->easelDoc()['strokes']) === 0,
    'undoEaselDrawing pops last stroke',
);
$m63UI->frame(3);
check(
    $easelId !== null
    && $cardId !== null
    && $m63UI->byText('Add Card') !== null
    && $m63UI->byText('Hero Spec') !== null
    && $m63UI->byLabel('Live Capture') !== null,
    'Easel canvas mounts drawing tools, Live Capture and cards in detail pane',
);
same(
    2,
    count(BrowserProfiles::open($m63File)->notes()->forSpace($winA->spaces->selection)),
    'Notes and Easels persist across store reload via SQLite FetchDescriptor',
);
$winA->deleteNote($noteId);
$winA->deleteNote($easelId);
same(
    0,
    count(BrowserProfiles::open($m63File)->notes()->forSpace($winA->spaces->selection)),
    'deleteNote removes Note/Easel cleanly',
);
same('New Note', $m63App->menu()->itemById('browser-new-note')?->label, 'New Note menu item registered');
same('New Easel', $m63App->menu()->itemById('browser-new-easel')?->label, 'New Easel menu item registered');

// M6.4: Site-Aware Live Folders (GitHub Pull Requests).
same(
    'owner888/agc-browser',
    \AgcBrowser\BrowserLiveFeeds::normalizeRepo('https://github.com/owner888/agc-browser/pulls'),
    'BrowserLiveFeeds normalizes GitHub URL to owner/repo',
);
$winA->setLiveGithubRepo('owner888/agc-browser');
same(
    'owner888/agc-browser',
    BrowserProfiles::open($m63File)->liveGithubRepo(),
    'liveGithubRepo persists across store reload',
);
$winA->refreshLivePrs(json_encode([
    [
        'number' => 42,
        'title' => 'Add FFI filter engine',
        'html_url' => 'https://github.com/owner888/agc-browser/pull/42',
        'user' => ['login' => 'dev'],
        'draft' => false,
    ],
]));
$m63UI->frame(3);
same(1, count($winA->livePrs), 'refreshLivePrs populates GitHub PR live folder');
check(
    $m63UI->byText('PRs · owner888/agc-browser') !== null && $m63UI->byText('Add FFI filter engine') !== null,
    'Live PR folder renders PR items in sidebar',
);
// Arc-style switchable App Icons: ten macOS app icon PNGs (1024 square, transparent around the icon), the app's own the default,
// persisted selection, and Arc's Settings › Icon list: a radio button for each, the icon, its name, Current Icon under the one in use.
foreach (array_keys(\AgcBrowser\BrowserAppIcons::CATALOG) as $iconKey) {
    $iconSize = @getimagesize(\AgcBrowser\BrowserAppIcons::path($iconKey));
    same(
        [1024, 1024],
        $iconSize === false ? null : [$iconSize[0], $iconSize[1]],
        "App icon PNG exists, 1024 square: $iconKey",
    );
}
same(
    'assets/icons/' . \AgcBrowser\BrowserAppIcons::DEFAULT . '.png',
    json_decode((string) file_get_contents(__DIR__ . '/../myphp.json'), true)['icon'] ?? null,
    "the app's own icon (myphp.json) is the default App Icon",
);
same('multicolor', \AgcBrowser\BrowserAppIcons::DEFAULT, 'Multicolor is the default App Icon');
same(
    \AgcBrowser\BrowserAppIcons::DEFAULT,
    new \AgcBrowser\BrowserPreferences()->appIcon,
    'a new profile has the default App Icon',
);
$winA->setAppIcon('gradient');
same('gradient', BrowserProfiles::open($m63File)->appIcon(), 'a saved Gradient choice survives the new default');
$winA->setAppIcon('neon-outline');
same('neon-outline', BrowserProfiles::open($m63File)->appIcon(), 'selected App Icon persists across store reload');
[, $m63Set] = $settingsUI($winA, 'appearance');
$m63Set->frame(3);
$iconRadios = [];
$todo = [$m63Set->root];
while ($todo !== []) {
    $nd = array_pop($todo);
    if ($nd->kind === \MyPHP\UI\Node::RADIO) {
        $iconRadios[] = $nd;
    }
    foreach ($nd->kids as $k) {
        $todo[] = $k;
    }
}
same(
    [count(\AgcBrowser\BrowserAppIcons::CATALOG), 1],
    [count($iconRadios), count(array_filter($iconRadios, fn($r) => $r->on))],
    'Settings lists every App Icon with a radio button, the one in use on',
);
check(
    $m63Set->byText('NEON OUTLINE') === null
    && $m63Set->byText('Neon Outline') !== null
    && $m63Set->byText('CURRENT ICON') !== null,
    'the one in use says Current Icon under its name',
);
for (
    $scrolls = 0;
    $scrolls < 20 && ($glassRow = $m63Set->byText('Glass')) !== null && $m63Set->rect($glassRow)[1] > ($m63Set->h - 80);
    $scrolls++
) { // the list is far down the Appearance page
    [$gx] = $m63Set->middle($glassRow);
    $m63Set->wheel($gx, $m63Set->h / 2, 0, -200);
    $m63Set->frame(2);
}
$m63Set->clickText('Glass');
$m63Set->frame(3);
same('glass', $winA->appIcon, 'a click on an App Icon row chooses it');
unset($iconRadios, $todo, $iconSize, $glassRow, $scrolls, $gx, $m63Set);
// Nook's Quit dialog (BrowserManager.showQuitDialog, DialogManager.showQuitDialog, DialogView).
$qWins = new \ReflectionProperty($m63App, 'windows');
$qWins->setValue($m63App, [1 => $winA]);
$winA->setWarnBeforeQuitting(true);
$quits = 0;
$quit = function () use (&$quits): void {
    ++$quits;
};
$qItem = $m63App->menu()->itemById('browser-quit');
check(
    PHP_OS_FAMILY !== 'Darwin'
    || $qItem !== null && $qItem->accelerator === 'CmdOrCtrl+Q' && $qItem->role === '' && !$qItem->repeats,
    'Cmd+Q is an item of its own, routed to the Quit dialog, not AppKit\'s terminate: (Nook replaces .appTermination); held, it does not repeat, as Chrome\'s',
);
check(
    !str_contains((string) file_get_contents(__DIR__ . '/../app.php'), 'shouldConfirmQuit'),
    'a quit from the Dock passes only the downloads check, as Nook\'s applicationShouldTerminate',
);
same(
    [],
    array_values(array_filter(glob(__DIR__ . '/../src/Views/*.php') ?: [], static fn(string $f): bool => str_contains(
        (string) file_get_contents($f),
        'input->mouseDown',
    ))),
    'buttons show their press through buttonStyle(Closure)\'s isPressed, as Nook\'s button styles, not by reading MyPHP\'s pointer state',
);
{
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    check($winA->dialog->isVisible && $quits === 0, 'with Warn before quitting on, Cmd+Q shows the Quit dialog');
    check(
        $m63UI->byText('Quit AGC Browser?') !== null
        && $m63UI->byText('Quit, and don’t ask again') !== null
        && $m63UI->byText('Cancel') !== null
        && $m63UI->byText('ESC') !== null
        && $m63UI->byText('Quit') !== null,
        'the Quit dialog says what Arc\'s does: its title, Quit, and don’t ask again, Cancel with ESC and Quit',
    );
    $m63UI->click(4, 300);
    $m63UI->frame(3);
    check(!$winA->dialog->isVisible && $quits === 0, 'a click on the scrim closes the Quit dialog');
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    $m63UI->clickText('Cancel');
    $m63UI->frame(3);
    check(!$winA->dialog->isVisible && $quits === 0, 'Cancel closes the Quit dialog without quitting');
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    $m63UI->input->push(['key', '', \MyPHP\UI\Key::ESCAPE, 0]);
    $m63UI->frame(3);
    check(!$winA->dialog->isVisible && $quits === 0, 'Escape is Cancel\'s shortcut');
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    $m63UI->enter();
    $m63UI->frame(3); // as macOS gives it: the key, then insertNewline:
    check($quits === 1, 'Return is Quit\'s shortcut');
    $quits = 0;
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    $m63UI->clickText('Quit');
    $m63UI->frame(3);
    check($quits === 1 && $winA->warnBeforeQuitting, 'Quit quits and keeps the warning');
    $m63App->showQuitDialog($quit, fn() => false);
    $m63UI->frame(3);
    $m63App->showQuitDialog($quit);
    $m63UI->frame(3);
    check($quits === 2 && !$winA->dialog->isVisible, 'Cmd+Q pressed again while the Quit dialog shows quits, as Arc');
    $held = true;
    $m63App->showQuitDialog($quit, function () use (&$held): bool {
        return $held;
    });
    $m63App->quitIfKeyHeld();
    $m63UI->frame(3);
    check(
        $quits === 2 && !$winA->dialog->isVisible,
        'Cmd+Q held: the app waits for the key to be let go before it quits, as Chrome',
    );
    $m63App->showQuitDialog($quit);
    $m63App->showQuitDialog($quit);
    $m63App->quitKeyLetGo();
    $m63UI->frame(3);
    check(
        $quits === 2 && !$winA->dialog->isVisible,
        'the held Cmd+Q\'s repeats neither show the dialog again nor quit',
    );
    $held = false;
    $m63App->quitKeyLetGo();
    check($quits === 3, 'Cmd+Q let go: the app quits');
    $m63App->showQuitDialog($quit, fn() => false);
    $m63App->quitIfKeyHeld();
    $m63UI->frame(3);
    check($quits === 3 && $winA->dialog->isVisible, 'Cmd+Q let go leaves the Quit dialog up');
    $m63UI->clickText('Quit, and don’t ask again');
    $m63UI->frame(3);
    check(
        $quits === 4 && !$winA->warnBeforeQuitting && !BrowserProfiles::open($m63File)->warnBeforeQuitting(),
        '“Quit, and don’t ask again” turns Warn before quitting off for good and quits',
    );
}
$quits = 0;
$winA->setWarnBeforeQuitting(false);
$m63App->showQuitDialog($quit);
check($quits === 1 && !$winA->dialog->isVisible, 'with Warn before quitting off, Cmd+Q quits at once');
// Cross-Space Favorite click dismisses Command Palette and stays visible via tabVisibleInSpace.
$spOther = $winA->spaces->create('Other Space', null);
$favOther = $winA->saved->create(
    $spOther,
    \AgcBrowser\BrowserSavedItems::FAVORITE,
    'https://www.baidu.com/',
    'Baidu Fav',
);
$winA->openTab();
\MyPHP\App::dispatch();
check($winA->commandPalette->isVisible, 'Command Palette opens before clicking cross-Space Favorite');
$winA->openSaved($favOther);
check(
    !$winA->commandPalette->isVisible && !$winA->addressFocused,
    'clicking cross-Space Favorite dismisses Command Palette',
);
unset($m63UI, $winA, $winB, $m63App, $m63Profiles);
@unlink($m63File);
$m314->openBoostEditor();
check(
    $m314->addBoostZap('.promo-banner') && in_array('.promo-banner', $m314->boostDraftZaps, true),
    'addBoostZap appends safe CSS selector',
);
$exported = $m314->exportBoostJson();
$imported = \AgcBrowser\BrowserBoosts::importJson($exported);
check(
    $imported !== null
    && $imported['host'] === 'docs.example'
    && in_array('.promo-banner', $imported['zapSelectors'], true),
    'Boost JSON export/import round-trips host and Zap selectors',
);
$compiledZap = \AgcBrowser\BrowserBoosts::compileCss([[
    'id' => 'z1',
    'host' => 'docs.example',
    'name' => 'Z',
    'enabled' => true,
    'fontFamily' => '',
    'fontScale' => 100,
    'zapSelectors' => ['.promo-banner'],
    'customCss' => '',
]], 'docs.example');
check(
    str_contains($compiledZap, '.promo-banner { display: none !important; }'),
    'Boost compiler emits display:none rule for Zap selectors',
);
unset($m314UI, $m314);
unset($m313UI, $m313App, $m313, $m313Profiles);
@unlink($m313File);

// M5.4 Password Manager: URL/CSV helpers, Save/Update prompt lifecycle, Manage Passwords routing, Touch ID unlock & Settings UI.
same(
    'https://example.com',
    \AgcBrowser\BrowserPasswords::normalizeUrl('example.com'),
    'Passwords: bare host normalizes to https',
);
same(
    'https://example.com/',
    \AgcBrowser\BrowserPasswords::signonRealmForUrl('https://example.com:443/login'),
    'Passwords: signon realm strips default port',
);
same(null, \AgcBrowser\BrowserPasswords::normalizeUrl('javascript:alert(1)'), 'Passwords: rejects javascript scheme');
same(
    null,
    \AgcBrowser\BrowserPasswords::normalizeUrl('https://user:pass@example.com/'),
    'Passwords: rejects embedded credentials',
);

$sampleCsv =
    "\xEF\xBB\xBFname,url,username,password,note\n"
    . "Admin,https://admin.example.com/login,admin,\"p,a\"\"ss\",line1\n"
    . "Bad,javascript:alert(1),x,secret,\n"
    . "EmptyPw,https://empty.example.com,bob,,\n";
$parsedCsv = \AgcBrowser\BrowserPasswords::parseChromeCsv($sampleCsv);
same(1, count($parsedCsv['entries']), 'Passwords CSV: imports valid HTTP(S) entry with quoted password');
same(2, $parsedCsv['skipped'], 'Passwords CSV: skips unsafe scheme and empty-password rows');
same('p,a"ss', $parsedCsv['entries'][0]['password'], 'Passwords CSV: unescapes RFC 4180 quotes and commas');

$pwEntries = [
    new \MyPHP\Plugins\Chromium\PasswordEntry(
        url: 'https://admin.example.com/login',
        signonRealm: 'https://admin.example.com/',
        username: 'admin',
        password: 'p,a"ss',
        note: 'ops',
    ),
    new \MyPHP\Plugins\Chromium\PasswordEntry(
        url: 'https://never.example.com/',
        signonRealm: 'https://never.example.com/',
        username: '',
        password: '',
        blockedByUser: true,
    ),
];
$exportedCsv = \AgcBrowser\BrowserPasswords::exportChromeCsv($pwEntries);
check(
    str_contains($exportedCsv, 'admin.example.com,https://admin.example.com/login,admin,"p,a""ss",ops')
    && !str_contains($exportedCsv, 'never.example.com'),
    'Passwords CSV export round-trips quotes and excludes declined sites',
);
$filteredPw = \AgcBrowser\BrowserPasswords::filterEntries($pwEntries, 'admin ops');
same(
    [1, 0],
    [count($filteredPw['saved']), count($filteredPw['blocked'])],
    'Passwords: multi-word search matches host and note',
);

$pwClock = 1000.0;
$pwAuthAllow = false;
$pwAuthCalls = 0;
$pwClipboard = [];
$pwPrefs = ['offerToSave' => true, 'autoSignIn' => true];
$pwStore = $pwEntries;
BrowserState::setPasswordsTestBackend([
    'supported' => static fn(): bool => true,
    'getPrefs' => static function (?string $profileId) use (&$pwPrefs): array {
        return $pwPrefs;
    },
    'setPrefs' => static function (?string $profileId, bool $offer, bool $auto) use (&$pwPrefs): bool {
        $pwPrefs = ['offerToSave' => $offer, 'autoSignIn' => $auto];
        return true;
    },
    'list' => static function (?string $profileId, Closure $done) use (&$pwStore): bool {
        $done($pwStore);
        return true;
    },
    'add' => static function (
        ?string $profileId,
        string $url,
        string $username,
        string $password,
        string $note,
        ?string $realm,
        ?Closure $done,
    ) use (&$pwStore): bool {
        $pwStore[] = new \MyPHP\Plugins\Chromium\PasswordEntry(
            url: $url,
            signonRealm: $realm ?: \AgcBrowser\BrowserPasswords::signonRealmForUrl($url),
            username: $username,
            password: $password,
            note: $note,
        );
        $done?->__invoke(true);
        return true;
    },
    'update' => static function (
        ?string $profileId,
        \MyPHP\Plugins\Chromium\PasswordEntry $entry,
        string $newUser,
        string $newPass,
        string $newNote,
        ?Closure $done,
    ) use (&$pwStore): bool {
        foreach ($pwStore as $idx => $cur) {
            if ($cur->key() === $entry->key()) {
                $pwStore[$idx] = new \MyPHP\Plugins\Chromium\PasswordEntry(
                    url: $cur->url,
                    signonRealm: $cur->signonRealm,
                    username: $newUser,
                    password: $newPass,
                    note: $newNote,
                );
                $done?->__invoke(true);
                return true;
            }
        }
        $done?->__invoke(false);
        return true;
    },
    'remove' => static function (?string $profileId, \MyPHP\Plugins\Chromium\PasswordEntry $entry, ?Closure $done) use (
        &$pwStore,
    ): bool {
        $pwStore = array_values(array_filter(
            $pwStore,
            static fn(\MyPHP\Plugins\Chromium\PasswordEntry $cur): bool => $cur->key() !== $entry->key(),
        ));
        $done?->__invoke(true);
        return true;
    },
    'authenticate' => static function (string $reason, Closure $done) use (&$pwAuthAllow, &$pwAuthCalls): bool {
        $pwAuthCalls++;
        $done($pwAuthAllow);
        return true;
    },
    'now' => static function () use (&$pwClock): float {
        return $pwClock;
    },
    'clipboard' => static function (string $text) use (&$pwClipboard): void {
        $pwClipboard[] = $text;
    },
]);

$pwState = new BrowserState(BrowserProfiles::memory());
$pwState->onboardingVisible = false;
$pwTab = $pwState->tabs->add('https://admin.example.com/login', true, null, $pwState->spaces->selection);
$pwUI = new Headless(Content::file(__DIR__ . '/../view.php', $pwState)->view, 1100, 720);
$pwUI->frame(2);

$pwDecisions = [];
$pwState->handlePasswordPrompt(
    $pwTab,
    new \MyPHP\PasswordPromptRequest(
        'https://admin.example.com',
        'https://admin.example.com/login',
        'admin',
        'initial-pw',
        false,
    ),
    static function (\MyPHP\PasswordPromptDecision $d) use (&$pwDecisions): bool {
        $pwDecisions[] = $d;
        return true;
    },
);
$pwUI->frame(2);
check(
    $pwUI->byText('Save password?') !== null
    && $pwUI->byText('Never') !== null
    && $pwUI->byText('admin.example.com') !== null,
    'Passwords: Save Password popover renders over active tab',
);
$pwState->passwordPromptUsername = 'admin-edited';
$pwState->acceptPasswordPrompt();
same(
    [\MyPHP\PasswordPromptDecision::SAVE, 'admin-edited', 'initial-pw'],
    [$pwDecisions[0]->action, $pwDecisions[0]->username, $pwDecisions[0]->password],
    'Passwords: accepting prompt delivers edited username/password to Chromium',
);
same(null, $pwState->passwordPrompt, 'Passwords: prompt clears after Save');
same(
    ['key.fill', 'Password saved', 'admin.example.com'],
    [$pwState->toast['icon'] ?? null, $pwState->toast['text'] ?? null, $pwState->toast['subtitle'] ?? null],
    'Passwords: Save toast passes SF Symbol icon before localized text',
);
$pwUI->frame(3);
check($pwUI->byText('Password saved') !== null, 'Passwords: Save toast renders without missing SF Symbol crash');

// Never for this site
$pwState->handlePasswordPrompt(
    $pwTab,
    new \MyPHP\PasswordPromptRequest('https://bank.example', 'https://bank.example/in', 'u', 'pw', false),
    static function (\MyPHP\PasswordPromptDecision $d) use (&$pwDecisions): bool {
        $pwDecisions[] = $d;
        return true;
    },
);
$pwState->neverPasswordPrompt();
same(\MyPHP\PasswordPromptDecision::NEVER, $pwDecisions[1]->action, 'Passwords: Never sends NEVER decision');
same('key.slash', $pwState->toast['icon'] ?? null, 'Passwords: Never toast passes SF Symbol icon first');

// Guard: every showToast($icon, $text, ...) call in src/ must pass an SF Symbol first, never localized text.
$badToasts = [];
$srcIter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    __DIR__ . '/../src',
    FilesystemIterator::SKIP_DOTS,
));
foreach ($srcIter as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $code = (string) file_get_contents($file->getPathname());
    if (preg_match_all('/->showToast\(\s*([^,\n]+)/', $code, $tm)) {
        foreach ($tm[1] as $firstArg) {
            $trim = trim($firstArg);
            if (
                str_starts_with($trim, 'String(')
                || str_starts_with($trim, '$isUpdate')
                || str_starts_with($trim, '$entry->')
            ) {
                $badToasts[] = $file->getFilename() . ': ' . $trim;
            }
        }
    }
}
same([], $badToasts, 'showToast() always receives SF Symbol icon before localized text');

// Private window refuses password save prompt immediately
$pwPriv = new BrowserState(
    BrowserProfiles::memory(),
    new ReflectionClass(\MyPHP\Plugins\Chromium\PrivateProfile::class)->newInstanceWithoutConstructor(),
);
$pwPrivTab = $pwPriv->tabs->add('https://admin.example.com/login', true, null, $pwPriv->spaces->selection);
$pwPriv->handlePasswordPrompt(
    $pwPrivTab,
    new \MyPHP\PasswordPromptRequest('https://admin.example.com', 'https://admin.example.com/login', 'a', 'pw', false),
    static function (\MyPHP\PasswordPromptDecision $d) use (&$pwDecisions): bool {
        $pwDecisions[] = $d;
        return true;
    },
);
same(
    [null, \MyPHP\PasswordPromptDecision::DISMISS],
    [$pwPriv->passwordPrompt, $pwDecisions[2]->action],
    'Passwords: Private window immediately dismisses save prompt without UI',
);

// Manage passwords callback from native autofill dropdown routes to Settings > Passwords with host filter
$openedPwHost = null;
$pwState->onOpenPasswords = static function (?string $host) use (&$openedPwHost): void {
    $openedPwHost = $host;
};
$pwState->handleManagePasswordsRequest($pwTab, 'https://admin.example.com/login');
same(
    ['admin.example.com', 'admin.example.com'],
    [$openedPwHost, $pwState->passwordsQuery],
    'Passwords: Manage Passwords callback opens Settings > Passwords filtered to current host',
);

// Settings > Passwords tab, preferences, Touch ID gate (cancel -> denied; approve -> 60s unlock -> expires)
[$pwSettings, $pwSetUI] = $settingsUI($pwState);
$pwSettings->select('passwords');
$pwState->passwordsQuery = '';
$pwSetUI->frame(2);
check(
    $pwSetUI->byText('Offer to save passwords') !== null && $pwSetUI->byText('admin.example.com') !== null,
    'Passwords: Settings > Passwords pane renders preferences and saved entries',
);
$pwState->setPasswordsOfferToSave(false);
$pwState->setPasswordsAutoSignIn(false);
same(['offerToSave' => false, 'autoSignIn' => false], $pwPrefs, 'Passwords: Settings toggles sync to Chromium prefs');

$targetEntry = $pwStore[0];
$pwState->toggleRevealPassword($targetEntry->key());
same(['', 1], [$pwState->passwordsRevealedKey, $pwAuthCalls], 'Passwords: canceled Touch ID keeps password hidden');
$pwState->copyPasswordSecret($targetEntry);
same([], $pwClipboard, 'Passwords: canceled Touch ID blocks copying password secret');

$pwAuthAllow = true;
$pwState->toggleRevealPassword($targetEntry->key());
same(
    [$targetEntry->key(), 3],
    [$pwState->passwordsRevealedKey, $pwAuthCalls],
    'Passwords: approved Touch ID reveals password',
);
$pwState->copyPasswordSecret($targetEntry);
same([['p,a"ss'], 3], [$pwClipboard, $pwAuthCalls], 'Passwords: active 60s unlock reuses auth without reprompting');
$pwClock += 61.0;
same(false, $pwState->isPasswordsUnlocked(), 'Passwords: unlock expires automatically after 60 seconds');

// Add, Edit, Delete, and CSV import through state
$pwState->startAddPassword();
$pwState->passwordFormUrl = 'https://new.example.com/auth';
$pwState->passwordFormUsername = 'neo';
$pwState->passwordFormPassword = 'matrix-password';
$pwState->savePasswordForm();
same(3, count($pwState->passwordsEntries), 'Passwords: Add Password persists through Chromium store');
$pwState->deletePasswordEntry($pwStore[1]); // remove declined site
same(2, count($pwState->passwordsEntries), 'Passwords: removing declined site updates vault list');
$csvRes = $pwState->importPasswordsCsvString($sampleCsv);
same([1, 2], [$csvRes['imported'], $csvRes['skipped']], 'Passwords: CSV import adds valid entries and counts skipped');

// Privacy menu has Manage Passwords…
$pwMenu = new BrowserApplication(BrowserProfiles::memory())->menu();
check($pwMenu->itemById('manage-passwords') !== null, 'Passwords: Privacy menu includes Manage Passwords…');

BrowserState::setPasswordsTestBackend(null);
unset($pwSetUI, $pwSettings, $pwUI, $pwState, $pwPriv, $pwMenu);

foreach ([
    "$arcDir/User Data/Local State",
    "$arcDir/User Data",
    "$arcDir/StorableSidebar.json",
    $arcDir,
    "$safariDir/Bookmarks.html",
    "$safariDir/History.json",
    $safariDir,
    $diaFile,
    $obFile,
] as $p) {
    if (is_dir($p)) {
        @rmdir($p);
    } else {
        @unlink($p);
    }
}
unset($obUI, $obState, $obReopened, $obProfiles);
unset($sState, $restored, $privSession, $privFixture, $sessProfiles, $appMenu);
unlink($sessionFile);
// MyPHP 1.218 stops the process scheduler at termination. Exercise this last.
\MyPHP\App::terminating();
check(
    !is_file("$guardDir/running.json"),
    'a clean quit (App::onQuit, before macOS terminates) removes the crash guard marker',
);
rmdir($guardDir);
exit(empty($GLOBALS['failures']) ? 0 : 1);
