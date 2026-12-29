<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../ipad/WebKitPreview.php';

use AgcBrowser\{BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, Device, DeviceType};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

Device::setType(DeviceType::Pad);
same('https://example.com', WebKitPreview::destination('example.com'), 'iPad uses the shared HTTPS parser');
same(
    'https://www.google.com/search?q=hello%20%E4%B8%96%E7%95%8C',
    WebKitPreview::destination(AgcBrowser\NavigationInput::resolve('hello 世界')),
    'keyword search is resolved locally and checked before loading',
);
foreach ([
    'http://example.com',
    'file:///test',
    'data:text/html,x',
    'javascript:alert(1)',
    'https://user@example.com/',
    'https://localhost/',
    'https://sub.localhost/',
    'https://router.local/',
    'https://example.com:444/',
    'https://127.0.0.1/',
    'https://[::1]/',
    'https://2130706433/',
    'https://127.0.0.0x1/',
    'https://bad%2ecom/',
] as $blocked) {
    try {
        WebKitPreview::destination($blocked);
        check(false, 'unexpected iPad URL grant');
    } catch (InvalidArgumentException) {
        check(true, 'iPad rejects non-public URL');
    }
}
check(!new WebKitPreview(online: true)->browsing(), 'a requested mode alone cannot grant navigation');
$privacy = json_decode(WebKitPreview::privacyRules(), true, flags: JSON_THROW_ON_ERROR);
$blocks = static fn(string $url) => array_any(
    $privacy,
    static fn(array $row) => $row['action']['type'] === 'block'
    && preg_match('~' . $row['trigger']['url-filter'] . '~i', $url),
);
foreach (\AgcBrowser\BrowserContentBlocker::DEFAULT_BLOCKED_DOMAINS as $domain) {
    check($blocks("https://$domain/") && $blocks("wss://cdn.ad.$domain/pixel"), 'block root and subdomains');
    check(
        !$blocks("https://not$domain.org/") && !$blocks("https://example.com/?host=$domain/"),
        'match authority only',
    );
}
$onlineRules = new ReflectionMethod(WebKitPreview::class, 'onlineRules');
foreach (['standard', 'system-location', 'scriptless'] as $mode) {
    $networkRules = json_decode($onlineRules->invoke(null, $mode), true, flags: JSON_THROW_ON_ERROR);
    $admitted = static function (string $url) use ($networkRules): bool {
        $blocked = false;
        foreach ($networkRules as $rule) {
            if (preg_match('~' . $rule['trigger']['url-filter'] . '~i', $url)) {
                $blocked = $rule['action']['type'] === 'block';
            }
        }
        return !$blocked;
    };
    check($admitted('https://example.org/'), "HTTPS retained in $mode");
    same($mode !== 'scriptless', $admitted('wss://live.example.org/socket'), "secure socket gate in $mode");
    foreach ([
        'ws://example.org/',
        'http://example.org/',
        'wss://user@example.org/',
        'wss://example.org:8443/',
    ] as $url) {
        check(!$admitted($url), "$mode rejects $url");
    }
    foreach ([
        'localhost',
        '127.0.0.1',
        '[::1]',
        'test.localhost',
        'a.local',
        'a.internal',
        'a.localdomain',
        'x.arpa',
        'x.onion',
    ] as $host) {
        check(!$admitted("wss://$host/") && !$admitted("https://$host/"), "$mode excludes $host");
    }
}
$preview = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
check(
    $preview->profiles->inMemory() && !$preview->allowsWebNavigation(),
    'preview is a volatile workspace, not a Chromium profile',
);
$blocked = false;
try {
    new BrowserState($preview->profiles, sibling: $preview);
} catch (LogicException) {
    $blocked = true;
}
check($blocked, 'a desktop window cannot take ownership of WebKit tabs');
$preview->openTab();
$tabs = $preview->tabs;
$view = Content::file(__DIR__ . '/../view.php', $preview)->view;
$ui = new Headless($view, 1032, 1376);
$ui->rt->touch = true;
$ui->theme = MyPHP\UI\Theme::phone(false);
$now = 1_000_000_000;
$ui->rt->clock = static function () use (&$now): int {
    return $now;
};
$settle = static function () use ($ui, &$now): void {
    $ui->frame(2);
    $now += 300_000_000;
    $ui->frame(2);
};
$tap = static function (string $label) use ($ui, $settle): void {
    $ui->clickLabel($label);
    App::dispatch();
    $settle();
};
$settle();
same('tab-1', $tabs->selection, 'first preview tab selected');
check($ui->byLabel('Hide Sidebar') !== null, 'regular portrait is a split');
check(
    $ui->byLabel('Address') !== null && $ui->byLabel('Library') !== null && $ui->byLabel('Actions') !== null,
    'shared workspace includes the real address control, library and create menu',
);
$addressButton = $ui->byLabel('Address');
[$barX, , $barW, $barH] = $ui->rect($addressButton);
check(($barX + $barW) <= $preview->sidebarWidth && $barH >= 44, 'sidebar address has a full touch target');
$checkDock = static function () use ($ui, $preview): void {
    foreach (['Library', 'Actions'] as $label) {
        [, , $width, $height] = $ui->rect($ui->byLabel($label));
        check($width >= 44 && $height >= 44, "$label dock hit region: $width x $height");
        [$x, $y] = $ui->middle($ui->byLabel($label));
        $target = $ui->rt->pressTarget($x, $y);
        check(
            $target !== null && $ui->rt->pressTarget($x, $y + 20) === $target,
            "$label accepts the transparent margin outside its 30 pt face",
        );
    }
    [$lx, $ly] = $ui->middle($ui->byLabel('Library'));
    [$ax, $ay] = $ui->middle($ui->byLabel('Actions'));
    $cx = ($lx + $ax) / 2;
    $target = $ui->rt->pressTarget($cx, $ay);
    check(
        $target !== null
        && $ui->rt->pressTarget($cx - 21, $ay - 21) === $target
        && $ui->rt->pressTarget($cx + 21, $ay + 21) === $target,
        'the visually small Space dot has a full touch region',
    );
    check(
        $lx > 0 && $lx < $ax && $ax < $preview->sidebarWidth && $ay === $ly && $ay > ($ui->h - 80),
        'dock stays at the foot of the sidebar, outside the native page',
    );
};
$checkDock();
check(
    $ui->byText('Personal') !== null && $ui->byText('Drag to add Favorites') !== null,
    'the shared Favorites target is visible before the first page',
);
check($ui->byLabel('Add to Favorites') === null, 'a blank page cannot be a Favorite');
check($ui->byLabel('Close Tab') !== null, 'touch close does not depend on pointer hover');
$search = new WebKitPreview();
$staticQuery = 'https://html.duckduckgo.com/html/?q=IANA%20example%20domains';
same($staticQuery, $search->resolve('!ddg IANA example domains', 'google', []), 'explicit HTML provider only');
same(
    $staticQuery,
    AgcBrowser\NavigationInput::resolve('IANA example domains', 'duckduckgo', scriptless: true),
    'selected DuckDuckGo on a scriptless view starts directly at HTML results',
);
same(
    'https://duckduckgo.com/?q=IANA',
    AgcBrowser\NavigationInput::resolve('IANA', 'duckduckgo'),
    'standard provider unchanged',
);
same(
    'https://www.google.com/search?q=IANA',
    AgcBrowser\NavigationInput::resolve('IANA', 'google', scriptless: true),
    'never switch providers automatically',
);
same('https://example.com/?q=test', $search->resolve('!ddg test', 'google', [
    ['id' => 'custom', 'keyword' => '!ddg', 'name' => 'Custom', 'template' => 'https://example.com/?q={q}'],
]), 'explicit user shortcut takes priority');
$beforeSecurity = $tabs->active();
$tabs->update('tab-1', ['url' => 'https://example.invalid/', 'secureContent' => null]);
same('globe', $preview->webKitSecuritySymbol(), 'an HTTPS string is not a security decision');
$tabs->update('tab-1', ['secureContent' => true]);
same('lock.fill', $preview->webKitSecuritySymbol(), 'confirmed secure content');
$tabs->update('tab-1', ['pendingUrl' => 'https://other.invalid/']);
same('globe', $preview->webKitSecuritySymbol(), 'new address cannot inherit the previous lock');
$tabs->update('tab-1', ['pendingUrl' => null, 'secureContent' => false]);
same('lock.open.fill', $preview->webKitSecuritySymbol(), 'insecure content warning');
$preview->linkOffer = [
    'tab' => 'tab-1',
    'source' => 'https://example.invalid/',
    'url' => 'https://example.invalid/test.pdf',
    'new' => false,
    'download' => true,
];
$settle();
check(
    $ui->byLabel('Save Download') !== null && $ui->byLabel('Open Link') === null,
    'separate explicit download action',
);
$tap('Save Download');
check(
    $preview->linkOffer === null && !$preview->addressPanelVisible() && count($tabs->items) === 1,
    'security downgrade rejects export without opening a tab',
);
$tabs->update('tab-1', $beforeSecurity + ['secureContent' => null]);
$preview->linkOffer = ['tab' => 'tab-1', 'source' => 'about:blank', 'url' => 'https://example.invalid/', 'new' => true];
$settle();
check($ui->byLabel('Open Link') !== null, 'uncertain link does not take focus; review is in the toolbar');
$tap('Open Link');
check(!$preview->addressPanelVisible() && count($tabs->items) === 1, 'menu alone does not navigate or focus');
check(in_array('# example.invalid', $ui->menuLabels() ?? [], true), 'destination host shown in link controls');
check(
    in_array('Open in New Tab', $ui->menuLabels() ?? [], true) && !in_array('Open', $ui->menuLabels() ?? [], true),
    'new window stays independent',
);
check($ui->chooseMenuItem('Edit'), 'edit preserves the explicit address review path');
App::dispatch(); // toolbar menu action
App::dispatch(); // deferred command palette
$settle();
check(
    $preview->addressPanelVisible()
    && $preview->address === 'https://example.invalid/'
    && count($tabs->items) === 1
    && $preview->draftNewTab
    && $preview->linkOffer === null,
    'review fills a draft without opening a tab',
);
$preview->dismissAddress();
$offer = [
    'tab' => 'tab-1',
    'source' => 'about:blank',
    'url' => 'https://example.invalid/',
    'new' => false,
    'sequence' => 7,
];
$preview->linkOffer = $offer;
$settle();
$tap('Open Link');
check(
    in_array('Open', $ui->menuLabels() ?? [], true) && in_array('Open in Background', $ui->menuLabels() ?? [], true),
    'regular link gives explicit tab actions',
);
$pairOffer = [...$offer, 'source' => 'https://docs.example/a', 'url' => 'https://www.example/b'];
same('docs.example → www.example', $preview->webKitLinkPair($pairOffer), 'explicit directional host pair');
foreach ([
    ['new' => true],
    ['download' => true],
    ['source' => 'https://docs.example/?code=example'],
    ['url' => 'https://www.example/#access_token=example'],
    ['url' => 'https://docs.example/b'],
    ['url' => 'http://www.example/'],
    ['url' => 'https://' . str_repeat('x', 40) . '.example/'],
] as $change) {
    same(null, $preview->webKitLinkPair([...$pairOffer, ...$change]), 'no implicit navigation for exceptional offers');
}
$preview->linkOffer = [...$offer, 'sequence' => 8];
$preview->reviewLink($offer, 'dismiss');
same(8, $preview->linkOffer['sequence'] ?? null, 'an identical later offer is not consumed');
$ui->closeMenu();
$preview->linkOffer = [...$offer, 'url' => 'https://' . str_repeat('a', 48) . '.invalid/'];
$settle();
$tap('Open Link');
check(
    !in_array('Open', $ui->menuLabels() ?? [], true) && !in_array('Open in New Tab', $ui->menuLabels() ?? [], true),
    'long host requires full address review',
);
check($ui->chooseMenuItem('Dismiss'), 'dismiss action');
App::dispatch();
$settle();
check($preview->linkOffer === null && count($tabs->items) === 1, 'dismiss without a new tab');
$tap('Address');
check($preview->addressPanelVisible(), 'sidebar opens the shared address editor');
$checkKeyboard = static function () use ($ui): void {
    $field = $ui->focused()?->edit;
    same(
        [10, 1, 0, 0, null, 1],
        MyPHP\Platform\iOS\Window::keyboardTraits($field),
        'focused address editor requests UIKit web search, Go, no capitalization or correction',
    );
};
$checkKeyboard();
$ui->type('https://example.invalid/AbC?q=');
$ui->compose('zhong', 5);
$settle();
$ui->compose('zhongwen', 8);
$settle();
check($preview->addressPanelVisible() && !$preview->showError, 'preedit does not submit the address');
$ui->type('中文');
$settle();
same('https://example.invalid/AbC?q=中文', $preview->address, 'case-sensitive path and search terms stay intact');
$ui->enter();
App::dispatch();
$settle();
check(
    $preview->showError && $preview->error === WebKitPreview::LOCAL_ONLY,
    'address submission reports the native navigation gate',
);
$preview->showError = false;
$settle();
$tap('New Tab');
same(['tab-1', 'tab-2'], array_keys($tabs->items), 'toolbar adds a tab in the shared browser model');
same('tab-2', $tabs->selection, 'new tab selected');
$rows = [];
$collectRows = static function (MyPHP\UI\Node $node) use (&$collectRows, &$rows): void {
    if ($node->role === MyPHP\UI\Role::TREE_ITEM) {
        $rows[] = $node;
        return;
    }
    foreach ($node->kids as $child) {
        $collectRows($child);
    }
};
$collectRows($ui->root);
same(2, count($rows), 'two tagged tab rows');
foreach ([500, 500] as $index => $weight) {
    $row = $rows[$index];
    $text = $ui->byText('Preview ' . ($index + 1), $row);
    same([13.0, $weight], [$text?->ts?->size, $text?->ts?->weight], "touch row typography $index");
    same(36.0, $ui->rect($row)[3], "desktop row height $index");
}
unset($rows, $collectRows, $row, $text);
$letters = str_split($ui->rt->commandLetters());
sort($letters);
same(['f', 'l', 'r', 't', 'w'], $letters, 'the shared preview advertises just its five command letters');
$ui->input->push(['key', 'l', -1, \MyPHP\UI\Key::COMMAND, false]);
$ui->frame();
App::dispatch();
check($preview->commandPalette->opening, 'Cmd-L schedules the palette on the next turn');
App::dispatch();
$settle();
$checkKeyboard();
check(
    $preview->commandPalette->isVisible && in_array('tab-1', array_column($preview->addressSuggestions(), 'id'), true),
    'palette offers existing local tabs',
);
$preview->chooseAddressSuggestion('tab-1');
$settle();
same('tab-1', $tabs->selection, 'shared command palette chooses a local page');
$tap('Preview 2');
same('tab-2', $tabs->selection, 'ordinary row restores second selection');
$before = $tabs->items;
$preview->openTab('https://example.invalid/', true);
$preview->showError = false;
$preview->openTab('https://example.com/');
check(
    $preview->showError && $preview->error === WebKitPreview::LOCAL_ONLY && $tabs->items === $before,
    'the framework HTTPS probe origin has no exception in the browser',
);
foreach (['127.0.0.1', '[::1]', 'localhost'] as $host) {
    $preview->showError = false;
    $preview->address = "https://$host/";
    $preview->navigate();
    check(
        $preview->showError && $preview->error === WebKitPreview::LOCAL_ONLY && $tabs->items === $before,
        "no address-bar exception for $host",
    );
}
$preview->loadInSelectedTab('https://example.invalid/');
$preview->openNewTabInSplit('https://example.invalid/');
$preview->openPeek('https://example.invalid/');
$preview->showLinkPreview('https://example.invalid/');
$preview->address = 'example search';
$preview->navigate();
App::dispatch();
same($before, $tabs->items, 'no typed, search, background or split URL is added or committed');
check($preview->peek === null && $preview->linkPreview === null && !$preview->isSplit(), 'no secondary web surface');
check(
    !$preview->openExtensionPopup('not-installed') && !$preview->canInstallWebStoreExtension(),
    'extension UI unavailable',
);
$preview->runLookItUp('example search');
$preview->updateFilterLists();
check(
    !$preview->lookupLoading && !$preview->filterLists->updating,
    'preview does not launch web lookups or filter downloads',
);
check(!$preview->unloadTab($tabs->selection), 'no unload of a fixture without a restorable URL');
$preview->showError = false;
$settle();
[$ui->w, $ui->h] = [1376, 1032];
$settle();
check($ui->byLabel('Hide Sidebar') !== null, 'regular landscape stays a split');
$checkDock();
same('tab-2', $tabs->selection, 'rotation preserves selection');
$ui->clickLabel('Hide Sidebar');
$ui->frame(2);
$now += 125_000_000;
$ui->frame(2);
$midX = $ui->middle($ui->byLabel('Actions'))[0];
check($midX > -30 && $midX < 230, 'dock slides with the sidebar at 125 ms');
$settle();
[$ui->w, $ui->h] = [1032, 1376];
$settle();
check($ui->byLabel('Show Sidebar') !== null, 'rotation preserves sidebar preference');
// The sidebar slides offscreen without destroying its tree.
$actions = $ui->byLabel('Actions');
check($actions === null || $ui->middle($actions)[0] < 0, 'dock slides out with the hidden sidebar');
$tap('Show Sidebar');
$checkDock();
check($ui->byLabel('Hide Sidebar') !== null, 'built-in toggle reopens sidebar');
$tap('Preview 1');
same('tab-1', $tabs->selection, 'sidebar selects an existing tab');
foreach ([[820, 499, false], [820, 500, true], [599, 820, false], [600, 820, true]] as [$width, $height, $split]) {
    [$ui->w, $ui->h] = [$width, $height];
    $settle();
    same($split, $ui->byLabel('Hide Sidebar') !== null, 'the workspace follows the split environment on either axis');
    same($split, $ui->byLabel('Reload') !== null, 'commands follow the visible column, not orientation');
    same('tab-1', $tabs->selection, 'class transitions preserve the selected tab');
}
[$ui->w, $ui->h] = [480, 800];
$settle();
check($ui->byLabel('Back') !== null && $ui->byLabel('Hide Sidebar') === null, 'compact resize pushes detail');
check($ui->byLabel('More') !== null && $ui->byLabel('Reload') === null, 'stack groups web commands, not Back');
check($ui->rect($ui->byLabel('Back'))[2] >= 44, 'stack Back has a full target');
$tap('Address');
$checkKeyboard();
$panel = $ui->byLabel('Address Search Panel');
check(
    $panel !== null && ($rect = $ui->rect($panel))[0] >= 0 && ($rect[0] + $rect[2]) <= $ui->w,
    'compact palette fits without reserving the hidden sidebar',
);
$preview->dismissAddress();
$settle();
$tap('Back');
same('', $tabs->selection, 'compact Back clears selection without passing null into BrowserTabs');
same(2, count($tabs->items), 'Back does not close tabs');
check($ui->byLabel('Library') !== null && $ui->byLabel('Actions') !== null, 'compact list keeps its dock');
$compactList = static function (MyPHP\UI\Node $node) use (&$compactList, $ui): ?MyPHP\UI\Node {
    if ($node->scroll !== null && $ui->byLabel('Preview 1', $node) !== null) {
        return $node;
    }
    foreach ($node->kids as $child) {
        if (($list = $compactList($child)) !== null) {
            return $list;
        }
    }
    return null;
};
$list = $compactList($ui->root);
check($list !== null && $list->color === null, 'compact tab list leaves the shared Space background visible');
$group = array_find($list->kids, static fn($node) => $node->role === MyPHP\UI\Role::GROUP);
$card = $group->kids[0];
check($card->color === null && $ui->rect($card)[2] === $ui->rect($list)[2], 'no opaque inset card behind compact tabs');
$compactList = null;
$tap('Preview 1');
same('tab-1', $tabs->selection, 'compact tagged row pushes its detail');
$tap('Close Tab');
same(['tab-2'], array_keys($tabs->items), 'close only the selected tab');
same('tab-2', $tabs->selection, 'closing selects adjacent tab');
$tap('Close Tab');
same([], $tabs->items, 'compact detail closes last tab');
check($ui->byLabel('New Tab') !== null, 'empty compact list still offers New Tab');
[$ui->w, $ui->h] = [820, 420];
$settle();
check($ui->byLabel('Hide Sidebar') === null && $ui->byLabel('New Tab') !== null, 'short touch window stays compact');
$tap('New Tab');
same('tab-3', $tabs->selection, 'new tabs do not recycle IDs');
[$ui->w, $ui->h] = [1032, 1376];
$settle();
same('tab-3', $tabs->selection, 'widening shows the active tab');
$tap('Close Tab');
same(null, $tabs->active(), 'empty regular split has no active document');
$ui->rt->accessibilityOn();
$ui->hover(...$ui->middle($ui->byLabel('New Tab')));
$settle();
check($preview->newTabHovered && $ui->byText('⌘T') !== null, 'pointer hover adds the shortcut hint');
check(
    array_any(
        $ui->rt->accessTree->nodes,
        static fn($node) => $node->role === MyPHP\UI\Role::BUTTON && $node->label === 'New Tab',
    ),
    'the shortcut hint never changes the accessible action name',
);
$ui->hover(710, 230);
$settle();
$tap('New Tab');
$personal = $preview->spaces->selection;
$work = $preview->spaces->create('Work', null);
$spaceMark = static function (string $space) use ($ui): \MyPHP\UI\Node {
    $todo = [$ui->root];
    while ($todo !== []) {
        $node = array_pop($todo);
        if ($node->key === 'space-mark-' . $space) {
            return $node;
        }
        array_push($todo, ...$node->kids);
    }
    throw new RuntimeException('Missing Space mark');
};
// Geometry follows the window's control metrics, not the device name.
$normal = $ui->theme;
$ui->theme = clone $normal;
$ui->theme->controlHeight = 48.0;
$settle();
same([48.0, 48.0], array_slice($ui->rect($spaceMark($personal)), 2), 'Space targets follow the window theme');
$ui->theme = $normal;
$settle();
same([44.0, 44.0], array_slice($ui->rect($spaceMark($personal)), 2), 'the normal dock metrics return');
// The outer hit area does not move. Its child is the glyph.
$markScale = static fn(string $space): float => $spaceMark($space)->kids[0]->poseM->a;
$settle();
same([1.0, 0.75], [$markScale($personal), $markScale($work)], 'active and resting Space marks');
$preview->switchSpace($work);
$ui->frame(2);
$now += 90_000_000;
$ui->frame(2);
check(
    abs($markScale($personal) - 0.875) < 0.01 && abs($markScale($work) - 0.875) < 0.01,
    'Space marks cross at the midpoint, without moving hit targets',
);
$settle();
same([0.75, 1.0], [$markScale($personal), $markScale($work)], 'Space switch settles');
same('', $tabs->selection, 'switching to an empty space clears selection');
$tap('New Tab');
same($work, $tabs->active()['spaceId'], 'new local page belongs to the selected space');
$ui->rt->reduceMotion = true;
$preview->switchSpace($personal);
$ui->frame(2);
same([1.0, 0.75], [$markScale($personal), $markScale($work)], 'Reduce Motion snaps to the new Space');
$ui->rt->reduceMotion = false;
$settle();
same('tab-4', $tabs->selection, 'switching back restores the personal tab');
$overflow = [];
foreach (range(1, 4) as $i) {
    $overflow[] = $preview->spaces->create("Overflow $i", null);
}
$last = $overflow[3];
$preview->switchSpace($last);
$settle();
$visible = static function (string $id) use ($ui, $spaceMark): bool {
    [$x, $y] = $ui->middle($spaceMark($id));
    $left = $ui->middle($ui->byLabel('Library'))[0];
    $right = $ui->middle($ui->byLabel('Actions'))[0];
    return $x >= ($left + 44) && $x <= ($right - 44) && $ui->rt->pressTarget($x, $y) !== null;
};
check($visible($last) && !$visible($personal), 'enter overflow with the selected Space fully visible');
$center = static fn(string $id): float => $ui->middle($spaceMark($id))[0];
same(
    $ui->middle($ui->byLabel('Library'))[0] + $ui->middle($ui->byLabel('Actions'))[0],
    $center($last) + $center($overflow[1]),
    'three complete, centered Space targets fit between the dock controls',
);
$preview->moveCurrentSpace($last, $personal);
$settle();
check($visible($last) && !$visible($overflow[2]), 'moving the active Space reveals its new slot');
$preview->switchSpace($overflow[2]);
$settle();
check($visible($overflow[2]) && !$visible($last), 'selecting the far edge reveals it');
$preview->switchSpace($personal);
foreach ($overflow as $id) {
    $preview->removeConfirmedSpace($id);
}
$settle();
check($visible($personal) && $visible($work), 'the short strip returns without a stale offset');
$preview->openNewTabInSplit();
check($preview->isSplit(), 'split uses two local tabs');
$preview->exitSplit();
$tap('Library');
check(
    $preview->libraryVisible && $ui->byText('History') !== null && $ui->byText('Downloads') !== null,
    'real library opens',
);
$preview->selectLibraryTab('spaces');
foreach ([[375, 760], [375, 340], [1032, 1376]] as [$ui->w, $ui->h]) {
    $settle();
    same('spaces', $preview->libraryTab, 'Library selection survives resizing');
    [$backX, $backY, $backW, $backH] = $ui->rect($ui->byLabel('Back'));
    check(
        $backX >= 0 && $backY >= 0 && ($backY + $backH) <= $ui->h && $backW >= 44 && $backH >= 44,
        "Library Back remains reachable in $ui->w by $ui->h",
    );
}
$tap('Back');
check(!$preview->libraryVisible, 'library Back returns to the workspace');
$preview->openThemeEditor();
$draft = $preview->themeDraft;
foreach ([[375, 760], [640, 360], [375, 480], [1032, 1376]] as [$ui->w, $ui->h]) {
    $settle();
    same($draft, $preview->themeDraft, 'one theme draft survives window changes');
    foreach (['Reset', 'Done'] as $label) {
        [$x, $y, $w, $h] = $ui->rect($ui->byLabel($label));
        check(
            $x >= 0 && $y >= 0 && ($x + $w) <= $ui->w && ($y + $h) <= $ui->h,
            "Theme $label is within $ui->w by $ui->h at $x,$y ($w x $h)",
        );
    }
}
$tap('Done');
check(!$preview->themeEditorVisible, 'Done closes the resized theme editor');
[$ui->w, $ui->h] = [640, 360];
$preview->openThemeEditor();
$settle();
[$x, $y] = $ui->middle($ui->byLabel('Done'));
$ui->click(160, $y);
$settle();
check($preview->themeEditorVisible, 'the space between footer actions does not dismiss the card');
$tap('Done');
check(!$preview->themeEditorVisible, 'the fixed footer is interactive in a short window');
[$ui->w, $ui->h] = [1032, 1376];
$settle();
$settle();
for ($i = 0; $i < WebKitPreview::TAB_LIMIT; ++$i) {
    $preview->openTab();
}
same(WebKitPreview::TAB_LIMIT, count($tabs->items), 'fixture limit applies to direct opens');
$tabs->update($tabs->selection, ['customTitle' => 'Last touch row']);
$settle();
[, $y] = $ui->middle($ui->byText('Last touch row'));
$ui->press(92, $y);
check(!$ui->rt->isDraggingControl(), 'scrolling over a tab title cannot drag the tab');
$ui->rt->cancelTouchPress();
$ui->release(92, $y);
$ui->press(216, $y);
check($ui->rt->isDraggingControl(), 'the trailing grip alone can start a tab drag');
$ui->rt->cancelTouchPress();
$ui->release(216, $y);
same(null, $preview->draggingRowId, 'pressing the handle without moving leaves no drag');
$tabOrder = static fn() => array_column($preview->shownOrdinaryOutline(), 'key');
$order = $tabOrder();
$source = $tabs->selection;
$ui->press(216, $y);
$ui->drag(216, $y - 38);
$ui->release(216, $y - 38);
$settle();
same('tab:' . $source, $tabOrder()[count($order) - 2], 'grip swaps two rows on lift');
same($source, $tabs->selection, 'reordering keeps selection');
$preview->dragTabGrip($source, false, 0, 38, false);
$preview->dragTabGrip($source, false, 0, 38, true);
same($order, $tabOrder(), 'one touch row down restores order');
$preview->dragTabGrip($source, false, 0, -38, false, 18);
$preview->dragTabGrip($source, false, 0, -38, true, 18 - 76);
same('tab:' . $source, $tabOrder()[count($order) - 4], 'edge scrolling adds two rows to the one-row movement');
$preview->dragTabGrip($source, false, 0, 38, false, 18);
$preview->dragTabGrip($source, false, 0, 38, true, 18 + 76);
same($order, $tabOrder(), 'scrolling back to the lower edge restores order');
$preview->dragTabGrip($source, false, 0, -38, false);
$preview->dragTabGrip($source, false, 100, -38, true);
same($order, $tabOrder(), 'release over the web page cancels a grip');
$preview->dragTabGrip($source, false, 0, -38, false);
$preview->cancelDrag();
$preview->dragTabGrip($source, false, 0, -38, true);
same($order, $tabOrder(), 'a cancelled grip cannot commit on a stale lift');
$preview->closeTab($tabs->selection);
same(WebKitPreview::TAB_LIMIT - 1, count($tabs->items), 'closing last row removes only that tab');
same(
    array_last($preview->visibleTabs())['id'],
    $tabs->selection,
    'closing last row selects previous tab in this Space',
);
same($personal, $tabs->active()['spaceId'], 'a reordered close cannot jump to another Space');
check(!class_exists(MyPHP\Plugins\Chromium\Runtime::class, false), 'no CEF runtime on workspace path');
check(!class_exists(MyPHP\Plugins\Chromium\Profile::class, false), 'WebKit session never loads Chromium profiles');
// A real Close tap rebuilds more than once. The replaced pass must not need cyclic GC.
(static function (): void {
    $state = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
    for ($i = 0; $i < WebKitPreview::TAB_LIMIT; ++$i) {
        $state->openTab();
    }
    $view = Content::file(__DIR__ . '/../view.php', $state)->view;
    $passes = [];
    $screen = new Headless(
        static function (MyPHP\UI\Context $context) use ($view, &$passes): void {
            $passes[] = WeakReference::create($context);
            $view($context);
        },
        1032,
        1376,
    );
    $screen->rt->touch = true;
    $screen->theme = MyPHP\UI\Theme::phone(false);
    $screen->frame(3);
    gc_collect_cycles();
    $passes = [];
    $screen->clickLabel('Close Tab');
    App::dispatch();
    $screen->frame(2);
    same(WebKitPreview::TAB_LIMIT - 1, count($state->tabs->items), 'touch close removed one page');
    check(count($passes) > 4, 'close triggered a replacement pass');
    array_pop($passes);
    check(
        array_all($passes, static fn(WeakReference $r) => $r->get() === null),
        'close released intermediate trees immediately',
    );
})();
// Separate reachable PHP objects from pending cycles and allocator capacity. No engine or network.
if (getenv('AGC_BENCH_TAB_HEAP') === '1') {
    (static function (): void {
        $state = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
        $view = Content::file(__DIR__ . '/../view.php', $state)->view;
        $passes = [];
        $screen = new Headless(
            static function (MyPHP\UI\Context $context) use ($view, &$passes): void {
                $passes[] = WeakReference::create($context);
                $view($context);
            },
            1032,
            1376,
        );
        $screen->rt->touch = true;
        $screen->rt->accessibilityOn();
        $screen->paints = true;
        $screen->theme = MyPHP\UI\Theme::phone(false);
        $state->openTab();
        $first = $state->tabs->selection;
        for ($round = 0; $round <= 25; ++$round) {
            for ($i = 1; $i < 12; ++$i) {
                $state->openTab();
                $state->tabs->commit($state->tabs->selection, $i % 2 ? 'https://example.org/' : 'https://example.com/');
                App::dispatch();
                $screen->frame();
            }
            $state->overviewVisible = true;
            $screen->frame();
            $state->overviewVisible = false;
            $screen->frame();
            for ($i = 1; $i < 12; ++$i) {
                $screen->clickLabel('Close Tab');
                App::dispatch();
                $screen->frame();
            }
            same([$first], array_keys($state->tabs->items), "heap round $round leaves only the original");
            array_pop($passes);
            $old = static fn(WeakReference $ref) => $ref->get() !== null;
            $pending = count(array_filter($passes, $old));
            same(0, $pending, "heap round $round releases hidden lists before GC");
            $before = memory_get_usage();
            $collected = gc_collect_cycles();
            same(0, count(array_filter($passes, $old)), "heap round $round retains no replaced contexts after GC");
            $passes = [];
            printf(
                "Tab heap %d: before=%d collected=%d pendingContexts=%d live=%d reserved=%d\n",
                $round,
                $before,
                $collected,
                $pending,
                memory_get_usage(),
                memory_get_usage(true),
            );
        }
    })();
}
// Public Page callback wiring, including the browser's weak owner, without an FFI host.
$window = new ReflectionClass(MyPHP\Window::class)->newInstanceWithoutConstructor();
$regular = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
$regular->openTab();
$regular->tabs->titleChanged('tab-1', 'Regular only');
$workspace = new Headless(Content::file(__DIR__ . '/../view.php', $regular)->view, 1032, 1376);
$workspace->rt->touch = true;
$workspace->theme = MyPHP\UI\Theme::phone(false);
$workspace->rt->clock = $ui->rt->clock;
$workspace->frame(3);
$regular->tabs->commit('tab-1', 'https://example.com/');
Device::setType(DeviceType::Desktop);
try {
    $workspace->frame(3);
    check($workspace->byLabel('Add to Favorites') !== null, 'the touch window keeps its action on a desktop host');
} finally {
    Device::setType(DeviceType::Pad);
}
$workspace->clickLabel('Add to Favorites');
$regular->tabs->commit('tab-1', 'https://example.org/');
App::dispatch();
$workspace->frame(3);
same([], $regular->profileFavorites(), 'navigation before deferred Add cannot save the wrong address');
// UIKit releases its pointer before the drag end callback. Use the last translation,
// and reject a different document even if its tab ID survived.
$drop = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
$drop->openTab();
$drop->tabs->commit('tab-1', 'https://example.com/');
$drop->window = new ReflectionClass(MyPHP\Window::class)->newInstanceWithoutConstructor();
new ReflectionProperty($drop->window, 'runtime')->setValue($drop->window, $workspace->rt);
$drop->recordDropRect('address-bar', [8, 84, 244, 44]);
$drop->recordDropRect('space-title', [8, 253, 244, 36]);
$pointer = $workspace->rt->input;
foreach ([true, false] as $stale) {
    $pointer->mouseDown = true;
    $pointer->mouseX = 211;
    $pointer->mouseY = 374;
    $drop->dragTabGrip('tab-1', false, -5, -15, false);
    if ($stale) {
        $drop->tabs->commit('tab-1', 'https://example.org/');
    }
    $pointer->mouseDown = false;
    $pointer->mouseX = $pointer->mouseY = -1;
    $drop->dragTabGrip('tab-1', false, -86, -199, true);
    same(
        $stale ? [] : ['https://example.org/'],
        array_column($drop->profileFavorites(), 'url'),
        'drop saves only the dragged document',
    );
}
$drop->window = null;
$tiles = [];
foreach (range(1, 5) as $i) {
    $tiles[] = $regular->saved->create($regular->spaces->selection, 'favorite', "https://example.com/$i", "Tile $i");
}
$workspace->frame(3);
$tilePoint = $workspace->middle($workspace->byLabel('Tile 1'));
$workspace->hover(...$tilePoint);
$workspace->frame(2);
same($tiles[0], $regular->hoveredFavorite, 'a pointer highlights a favorite in a touch window');
$workspace->hover(700, 200);
$workspace->frame(2);
same(null, $regular->hoveredFavorite, 'leaving the grid clears the pointer highlight');
$beforeOpening = $regular->tabs->items;
$previousID = $regular->tabs->selection;
$regular->openSaved($tiles[0]);
same(WebKitPreview::LOCAL_ONLY, $regular->error, 'an offline preview cannot reopen a saved site');
$regular->showError = false;
$regular->tabs->selection = $regular->savedTag($tiles[0]);
$regular->selectionChanged(true);
same($previousID, $regular->tabs->selection, 'a rejected saved tag keeps the previous page');
$regular->showError = false;
$regular->duplicateSaved($tiles[0]);
$regular->splitWithSaved($tiles[0]);
same($beforeOpening, $regular->tabs->items, 'saved copies and splits cannot bypass the offline gate');
check(!$regular->isSplit(), 'a rejected saved website cannot start a split');
$regular->showError = false;
$tileOrder = static fn() => array_column($regular->profileFavorites(), 'savedId');
same([4, 63.0], BrowserState::favoriteGridMetrics(5, 244), 'desktop and touch share a four-column pitch');
same([3, 60.0], BrowserState::favoriteGridMetrics(5, 172), 'narrow favorites reflow without smaller hit targets');
$regular->dragFavoriteTile($tiles[0], 4, 63, 0, 56, false);
$regular->dragFavoriteTile($tiles[0], 3, 60, 0, 56, true);
same($tiles, $tileOrder(), 'a resize cannot reinterpret a pending favorite drop in a different row');
$regular->dragFavoriteTile($tiles[0], 4, 63, 63, 0, false);
$regular->dragFavoriteTile($tiles[0], 4, 75, 63, 0, false);
$regular->dragFavoriteTile($tiles[0], 4, 63, 63, 0, false);
$regular->dragFavoriteTile($tiles[0], 4, 63, 63, 0, true);
same($tiles, $tileOrder(), 'a width change invalidates the grip even at the same column count');
same(null, $regular->draggingRowId, 'a rejected drop clears the preview');
$regular->dragFavoriteTile($tiles[0], 4, 63, 0, 56, false);
same($tiles, $tileOrder(), 'the live preview does not write the order');
same(
    $tiles[0],
    $regular->favoriteGridItems($regular->profileFavorites())[4]['id'],
    'a single source tile previews in row two',
);
$regular->dragFavoriteTile($tiles[0], 4, 63, 0, 56, true);
same([...array_slice($tiles, 1), $tiles[0]], $tileOrder(), 'a vertical drag keeps the Favorite in the grid');
$regular->dragFavoriteTile($tiles[0], 4, 63, 0, -56, false);
$regular->dragFavoriteTile($tiles[0], 4, 63, 0, -56, true);
same($tiles, $tileOrder(), 'returning the tile to the first cell reverses the move');
$regular->dragFavoriteTile($tiles[3], 4, 63, 63, 0, false);
$regular->dragFavoriteTile($tiles[3], 4, 63, 63, 0, true);
same($tiles, $tileOrder(), 'dragging past the right edge does not wrap to the next row');
$regular->dragFavoriteTile($tiles[0], 4, 63, 63, 0, false);
$regular->removeSaved(array_pop($tiles));
$regular->dragFavoriteTile($tiles[0], 4, 63, 63, 0, true);
same($tiles, $tileOrder(), 'a changed grid rejects stale drops');
foreach (range(5, 13) as $i) {
    $tiles[] = $regular->saved->create($regular->spaces->selection, 'favorite', "https://example.com/$i", "Tile $i");
}
$workspace->frame(4);
$topTile = $workspace->rect($workspace->byLabel('Tile 1'));
$thirdRow = $workspace->rect($workspace->byLabel('Tile 9'));
same(
    [55.0, 48.0, 112.0],
    [$topTile[2], $topTile[3], $thirdRow[1] - $topTile[1]],
    'overflow retains grid pitch and width',
);
same(
    4.0,
    \AgcBrowser\BrowserSidebarDrag::row($regular, $tiles[0], true)->minimumDistance,
    'pointer rows retain their original drag threshold',
);
same(
    6.0,
    \AgcBrowser\BrowserSidebarDrag::row($regular, $tiles[0], true, grip: true)->minimumDistance,
    'a grip reserves tap slop',
);
$regular->dropFavoriteTile(['source' => $tiles[0], 'url' => 'https://example.com'], $tiles[1]);
same($tiles, $tileOrder(), 'a URL without the local lift snapshot cannot reorder a tile');
$payload = ['source' => $tiles[0], 'order' => $tiles];
$regular->dropFavoriteTile($payload, $tiles[12]);
same([...array_slice($tiles, 1), $tiles[0]], $tileOrder(), 'a held local drag can land in the final row');
$regular->dropFavoriteTile($payload, $tiles[3]);
same([...array_slice($tiles, 1), $tiles[0]], $tileOrder(), 'a stale local drop cannot undo a newer order');
$regular->dropFavoriteTile(['order' => $tileOrder(), 'source' => $tiles[0]], $tiles[1]);
same($tiles, $tileOrder(), 'the newly visible tile can move back to the first slot');
$regular->dropFavoriteTile(['source' => 'gone', 'order' => $tiles], $tiles[2]);
$regular->dropFavoriteTile($payload, 'gone');
same($tiles, $tileOrder(), 'an absent source or target cannot move a tile');
foreach (range(14, 81) as $i) {
    $tiles[] = $regular->saved->create($regular->spaces->selection, 'favorite', "https://example.com/$i", "Tile $i");
}
$workspace->frame(6);
check(
    $workspace->byLabel('Tile 12') !== null
    && $workspace->byLabel('Tile 21') === null
    && $workspace->byLabel('Tile 81') === null,
    'after layout a three-row dock does not render the full height of the iPad',
);
if (getenv('AGC_BENCH_FAVORITES') === '1') {
    $times = [];
    for ($i = 0; $i < 100; $i++) {
        $start = hrtime(true);
        $workspace->wheel(32, $topTile[1] + 58, 0, ($i % 40) < 20 ? -16 : 16);
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    printf("81 Favorites, 100 scrolling frames: median %.2f ms, p95 %.2f ms\n", $times[50], $times[94]);
}
foreach ($tiles as $id) {
    $regular->removeSaved($id);
}
$folder = $regular->createFolder(title: 'Reading');
$pin = $regular->saved->create($regular->spaces->selection, 'pinned', 'https://example.com/', 'Site');
$workspace->frame(3);
$header = $workspace->byLabel('Reading');
same(36.0, $workspace->rect($header)[3], 'a folder header has the same height as its child');
$regular->dragTabGrip($pin, true, 0, -38, false);
same($folder, $regular->dropTargetFolderId, 'the middle of the folder previews a pin drop');
same(null, $regular->saved->get($pin)->parentId, 'the hover does not mutate pinned ownership');
$regular->dragTabGrip($pin, true, 0, -38, true);
same($folder, $regular->saved->get($pin)->parentId, 'lifting over the header moves the pin inside');
$regular->dragTabGrip($folder, true, 0, 38, false);
$regular->dragTabGrip($folder, true, 0, 38, true);
same(null, $regular->saved->get($folder)->parentId, 'dragging a folder over its own child is rejected');
$regular->toggleFolder($folder, false);
same(1, count($regular->shownPinnedOutline()), 'collapsed folder hides its pin');
$inner = $regular->createFolder($folder, title: 'Draft');
check($regular->saved->get($folder)->open, 'creating inside a closed folder reveals its new child');
$regular->startRename($inner, 'Draft');
$regular->renameDraft = 'Never stored';
$regular->cancelRename();
same('Draft', $regular->saved->get($inner)->title, 'cancelling a child rename preserves its name');
$regular->startRename($inner, 'Draft');
$regular->renameDraft = '  阅读  ';
$regular->commitRename();
same('阅读', $regular->saved->get($inner)->title, 'rename trims the child name without touching its parent');
same('Reading', $regular->saved->get($folder)->title, 'parent title is unchanged');
$regular->toggleFolder($inner, false);
$regular->toggleFolder($folder, false);
$regular->toggleFolder($folder, true);
check(!$regular->saved->get($inner)->open, 'parent disclosure preserves the independent child state');
$regular->removeSaved($folder);

$books = $regular->createFolder(title: 'Books');
$reading = $regular->createFolder(title: 'Reading');
$site = $regular->saved->create(
    $regular->spaces->selection,
    'pinned',
    'https://example.com/',
    'Site',
    parentId: $reading,
);
$regular->toggleFolder($books, false);
$regular->dragTabGrip($reading, true, 0, -38, false);
same($books, $regular->dropTargetFolderId, 'a folder grip previews a move inside a closed sibling');
$regular->dragTabGrip($reading, true, 0, -38, true);
same([$reading, $books], $regular->saved->folderChain($site), 'moving a folder preserves its pin');
check($regular->saved->get($books)->open, 'moving inside reveals the destination');
$regular->dragTabGrip($books, true, 0, 38, false);
same(null, $regular->dropTargetFolderId, 'a descendant never highlights as a parent');
$regular->dragTabGrip($books, true, 0, 38, true);
same(null, $regular->saved->get($books)->parentId, 'a folder cannot enter a child folder');
$regular->dragTabGrip($site, true, 0, -76, false);
$regular->dragTabGrip($site, true, 0, -76, true);
same([$books], $regular->saved->folderChain($site), 'a pin can move from child to parent');
$regular->dragTabGrip($site, true, 0, -90, false);
$regular->dragTabGrip($site, true, 0, -90, true);
same([], $regular->saved->folderChain($site), 'the upper edge of the parent releases the pin to the root');
$regular->removeSaved($site);
$regular->dragTabGrip($reading, true, 0, -52, false);
$regular->moveSaved($reading, 'folder', null, $books); // same visible IDs, different nesting
$regular->dragTabGrip($reading, true, 0, -52, true);
same(
    $books,
    $regular->shownPinnedOutline()[0]['row']->savedId,
    'changing depth invalidates even a visually identical drop',
);
$regular->removeSaved($reading);
$deep = $books;
foreach (range(2, 4) as $level) {
    $deep = $regular->createFolder($deep, title: "Level $level");
}
$branch = $regular->createFolder(title: 'Branch');
$leaf = $regular->createFolder($branch, title: 'Leaf');
$regular->toggleFolder($branch, false);
$regular->dragTabGrip($branch, true, 0, -38, false);
same(null, $regular->dropTargetFolderId, 'depth check includes hidden descendants');
$regular->dragTabGrip($branch, true, 0, -38, true);
same([$branch], $regular->saved->folderChain($leaf), 'an over-depth move leaves the subtree intact');
check(!$regular->showError, 'an invalid landing cancels rather than raising a save error');
$regular->dragTabGrip($branch, true, 0, -76, false);
$regular->dragTabGrip($branch, true, 0, -76, true);
same(4, $regular->saved->folderDepth($leaf), 'a five-level tree remains valid');
$beforeDeletion = $regular->saved->subtree($books);
$regular->requestFolderRemoval($books);
same($beforeDeletion, $regular->saved->subtree($books), 'without a confirmation window the entire folder stays intact');
$regular->requestFolderRemoval($leaf);
check(!isset($regular->saved->items[$leaf]), 'an empty folder still deletes in one step');
$regular->removeSaved($books);
$workspace->frame(3);
$workspace->clickLabel('Actions');
$workspace->frame(3);
check(
    $workspace->byLabel('Private Browsing') === null && $workspace->byLabel('Settings') === null,
    'desktop create menu has no tablet-only controls',
);
$panel = array_find($workspace->root->kids, static fn($n) => $n->role === \MyPHP\UI\Role::POPUP);
same([230.0, 280.0], array_slice($workspace->rect($panel), 2), 'create content sets the complete popover size');
same(214.0, $workspace->rect($workspace->byLabel('New Folder'))[2], 'the 230 pt create panel has two 8 pt insets');
$menuY = static fn(string $title) => $workspace->middle($workspace->byLabel($title))[1];
same(40.0, $menuY('New Folder') - $menuY('New Space'), 'Arc Create group retains 40 pt rows');
same(52.0, $menuY('New Easel') - $menuY('New Folder'), 'first separator takes the same 12 pt as on Mac');
same(52.0, $menuY('New Split') - $menuY('New Boost'), 'second group has the same inset rule');
$regular->createMenuVisible = false;
$workspace->frame(4);
$workspace->clickLabel('More');
$workspace->frame(3);
check($regular->moreMenuVisible && !$regular->canUsePadCommands(), 'the tools popover owns command routing');
check($workspace->byLabel('New Folder') === null, 'tools do not duplicate creation rows');
$workspace->clickLabel('Private Browsing');
App::dispatch();
$workspace->frame(3);
$private = new ReflectionProperty(BrowserState::class, 'privateWorkspace')->getValue($regular);
check($private !== null && $private->isPrivate() && !$regular->isPrivate(), 'private with separate state');
check($private->profiles !== $regular->profiles && $private->profiles->inMemory(), 'no regular data model');
check($regular->startPrivateBrowsing() === null && $private->startPrivateBrowsing() === null, 'no nested sessions');
$workspace->frame(4);
check(
    $workspace->byLabel('Regular only') === null && $workspace->byLabel('Close Private Tabs') !== null,
    'one shared sidebar shows only private tabs',
);
$private->openTab();
$private->address = 'private draft';
[$workspace->w, $workspace->h] = [480, 800];
$workspace->frame(2);
$now += 300_000_000;
$workspace->frame(2);
check($workspace->byLabel('Back') !== null, 'private compact detail');
$workspace->clickLabel('Back');
App::dispatch();
same('', $private->tabs->selection, 'private compact Back clears only its own selection');
$workspace->frame(2);
$now += 300_000_000;
$workspace->frame(2);
check(
    $workspace->byLabel('Close Private Tabs') !== null && $workspace->byLabel('Regular only') === null,
    'compact exit while private',
);
[$workspace->w, $workspace->h] = [1032, 1376];
$workspace->frame(3);
$workspace->clickLabel('Close Private Tabs');
App::dispatch();
$workspace->frame(4);
check(
    $regular->canStartPrivateBrowsing() && $workspace->byLabel('Regular only') !== null,
    'sidebar action returns to original tab',
);
same([[], '', null], [$private->tabs->items, $private->address, $private->window], 'clear all private tabs and draft');
$next = $regular->startPrivateBrowsing();
$private->endPrivateBrowsing();
$private->openTab();
check(!$regular->canStartPrivateBrowsing() && $private->tabs->items === [], 'stale exit cannot close replacement');
$next->closeTab('tab-1');
check($regular->canStartPrivateBrowsing(), 'last private close ends session');
$active = $regular->startPrivateBrowsing();
$regular->windowClosed();
check($active->tabs->items === [] && !$regular->canStartPrivateBrowsing(), 'host close retires private workspace');

$unprepared = new WebKitPreview();
try {
    $unprepared->create($window);
    check(false, 'cannot create a native preview without compiled rules');
} catch (LogicException $error) {
    same('Preview network rules are not ready', $error->getMessage(), 'missing network filter fails closed');
}
$browser = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
$browser->openTab();
$browser->window = $window;
$wv = new ReflectionClass(MyPHP\WebView::class);
$embedded = $wv->newInstanceWithoutConstructor();
$wv->getProperty('host')->setValue($embedded, $window);
$backend = new ReflectionClass(MyPHP\Platform\iOS\Page::class);
$wk = $backend->newInstanceWithoutConstructor();
$backend->getProperty('isolated')->setValue($wk, true);
$page = new MyPHP\Page(
    $window,
    $embedded,
    0,
    0,
    new MyPHP\PageOptions(untrusted: true, devTools: MyPHP\DevTools::Disabled),
    backendPage: $wk,
);
$wv->getProperty('page')->setValue($embedded, $page);
$views = new ReflectionProperty($browser, 'views');
$views->setValue($browser, ['tab-1' => $embedded]);
new ReflectionMethod($browser, 'observePage')->invoke($browser, $embedded, 'tab-1');
($wk->onLoading)(true, false, false);
check($browser->tabs->active()['loading'], 'native loading drives the shared tab');
($wk->onCommit)('about:blank');
check(
    $browser->tabs->active()['loadCommitted'] && $browser->tabs->active()['title'] === 'Preview 1',
    'fixture commit does not reset to a desktop blank tab',
);
($wk->onTitle)('Local fixture');
same('Local fixture', $browser->tabs->active()['title'], 'title delivered to the current tab owner');
// Replay the iPad simulator's history snapshots through the native event decoder.
// Only the real WebKit probe opens the loopback pages. This workspace stays local.
$pages = $backend->getProperty('pages');
$saved = $pages->getValue();
try {
    $pages->setValue(null, [1 => $wk]);
    foreach ([
        'second page' => [false, true, false],
        'back in flight' => [true, false, true],
        'back settled' => [false, false, true],
        'forward settled' => [false, true, false],
        'reload settled' => [false, true, false],
        'back then force reload' => [false, false, true],
        'new branch' => [false, true, false],
    ] as $step => $flags) {
        MyPHP\Platform\iOS\Page::dispatch(1, true, json_encode(['state', ...$flags], JSON_THROW_ON_ERROR));
        $tab = $browser->tabs->active();
        same($flags, [$tab['loading'], $tab['back'], $tab['forward']], "shared toolbar: $step");
        same($flags, [$page->isLoading(), $page->canGoBack(), $page->canGoForward()], "native state: $step");
    }
    check($browser->activeView() === $embedded && !$browser->allowsWebNavigation(), 'history never enables URL input');
} finally {
    $pages->setValue(null, $saved);
}
// The touch detail has no desktop Edit menu. Exercise its entry with a
// mounted page, but leave real text search to the simulator fixture.
$screen = new Headless(Content::file(__DIR__ . '/../view.php', $browser)->view, 1032, 1376);
new ReflectionProperty($window, 'runtime')->setValue($window, $screen->rt);
new ReflectionProperty($window, 'native')->setValue(
    $window,
    new ReflectionClass(MyPHP\Platform\iOS\Window::class)->newInstanceWithoutConstructor(),
);
$screen->rt->touch = true;
$screen->theme = MyPHP\UI\Theme::phone(false);
$screen->frame(3);
foreach (['Back', 'Forward', 'Reload', 'Find in page', 'Close Tab'] as $label) {
    $item = $screen->byLabel($label);
    [$x, $y, $width] = $screen->rect($item);
    check($x >= 0 && ($x + $width) <= $browser->sidebarWidth && $y < 44, "$label inside the shared sidebar header");
}
foreach (['Back' => 172.0, 'Forward' => 206.0, 'Reload' => 240.0] as $label => $x) {
    // Headless measures the inner glyph, not the full native hit rectangle.
    check(abs($x - $screen->middle($screen->byLabel($label))[0]) <= 2, "$label stays in its desktop slot");
}
$first = $screen->middle($screen->byLabel('Back'))[0];
$last = $screen->middle($screen->byLabel('Reload'))[0];
check(abs((($last - $first) / 2) - 34) <= 1, 'implicit toolbar symbols keep the same navigation pitch');
$screen->clickLabel('Find in page');
App::dispatch();
$screen->frame(3);
check($browser->find->visible && $browser->find->tab === 'tab-1', 'touch toolbar opens find on current page');
foreach ([
    [1032, 1376, false],
    [1376, 1032, false],
    [600, 800, true], // two columns, narrow detail
    [480, 800, true],
    [420, 800, true],
    [360, 640, true],
    [1032, 1376, false],
] as [$width, $height, $wrapped]) {
    [$screen->w, $screen->h] = [$width, $height];
    $screen->frame(3);
    $field = null;
    $walk = static function ($node) use (&$walk, &$field): void {
        if ($node->kind === MyPHP\UI\Node::INPUT) {
            $field = $node;
        }
        foreach ($node->kids as $child) {
            $walk($child);
        }
    };
    $walk($screen->root);
    [$x, $y, $w, $h] = $screen->rect($field);
    check($x >= 0 && ($x + $w) <= $width && $w >= 160, "search field remains on screen at $width");
    $command = $screen->byLabel('Hide Sidebar') === null ? 'More' : 'Find in page';
    foreach ([$command, 'Previous Match', 'Next Match', 'Close Find'] as $label) {
        $node = $screen->byLabel($label);
        [$left, $top, $size] = $screen->rect($node);
        check($left >= 0 && ($left + $size) <= $width, "$label stays inside $width");
    }
    same($wrapped, $top >= ($y + $h), "controls wrap only when needed at $width");
}
$backend->getProperty('closed')->setValue($wk, true);
$wv->getProperty('native')->setValue(
    $embedded,
    new ReflectionClass(MyPHP\Platform\iOS\WebView::class)->newInstanceWithoutConstructor(),
);
$screen->clickLabel('Close Find');
App::dispatch();
$screen->frame(2);
check(!$browser->find->visible && $screen->byLabel('Close Find') === null, 'close dismisses the shared bar');
$backend->getProperty('closed')->setValue($wk, false);
// Error codes belong to an engine and a domain. A private URL or raw
// platform diagnostic never becomes visible or a retry destination.
$badUrl = 'https://redacted.invalid/path?private=value';
$fail = static fn(int $code, string $domain = 'NSURLErrorDomain') => ($wk->onFail)(
    $badUrl,
    $code,
    'sensitive diagnostic',
    $domain,
);
$fail(-999);
check(
    !$browser->showError && $browser->toast === null && $browser->tabs->active()['loadError'] === null,
    'silent cancellation',
);
foreach ([
    -1003 => 'hostNotFound',
    -1006 => 'hostNotFound',
    -1001 => 'noAnswer',
    -1005 => 'noAnswer',
    -1200 => 'secure',
    -1202 => 'certificate',
    -1002 => 'blocked',
    -1009 => 'offline',
] as $code => $kind) {
    $error = WebKitPreview::loadError(new MyPHP\LoadError($badUrl, $code, 'sensitive diagnostic', 'NSURLErrorDomain'));
    same($kind, $error['kind'], "URL error $code");
    check(
        $error['url'] === ''
        && $error['host'] === ''
        && !str_contains(serialize($error), 'redacted.invalid')
        && !str_contains(serialize($error), 'private=value')
        && !str_contains(serialize($error), 'sensitive'),
        'no raw failure data',
    );
}
same(
    'other',
    WebKitPreview::loadError(new MyPHP\LoadError('', -1202, '', 'OtherDomain'))['kind'],
    'no cross-domain certificate match',
);
same(
    'other',
    WebKitPreview::loadError(new MyPHP\LoadError('', -106, ''))['kind'],
    'do not interpret a Chromium code as WebKit',
);

// Unlike the tab placeholder, the native URL is empty before a first commit.
$backend->getProperty('url')->setValue($wk, '');
$fail(-1009);
$screen->frame(3);
check(
    !$browser->showError
    && !$browser->tabs->active()['showWeb']
    && $screen->byText('No internet') !== null
    && $screen->byLabel('Try Again') !== null,
    'first-load failure mounts the shared error view without an alert',
);
$fail(-999);
same('offline', $browser->tabs->active()['loadError']['kind'], 'cancellation does not erase an existing failure');
$other = $browser->tabs->add('about:blank', false, spaceId: $browser->spaces->selection);
$browser->enterSplit($other);
$browser->dismissToast();
$screen->frame(3);
check($screen->byText('No internet') !== null && $screen->byLabel('Try Again') !== null, 'split pane offers recovery');
$browser->exitSplit();
$backend->getProperty('url')->setValue($wk, 'about:blank');
($wk->onCommit)('about:blank');
$fail(-1202);
$screen->frame(3);
check(
    !$browser->showError
    && $browser->tabs->active()['loadError'] === null
    && $browser->tabs->active()['showWeb']
    && $screen->byText('Connection is not private') !== null
    && $screen->byLabel('Try Again') === null,
    'a committed document stays mounted with a nonmodal certificate notice',
);
$browser->tabs->selection = $other;
$browser->selectionChanged();
$fail(-1009);
check(
    $browser->toast === null && !$browser->showError && $browser->tabs->active()['loadError'] === null,
    'no stale notice or background alert',
);
$browser->tabs->selection = 'tab-1';
$browser->selectionChanged();
($wk->onGone)('terminated');
check(
    !$browser->showError
    && !$browser->tabs->active()['loading']
    && !$browser->tabs->active()['loadCommitted']
    && !$browser->tabs->active()['showWeb']
    && $browser->activeView() === $embedded,
    'process loss retains the tab and view, not the document or a global alert',
);
foreach ([[1032, 1376], [1376, 1032], [360, 640]] as [$width, $height]) {
    [$screen->w, $screen->h] = [$width, $height];
    $screen->frame(3);
    $retry = $screen->byLabel('Try Again');
    check($retry !== null && $screen->byText('This page isn’t working') !== null, "recovery at $width");
    [$x, $y, $w, $h] = $screen->rect($retry);
    check($x >= 0 && ($x + $w) <= $width && $y >= 0 && ($y + $h) <= $height, "retry stays visible at $width");
}
($wk->onCommit)('about:blank');
$screen->frame(3);
check(
    $browser->tabs->active()['showWeb']
    && $browser->tabs->active()['loadError'] === null
    && $screen->byLabel('Try Again') === null,
    'a fresh commit removes the retry state',
);
// Keep two real WebView identities in the shared workspace. The host is
// headless here; the Embed fixture separately checks live WebKit layouts.
$peer = $wv->newInstanceWithoutConstructor();
$wv->getProperty('host')->setValue($peer, $window);
$otherBackend = $backend->newInstanceWithoutConstructor();
$backend->getProperty('isolated')->setValue($otherBackend, true);
$otherPage = new MyPHP\Page(
    $window,
    $peer,
    0,
    0,
    new MyPHP\PageOptions(untrusted: true, devTools: MyPHP\DevTools::Disabled),
    backendPage: $otherBackend,
);
$wv->getProperty('page')->setValue($peer, $otherPage);
$views->setValue($browser, ['tab-1' => $embedded, $other => $peer]);
new ReflectionMethod($browser, 'observePage')->invoke($browser, $peer, $other);
$browser->enterSplit($other);
$browser->dismissToast();
same('tab-1', $browser->splitLastActive, 'new split remembers its initially selected page');
($otherBackend->onLoading)(true, false, false);
check(!$browser->tabs->active()['loading'] && $browser->tabs->items[$other]['loading'], 'separate load state');
($otherBackend->onCommit)('about:blank');
($otherBackend->onLoading)(false, false, false);
$placed = static function () use ($screen): array {
    $nodes = [$screen->root];
    $frames = [];
    while ($node = array_pop($nodes)) {
        if ($node->inert) {
            continue;
        }
        if ($node->webView !== null) {
            $frames[] = [$node->webView, ...$screen->rect($node)];
        }
        array_push($nodes, ...$node->kids);
    }
    usort($frames, static fn($a, $b) => $a[1] <=> $b[1]);
    return $frames;
};
$browser->resizeSplit(-50, 1000);
$browser->finishSplitResize();
foreach ([[1032, 1376], [1376, 1032], [480, 800], [360, 640], [1032, 1376]] as [$width, $height]) {
    [$screen->w, $screen->h] = [$width, $height];
    $screen->frame(4);
    $frames = $placed();
    check(count($frames) === 2 && $frames[0][0] === $embedded && $frames[1][0] === $peer, "same pair at $width");
    [[, $x, $y, $w, $h], [, $rx, $ry, $rw, $rh]] = $frames;
    check(
        $x >= 0
        && $y >= 0
        && $w > 0
        && $rw > 0
        && $h > 0
        && ($x + $w) < $rx
        && ($rx + $rw) <= $width
        && $ry === $y
        && $rh === $h
        && ($y + $h) <= $height,
        "nonoverlapping visible panes at $width",
    );
    check($browser->tabs->selection === 'tab-1' && $browser->splitFraction === 0.45, "split retained at $width");
}
($otherBackend->onMouseDown)();
same($other, $browser->tabs->selection, 'native page press activates the other half');
($wk->onMouseDown)();
same('tab-1', $browser->splitLastActive, 'second page press restores the first pane');
$browser->tabs->selection = '';
$browser->selectionChanged();
($otherBackend->onMouseDown)();
same('', $browser->tabs->selection, 'a press after Back cannot reopen the pair');
$browser->tabs->selection = 'tab-1';
$browser->selectionChanged();
$screen->input->push(['accessOn']);
$screen->frame(2);
$closeActions = array_filter(
    $screen->rt->accessTree->nodes,
    static fn($node) => $node->role === MyPHP\UI\Role::BUTTON && $node->label === 'Close Split Pane',
);
same(2, count($closeActions), 'assistive technology can address each split Close independently');
// Drag to both limits on a roomy surface, shrink the workspace, then
// recover the preferred fraction. No hand-coded device thresholds.
foreach ([0.2, 0.8] as $fraction) {
    $browser->splitFraction = $fraction;
    $browser->pageMouseDown($fraction === 0.2 ? 'tab-1' : $other);
    foreach ([1376, 800, 600, 480, 360, 320, 1376] as $width) {
        [$screen->w, $screen->h] = [$width, 800];
        $screen->frame(4);
        [[, $x, , $w], [, $rx, , $rw]] = $placed();
        $buttons = [];
        $nodes = [$screen->root];
        while ($node = array_pop($nodes)) {
            if ($node->inert) {
                continue;
            }
            if ($node->label === 'Close Split Pane') {
                $buttons[] = $screen->rect($node);
            }
            array_push($nodes, ...$node->kids);
        }
        sort($buttons);
        check(
            count($buttons) === 2
            && $buttons[0][0] >= $x
            && ($buttons[0][0] + $buttons[0][2]) <= ($x + $w)
            && $buttons[1][0] >= $rx
            && ($buttons[1][0] + $buttons[1][2]) <= ($rx + $rw)
            && $x >= 0
            && ($rx + $rw) <= $width
            && abs($rx - $x - $w - 10) < 0.1,
            "close controls and 10pt divider fit at $fraction in $width",
        );
        check(
            $browser->splitFraction === $fraction && ($width !== 1376 || abs(($w / ($w + $rw)) - $fraction) < 0.001),
            "resize preserves requested ratio $fraction in $width",
        );
    }
}
$browser->resizeSplit(-15, 290);
$browser->finishSplitResize();
same(0.8, $browser->splitFraction, 'no room to move the divider: preserve the preference');
$beforeDrag = $browser->splitLeftWidth(500);
$browser->resizeSplit(-15, 500);
$browser->finishSplitResize();
same($beforeDrag - 15, $browser->splitLeftWidth(500), 'drag starts at the visible divider, not the stored ratio');
$browser->pageMouseDown('tab-1');
$browser->splitFraction = 0.45;
$browser->swapSplitPanes();
$screen->frame(3);
check(array_column($placed(), 0) === [$peer, $embedded], 'swap moves both existing pages');
($otherBackend->onGone)('terminated');
($otherBackend->onMouseDown)();
same('tab-1', $browser->tabs->selection, 'a press cannot activate the unmounted document');
$screen->frame(3);
check(
    array_column($placed(), 0) === [$embedded] && $screen->byLabel('Try Again') !== null,
    'only failed pane unmounts',
);
foreach ([600, 360, 320] as $width) {
    $screen->w = $width;
    $screen->frame(4);
    [$retryX, , $retryWidth] = $screen->rect($screen->byLabel('Try Again'));
    check(
        $retryX >= 10 && ($retryX + $retryWidth) <= ($placed()[0][1] - 10),
        "retry remains inside failed pane at $width",
    );
}
$screen->w = 1032;
($otherBackend->onCommit)('about:blank');
$screen->frame(3);
check(array_column($placed(), 0) === [$peer, $embedded], 'recovery remounts the same pair');
// The button dispatches later: by then another tab can have taken its place.
$screen->clickLabel('Close Split Pane');
$browser->exitSplit();
$third = $browser->tabs->add('about:blank', false, spaceId: $browser->spaces->selection);
$browser->enterSplit($third);
App::dispatch();
same('tab-1', $browser->tabs->selection, 'a queued close never selects the replacement pane');
check($browser->isInSplit($third), 'a queued close cannot tear down a replacement pair');
$browser->exitSplit();
$browser->enterSplit($third);
$browser->resizeSplit(100, 1000);
$browser->finishSplitResize();
$browser->resizeSplit(50, 1000);
$browser->closeTab($third);
same(null, $browser->splitLastActive, 'closing a pane clears its last-active marker');
$browser->enterSplit($other);
$browser->resizeSplit(50, 1000);
same(0.55, $browser->splitFraction, 'a new split never inherits an interrupted resize');
$browser->exitSplit();
$views->setValue($browser, []);
($wk->onTitle)('Late result');
same('Local fixture', $browser->tabs->active()['title'], 'released view cannot mutate the tab');
Device::setType(DeviceType::Desktop);
$desktop = new Headless($view, 1100, 760);
$desktop->frame(2);
check($desktop->byLabel('Hide Sidebar') !== null && $desktop->byLabel('New Tab') !== null, 'same shell on desktop');
$preview->windowClosed();
$preview->openTab();
check(!$preview->canOpenTab() && $preview->activeView() === null, 'closed preview cannot create new pages');
Device::setType(null);
