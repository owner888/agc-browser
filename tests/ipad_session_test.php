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
$dir = sys_get_temp_dir() . '/agc-session-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$open = static function () use ($dir): BrowserState {
    $state = new BrowserState(BrowserProfiles::iPad($dir), preview: new WebKitPreview());
    $state->claimWindowRecord();
    return $state;
};
try {
    $preview = new WebKitPreview();
    $first = new BrowserState(BrowserProfiles::iPad($dir), skipOnboarding: false, preview: $preview);
    check($first->onboardingVisible && !$first->canUsePadCommands(), 'initial primary window owns onboarding');
    $welcome = new Headless(Content::file(__DIR__ . '/../view.php', $first)->view, 1032, 1376);
    $welcome->rt->touch = true;
    $welcome->frame(3);
    check($welcome->byText('Say Hi to AGC Browser') !== null, 'shared welcome');
    $first->advanceOnboarding();
    $welcome->frame(3);
    same(2, $first->onboardingStage, 'no desktop file import in the iPad sandbox');
    check($welcome->byText('Choose your search engine') !== null, 'same search choices');
    $welcome->w = 375;
    $welcome->frame(5);
    [$x, $y] = $welcome->middle($welcome->byText('Baidu'));
    check($y > $welcome->middle($welcome->byText('Google'))[1], 'narrow touch window wraps the same actions');
    $welcome->click($x, $y);
    $welcome->w = 1032;
    $welcome->frame(5);
    same('baidu', $first->searchEngine, 'engine choice survives reopening the wide row');
    $first->backOnboarding();
    same(0, $first->onboardingStage, 'back skips unsupported import too');
    $first->advanceOnboarding();
    $first->setSearchEngine('bing');
    $first->advanceOnboarding();
    $first->advanceOnboarding();
    $returned = new BrowserState(BrowserProfiles::iPad($dir), skipOnboarding: false, preview: $preview);
    check(!$returned->onboardingVisible && $returned->searchEngine === 'bing', 'one welcome and persistent engine');
    $returned->setSearchEngine('google');
    unset($welcome, $first, $returned);
    $primary = new BrowserState(BrowserProfiles::iPad($dir), preview: $preview);
    $primary->claimWindowRecord();
    $secondary = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    check(!$secondary->claimWindowRecord(), 'temporary window cannot claim the saved workspace');
    $primary->openTab();
    $secondary->openTab();
    $primary->tabs->commit('tab-1', 'https://example.com/first');
    $secondary->tabs->commit('tab-1', 'https://example.org/second');
    $model = new AgcBrowser\BrowserTabs();
    $model->acceptInEmptyWindow($primary->tabs, 'tab-1', 'scratch');
    same('tab-1', $model->selection, 'the receiving model keeps the callback ID');
    same('scratch', $model->active()['spaceId'], 'use only the destination space');
    same('tab-2', $model->add('about:blank'), 'a new tab cannot overwrite the transferred page');
    try {
        $model->acceptInEmptyWindow($primary->tabs, 'tab-1', 'scratch');
        check(false, 'never merge into a used model');
    } catch (LogicException) {
        same(2, count($model->items), 'refused handoff preserves destination');
    }
    $from = new AgcBrowser\BrowserTabs(prefix: 'tab-a-');
    $to = new AgcBrowser\BrowserTabs(prefix: 'tab-b-');
    $a = $from->add('https://example.com/');
    $b = $to->add('https://example.org/');
    $to->acceptMovedTab($from, $a, 'here');
    same([$b, $a], array_keys($to->items), 'live move appends without overwriting another local ID');
    same($a, $to->selection, 'received page is selected');
    try {
        $to->acceptMovedTab($from, $a, 'here');
        check(false, 'never overwrite a page');
    } catch (LogicException) {
        same(2, count($to->items), 'replay rejected');
    }
    check($primary->acceptsPadDrop() && !$secondary->acceptsPadDrop(), 'only participating windows accept a live tab');
    $move = new ReflectionProperty($primary, 'padTransfer');
    $move->setValue($primary, [
        'ticket',
        hrtime(true) - 16_000_000_000,
        'tab-1',
        'https://example.com/first',
        WeakReference::create($preview),
    ]);
    check(
        !$primary->deliverPadTab('other', $secondary) && $move->getValue($primary) !== null,
        'foreign request cannot consume transfer',
    );
    check(
        !$primary->deliverPadTab('ticket', $secondary) && $move->getValue($primary) === null,
        'retire a stale request without attaching',
    );
    check(!$primary->deliverPadTab('ticket', $secondary), 'single use');
    $secondary->startPrivateBrowsing();
    $secondary->resignWebKitWorkspace();
    $secondary->windowClosed();
    same('https://example.com/first', $primary->tabs->items['tab-1']['url'], 'identical local IDs remain independent');
    same([], $primary->otherWindows(), 'no desktop tab sharing across WebKit scene hosts');
    same([], $open()->tabs->items, 'a second scene cannot save its tabs into the regular catalog');
    $primary->windowClosed();
    $scene = AgcBrowser\BrowserPadSessions::snapshot(...);
    same(null, $scene($dir, 'a', ['a']), 'first connected scene gets primary catalog');
    $file = $scene($dir, 'b', ['a', 'b']);
    $extra = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    $extra->attachPadSession($file);
    check(!$extra->restoreSession && !is_file($file), 'auxiliary persistence requires local opt-in');
    foreach (['one', 'two', 'auth?code=secret'] as $url) {
        $extra->openTab();
        $extra->tabs->commit($extra->tabs->selection, "https://example.org/$url");
    }
    $extra->tabs->selection = 'tab-2';
    $extra->setRestoreSession(true);
    $extra->startPrivateBrowsing()->tabs->commit('tab-1', 'https://example.org/private');
    $extra->windowClosed();
    $third = $scene($dir, 'c', ['c'], [11 => 'a', 12 => 'b', 13 => 'c']);
    check($third !== null && $third !== $file, 'new window cannot steal a live primary missing from openSessions');
    check(is_file($file), 'a live auxiliary snapshot survives incomplete UIKit session enumeration');
    same(null, $scene($dir, 'a', ['c'], [11 => 'a', 12 => 'b']), 'live owner is valid during reconnect');
    same($file, $scene($dir, 'b', ['b', 'a']), 'reverse connection order preserves session');
    same(null, $scene($dir, 'a', ['b', 'a']), 'primary follows session');
    $again = new BrowserState(BrowserProfiles::memory(), preview: $preview);
    $again->attachPadSession($file);
    same(
        ['https://example.org/one', 'https://example.org/two'],
        array_column($again->tabs->items, 'url'),
        'exclude private and callback URLs',
    );
    same('tab-2', $again->tabs->selection, 'auxiliary selection');
    $again->setRestoreSession(false);
    check(!is_file($file), 'disable wipes extra snapshot');
    $again->setRestoreSession(true);
    $again->windowClosed();
    $scene($dir, 'a', ['a']);
    check(!is_file($file), 'retire discarded UIKit session');
    unlink($dir . '/WindowTabs/primary');
    rmdir($dir . '/WindowTabs');

    $capacity = $open();
    for ($i = 0; $i < 50; ++$i) {
        $capacity->openTab();
    }
    same(48, count($capacity->tabs->items), 'regular workspace grows beyond twelve with bounded metadata');
    check(!$capacity->canOpenTab(), 'guard at workspace bound');
    foreach (array_keys($capacity->tabs->items) as $tabId) {
        $capacity->tabs->commit($tabId, "https://example.com/$tabId");
    }
    $capacity->setRestoreSession(true);
    $restored = $open();
    same(48, count($restored->tabs->items), 'all regular addresses can be restored');
    same('https://example.com/tab-48', $restored->tabs->displayAddress(), 'last selection survives above twelve');
    check(!$restored->isTabLoaded('tab-48'), 'no renderer allocated by restoration');
    $wide = new Headless(Content::file(__DIR__ . '/../view.php', $restored)->view, 1032, 1376);
    $wide->rt->touch = true;
    $wide->theme = MyPHP\UI\Theme::phone(false);
    foreach ([[1032, 1376], [480, 800]] as [$wide->w, $wide->h]) {
        $wide->frame(4);
        $start = hrtime(true);
        $wide->frame(60);
        printf("48 iPad tabs at %d pt: %.2f ms/frame\n", $wide->w, (hrtime(true) - $start) / 60e6);
    }
    foreach (['archive', 'downloadHistory'] as $store) {
        $loaded = new ReflectionProperty(BrowserProfiles::class, $store);
        same(null, $loaded->getValue($restored->profiles), "48-tab launch and layout do not fetch $store");
        $store === 'archive' ? $restored->archiveEntries() : $restored->pastDownloads();
        check($loaded->getValue($restored->profiles) !== null, "$store loads on first use");
    }
    $overview = new Headless(fn() => \AgcBrowser\BrowserTabOverview::view($restored), 540, 820);
    $overview->rt->touch = true;
    $overview->theme = MyPHP\UI\Theme::phone(false);
    $overview->frame(4);
    $start = hrtime(true);
    $overview->frame(60);
    printf("48 overview tabs: %.2f ms/frame\n", (hrtime(true) - $start) / 60e6);
    $overview->w = 320;
    $overview->h = 600;
    $overview->frame(3);
    foreach ([
        0 => 'Never',
        15 => '15 minutes',
        60 => '1 hour',
        120 => '2 hours',
        30 => '30 minutes',
    ] as $minutes => $label) {
        $overview->clickText(AgcBrowser\BrowserPreferences::IDLE_UNLOAD_OPTIONS[$restored->idleUnloadMinutes]);
        $overview->frame(2);
        $overview->clickText($label);
        $overview->frame(2);
        same($minutes, $restored->idleUnloadMinutes, 'overview changes the regular idle threshold');
        same($minutes, BrowserProfiles::iPad($dir)->idleUnloadMinutes(), 'idle choice survives a fresh catalog');
    }
    check(!$restored->isTabLoaded('tab-1'), 'overview never mounts discarded pages');
    $restored->overviewVisible = true;
    $restored->chooseOverviewTab('missing');
    check($restored->overviewVisible, 'unknown overview target ignored');
    $restored->resignWebKitWorkspace();
    check(!$restored->overviewVisible, 'dismiss overview on resign');
    $keys = $wide->rt->commandLetters();
    foreach (str_split('1234567890[]=-+sdypgjTNGJ,') as $key) {
        check(str_contains($keys, $key), "pad command registered: $key");
    }
    check(!strpbrk($keys, 'acvxz'), 'system editing retained');
    $bindings = \AgcBrowser\BrowserShortcuts::bindings(true, ['new_tab' => 'CmdOrCtrl+Shift+B']);
    check(
        in_array(['b', \MyPHP\UI\Key::COMMAND | \MyPHP\UI\Key::SHIFT, 'new_tab'], $bindings, true),
        'custom binding follows the profile',
    );
    check(!in_array(['t', \MyPHP\UI\Key::COMMAND, 'new_tab'], $bindings, true), 'no stale default after remapping');
    check(
        !in_array(
            'new_tab',
            array_column(\AgcBrowser\BrowserShortcuts::bindings(true, ['new_tab' => 'CmdOrCtrl+C']), 2),
            true,
        ),
        'editing keys stay with the native responder',
    );
    $restored->runWorkspaceCommand('missing', 'settings');
    check(!$restored->settingsPresented, 'a deferred settings command cannot move to a different tab');
    $restored->overviewVisible = true;
    check(!$restored->canUsePadCommands(), 'overview blocks commands');
    $restored->runWorkspaceCommand($restored->tabs->selection, 'settings');
    check(!$restored->settingsPresented, 'a deferred command yields to an overlay');
    unset($overview, $wide, $restored);
    $capacity->setRestoreSession(false);
    $capacity->closeTab($capacity->tabs->selection);
    check($capacity->canOpenTab(), 'closing reclaims capacity');
    $capacity->windowClosed();
    $settings = $open()->profiles;
    $settings->saveSiteDisplay('', ['example.com' => 'mobile']);
    same(['' => ['example.com' => 'mobile']], $open()->profiles->siteDisplayChoices(), 'exact host survives restart');
    $settings->saveSiteDisplay('', ['www.example.com' => 'desktop']);
    same(['' => ['www.example.com' => 'desktop']], $open()->profiles->siteDisplayChoices(), 'replace map');
    foreach ([
        ['https://example.com/' => 'mobile'],
        ['example.com' => 'popup'],
        array_fill_keys(array_map(fn($i) => "host$i.test", range(1, 65)), 'mobile'),
    ] as $bad) {
        try {
            $settings->saveSiteDisplay('', $bad);
            check(false, 'invalid display rule accepted');
        } catch (InvalidArgumentException) {
            check(true, 'invalid display rule refused');
        }
    }
    same([], BrowserProfiles::memory()->siteDisplayChoices(), 'private memory has no saved rules');
    $settings->saveSiteDisplay('', []);
    same([], $open()->profiles->siteDisplayChoices(), 'default removes the record');
    $settings->saveSiteDisplay('', ['example.com' => 'desktop']);
    $settings->saveSiteDisplay(null, []);
    same([], $open()->profiles->siteDisplayChoices(), 'website reset forgets choices');
    // Prove that the cache releases the actual pixel owners, not just the visible rows.
    $cache = new ReflectionProperty(BrowserState::class, 'tabPreviews');
    $seed = static function (BrowserState $state) use ($cache): array {
        $refs = $images = [];
        foreach (array_slice($state->tabs->items, 0, 8, true) as $id => $tab) {
            $image = MyPHP\UI\Image::fromPixels(320, 240, str_repeat("\0", 320 * 240 * 4));
            $images[$id] = [$tab['url'], $image];
            $refs[$id] = WeakReference::create($image);
        }
        $cache->setValue($state, $images);
        return $refs;
    };
    $pool = $open();
    for ($i = 1; $i <= 8; ++$i) {
        $pool->openTab();
        $pool->tabs->commit($pool->tabs->selection, "https://example.com/$i");
    }
    $here = $pool->spaces->selection;
    $there = $pool->spaces->create('Preview cleanup', null);
    $refs = $seed($pool);
    $pool->switchSpace($here);
    same(8, count($cache->getValue($pool)), 'same Space keeps its previews');
    $pool->overviewVisible = true;
    $pool->switchSpace($there);
    check(
        !$pool->overviewVisible && array_all($refs, static fn($r) => $r->get() === null),
        'Space switch releases all eight preview rasters',
    );
    $pool->switchSpace($here);
    $pool->removeConfirmedSpace($there);
    $refs = $seed($pool);
    $pool->closeTab('tab-1');
    check($refs['tab-1']->get() === null && $refs['tab-2']->get() !== null, 'closing only releases its preview');
    $pool->resignWebKitWorkspace();
    check(array_all($refs, static fn($r) => $r->get() === null), 'backgrounding clears every preview');
    $pool->windowClosed();

    $icons = $open();
    $icons->openTab();
    $url = 'https://example.com/home';
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGO4o6HxHwAFPAIsDsQvxQAAAABJRU5ErkJggg==',
    );
    $deliver = new ReflectionMethod(BrowserState::class, 'acceptWebKitIcon');
    $send = static function (BrowserState $state, string $address) use ($deliver, $png): void {
        $deliver->invoke($state, $state->tabs->selection, $address, $png, MyPHP\UI\Image::fromBytes($png));
    };
    $icons->tabs->commit('tab-1', $url);
    $icons->tabs->update('tab-1', ['showWeb' => true]);
    $send($icons, $url);
    same([], $open()->saved->items, 'a live icon writes no saved site');
    $refs = $seed($icons);
    $icons->pinTab('tab-1', 'favorite');
    check($refs['tab-1']->get() === null, 'saved destinations retain icons but not overview rasters');
    $favorite = $icons->tabs->active()['savedId'];
    $icons->openTab();
    $icons->tabs->commit('tab-2', $url);
    $icons->tabs->update('tab-2', ['showWeb' => true]);
    $icons->pinTab('tab-2', 'pinned');
    $pin = $icons->tabs->active()['savedId'];
    $send($icons, $url . '/stale');
    same(null, $icons->saved->get($pin)->favicon, 'no same-origin sharing or stale decode');
    $send($icons, $url);
    $cold = $open();
    $cold->startWebKitWorkspace();
    foreach ([$favorite, $pin] as $key) {
        same(
            $png,
            $cold->saved->get($key)->favicon?->bytes,
            'the saved item owns its raster regardless of callback order',
        );
        check($cold->savedIcon($key) !== null && $cold->savedTab($key) === null, 'cold icon without a live website');
    }
    $icons->tabs->commit('tab-2', $url . '/elsewhere');
    $icons->replaceSavedURLWithCurrent($pin);
    same(null, $icons->savedIcon($pin), 'editing the saved destination invalidates the old icon');
    $send($icons, $url);
    same(null, $open()->saved->get($pin)->favicon, 'old callback cannot repopulate the new destination');
    $icons->removeSaved($favorite);
    $icons->removeSaved($pin);
    same([], $open()->saved->items, 'deleting both destinations removes both icon records');

    check(BrowserState::translationCandidate('https://www.iana.org/help/example-domains'), 'public article eligible');
    foreach ([
        'http://example.com/',
        'https://u@example.com/',
        'https://example.com/login',
        'https://example.com/a#private',
        'https://example.com/a?q=word',
        'https://example.com/reset/abc',
        'https://example.com/%61',
        'https://example.com/file.pdf',
        'https://login.example.com/',
        'https://translate.google.com/',
        'https://example-com.translate.goog/',
        'https://localhost/',
    ] as $url) {
        check(!BrowserState::translationCandidate($url), 'no translation handoff: ' . $url);
    }

    check(
        BrowserState::externalWebKitAddress('agcbrowser://example.com/doc') === 'https://example.com/doc',
        'custom scheme draft',
    );
    check(BrowserState::externalWebKitAddress('https://example.com/') === 'https://example.com/', 'system HTTPS draft');
    foreach ([
        'file:///tmp/a',
        'http://example.com',
        'agcbrowser://localhost',
        'agcbrowser://x.local',
        'agcbrowser://127.0.0.1',
        'agcbrowser://a@b.com',
        'agcbrowser://example.com:8080',
        'agcbrowser://example.com/?code=secret',
        'agcbrowser://example.com/#token',
        'agcbrowser://example.com/%00',
        'agcbrowser://example.com/' . str_repeat('a', 486),
    ] as $invalid) {
        check(BrowserState::externalWebKitAddress($invalid) === null, 'reject unsafe external event');
    }

    same(
        'https://example.com/',
        BrowserState::droppedDraft(\MyPHP\Transfer\Data::url('https://example.com/')),
        'drop link requires review',
    );
    same(
        '苹果 浏览器',
        BrowserState::droppedDraft(\MyPHP\Transfer\Data::text("苹果 浏览器\n")),
        'plain text file draft',
    );
    foreach ([
        'file:///etc/passwd',
        'javascript:alert(1)',
        'https://example.com/?code=secret',
        'a@b.c',
        "one\ntwo",
        "bad\u{202e}text",
        str_repeat('1', 513),
    ] as $unsafe) {
        same(
            null,
            BrowserState::droppedDraft(\MyPHP\Transfer\Data::text($unsafe)),
            'do not reinterpret unsafe text as search',
        );
    }
    $reader = $open();
    $reader->readerHost = 'example.com';
    $reader->readerVisible = true;
    $reader->readerText = array_fill(0, 512, str_repeat('This is plain article text. ', 5));
    $sheet = new Headless(fn() => \AgcBrowser\BrowserReader::view($reader), 640, 860);
    $sheet->rt->touch = true;
    $sheet->theme = MyPHP\UI\Theme::phone(false);
    $sheet->frame(3);
    $start = hrtime(true);
    $sheet->frame(60);
    printf("Reader 512 rows: %.2f ms/frame\n", (hrtime(true) - $start) / 60e6);
    $sheet->clickLabel('Zoom In');
    same(22, $reader->readerFont, 'reader increases text size');
    $reader->resignWebKitWorkspace();
    check(!$reader->readerVisible && !$reader->readerText, 'reader text retired on background');
    unset($reader, $sheet);

    $s = $open();
    check(!$s->restoreSession && !$s->isPrivate(), 'fresh regular catalog does not opt into restoring addresses');
    try {
        new BrowserState(BrowserProfiles::open($dir . '/desktop.store'), preview: new WebKitPreview());
        check(false, 'desktop catalog must not be accepted');
    } catch (LogicException) {
        check(true, 'desktop profile rejected');
    }
    $s->openTab();
    same(null, $s->webKitShareURL(), 'start page cannot share');
    $s->tabs->commit('tab-1', 'https://example.com/return?code=credential');
    same(null, $s->webKitShareURL(), 'no callback sharing');
    $s->tabs->commit('tab-1', 'https://example.com/first');
    same(null, $s->webKitShareURL(), 'offline catalogs cannot present system shares');
    $s->saveWebKitWorkspace();
    same([], $open()->tabs->items, 'no session without opt-in');

    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1032, 1376);
    $ui->rt->touch = true;
    $ui->rt->reduceMotion = true;
    $ui->theme = MyPHP\UI\Theme::phone(false);
    $ui->frame(3);
    // A headless WebKit preview normally opens a local fixture instead of a network draft.
    new ReflectionMethod($s, 'beginAddress')->invoke($s, true, true);
    App::dispatch();
    $ui->frame(4);
    check($s->draftNewTab && $s->commandPalette->isVisible, 'a new tab is a draft over the current website');
    $ui->input->push(['key', 'w', -1, \MyPHP\UI\Key::COMMAND, false]);
    $ui->frame();
    App::dispatch();
    $ui->frame(3);
    check(
        !$s->addressPanelVisible()
        && !$s->draftNewTab
        && $s->tabs->selection === 'tab-1'
        && isset($s->tabs->items['tab-1']),
        'Command-W cancels the draft without closing its underlying page',
    );
    $ui->clickLabel('More');
    $ui->frame(3);
    $ui->clickLabel('Settings');
    App::dispatch();
    $ui->frame(5);
    check($s->settingsPresented && !$s->canUsePadCommands(), 'Settings owns keyboard commands');
    check($ui->byText('General') !== null && $ui->byLabel('Search Engine') !== null, 'shared General pane');
    check($ui->byText('Make AGC Browser Default Browser') === null, 'no unsupported default-browser action');
    foreach ([[375, 760], [1032, 1376]] as [$ui->w, $ui->h]) {
        $ui->frame(5);
        foreach (['Restore tabs on startup', 'Search Engine', 'Done'] as $label) {
            [$x, , $w] = $ui->rect($ui->byLabel($label));
            check($x >= 0 && ($x + $w) <= $ui->w, "Settings keeps $label within the resized window");
        }
        check(
            $s->settingsPresented && $ui->byText('On Startup') === null,
            'resize cannot add unsupported launch modes',
        );
    }
    $ui->clickLabel('Done');
    $ui->frame(5);
    check(!$s->settingsPresented, 'Done returns to the browser');
    $s->presentSettings();
    $ui->frame(5);
    [$x, $y, $w, $h] = $ui->rect($ui->byLabel('Keep website data'));
    $ui->click($x + $w - 20, $y + ($h / 2));
    App::dispatch();
    $ui->frame(5);
    check(
        !$s->settingsPresented && $s->confirmKeepWebKit && !$s->keepsWebsiteData(),
        'settings require explicit confirmation',
    );
    $ui->clickText('Cancel');
    $ui->frame(4);
    check(!$s->keepsWebsiteData() && !$s->confirmKeepWebKit, 'cancelling leaves website retention off');
    $ui->clickLabel('More');
    $ui->frame(3);
    $ui->clickLabel('Restore tabs on startup');
    $ui->frame(2);
    App::dispatch();
    check($s->restoreSession, 'iPad Actions switch enables restore');
    $s->openTab();
    $s->tabs->commit('tab-2', 'https://example.com/second#section');
    $s->tabs->beginNavigation('tab-2', 'https://example.com/pending');
    $s->openTab(background: true);
    $s->tabs->beginNavigation('tab-3', 'https://example.com/unfinished');
    $s->openTab(background: true);
    $s->tabs->commit('tab-4', 'http://localhost/unsafe');
    foreach ([
        'oauth/authorize?client_id=fixture',
        'callback?c%6fde=fixture',
        'callback#error=access_denied&state=fixture',
        '#/return?access_token=fixture',
        '?SAMLResponse=fixture',
    ] as $i => $response) {
        $s->openTab(background: true);
        $s->tabs->commit('tab-' . ($i + 5), 'https://example.com/' . $response);
    }
    $s->enterSplit('tab-1');
    $s->splitFraction = 0.65;
    $transfer = new MyPHP\DownloadProgress(77, MyPHP\DownloadStatus::Downloading, '', received: 1024, total: 4096);
    $s->webKitTransfers['tab-1'] = $transfer;
    $s->webKitMedia = $oldPolicy = ['tab' => 'tab-1', 'context' => 27, 'microphone' => true];
    $s->webKitMediaVisible = true;
    $save = App::onDidResignActive($s->resignWebKitWorkspace(...));
    App::activeChanged(false);
    App::activeChanged(true);
    $save();
    $s->chooseWebKitMedia($oldPolicy, 'microphone', 'ask');
    check(!$s->webKitMediaVisible && $s->webKitMedia === [], 'resign retires the permission sheet and late replies');
    same($transfer, $s->webKitTransfers['tab-1'], 'resign/activate does not synthesize a download result');
    $reopened = $open();
    same(2, count($s->sessionTabs->items), 'authorization endpoints and callback fields never reach session records');
    check(
        $reopened->webKitTransfers === [] && $reopened->pastDownloads() === [],
        'no transfer replay or receipt on relaunch',
    );
    unset($s->webKitTransfers['tab-1']);
    $private = $s->startPrivateBrowsing();
    $private->tabs->commit('tab-1', 'https://example.com/private');
    same(null, $private->webKitShareURL(), 'private share not offered');
    $private->saveWebKitWorkspace();
    $off = App::onDidResignActive($s->resignWebKitWorkspace(...));
    App::activeChanged(false);
    $off();
    $r = $open();
    same(
        ['https://example.com/first', 'https://example.com/second#section'],
        array_column($r->tabs->items, 'url'),
        'only regular committed and admissible destinations',
    );
    same('tab-2', $r->tabs->selection, 'active tab recovered by stable key');
    same(['tab-2', 'tab-1', 0.65], [$r->splitLeftId, $r->splitRightId, $r->splitFraction], 'paired window metadata');
    check($r->activeView() === null && !$r->tabs->active()['showWeb'], 'no renderer from opening the database');
    check(
        !str_contains(serialize($r->tabs->items), 'https://example.com/pending'),
        'pending URL not kept as title',
    );
    same(null, $r->tabs->active()['pendingUrl'], 'pending navigation not replayed');
    $private->endPrivateBrowsing();
    $primary = $r->spaces->selection;
    $second = $r->spaces->create('Second', null);
    $r->switchSpace($second);
    $r->openTab();
    $r->tabs->commit('tab-3', 'https://example.com/other-space');
    $otherWindow = $r->spaces->forWindow();
    $r->moveCurrentSpace($primary, $second);
    $r->moveCurrentSpace($second, 'removed');
    same([$primary, $second], array_keys($r->spaces->items), 'ignore stale moves');
    $r->moveCurrentSpace($second, $primary);
    same([$second, $primary], array_keys($otherWindow->items), 'space order shared by ID');
    same('tab-3', $r->tabs->selection, 'reorder preserves the active tab');
    $r->saveWebKitWorkspace();
    $r = $open();
    same([$second, $primary], array_keys($r->spaces->items), 'persist space order');
    same($second, $r->spaces->selection, 'preserve selected space');
    same('https://example.com/other-space', $r->tabs->displayAddress(), 'restore active tab in other space');
    $r->switchSpace($primary);
    same('https://example.com/second#section', $r->tabs->displayAddress(), 'previous space selection retained');
    $r->closeTab($r->tabs->selection);
    same([], $r->profiles->archive()->items, 'closing a restored page does not archive it to disk');
    $r->setRestoreSession(false);
    $r->saveWebKitWorkspace();
    $disabled = $open();
    check(
        !$disabled->restoreSession
        && $disabled->tabs->items === []
        && $disabled->profiles->sessionWindows()->items === [],
        'opt-out removes both tab and window rows',
    );
    $disabled->setRestoreSession(true);
    $disabled->openTab();
    $disabled->tabs->commit($disabled->tabs->selection, 'https://example.com/reset');
    $disabled->openTab();
    $disabled->tabs->commit($disabled->tabs->selection, 'https://example.com/paired');
    $disabled->enterSplit('tab-1');
    $disabled->saveWebKitWorkspace();
    $reset = $open();
    $before = $reset->tabs->items;
    check($reset->isSplit() && count($before) === 2, 'reset starts with a restored split');
    $panel = new Headless(Content::file(__DIR__ . '/../view.php', $reset)->view, 1032, 1376);
    $panel->rt->touch = true;
    $panel->theme = MyPHP\UI\Theme::phone(false);
    $panel->frame(3);
    foreach (['Cancel', 'Clear'] as $action) {
        $panel->clickLabel('More');
        $panel->frame(3);
        $panel->clickLabel('Clear Site Data…');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmClearWebKit && $reset->tabs->items === $before, 'confirmation before closing tabs');
        $panel->clickText($action);
        $panel->frame(3);
        if ($action === 'Cancel') {
            same($before, $reset->tabs->items, 'cancel preserves the visible split and saved tabs');
        }
    }
    same(['about:blank'], array_column($reset->tabs->items, 'url'), 'reset replaces tabs with one local page');
    check(!$reset->isSplit() && $reset->restoreSession && $open()->tabs->items === [], 'no split or restore replay');
    check(!$reset->keepsWebsiteData(), 'tab restoration does not retain sign-ins');
    foreach (['Cancel', 'Save'] as $action) {
        $panel->clickLabel('More');
        $panel->frame(3);
        $panel->clickLabel('Keep website data');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmKeepWebKit && !$reset->keepsWebsiteData(), 'explicit website storage consent');
        $panel->clickText($action);
        $panel->frame(3);
        same($action === 'Save', $open()->keepsWebsiteData(), 'only Save persists the storage choice');
    }
    $reset->dismissToast();
    $active = $reset->tabs->selection;
    $reset->webKitTransfers[$active] = new MyPHP\DownloadProgress(
        81,
        MyPHP\DownloadStatus::Paused,
        '',
        received: 100,
        total: 200,
    );
    foreach ([[1032, 1376], [480, 800]] as [$panel->w, $panel->h]) {
        $panel->frame(3);
        foreach (['Resume later', 'Resume', 'Cancel'] as $label) {
            $control = $panel->byLabel($label);
            same($control->id, $panel->rt->pressTarget(...$panel->middle($control)), "$label clear of Actions overlay");
        }
        $panel->clickLabel('Resume later');
        App::dispatch();
        $panel->frame(3);
        check($reset->confirmDeferDownload && $reset->deferDownloadToken === 81, 'confirm replacing checkpoint');
        $panel->clickText('Cancel');
        $panel->frame(3);
        check(!$reset->confirmDeferDownload && isset($reset->webKitTransfers[$active]), 'cancel keeps download paused');
    }
    [$panel->w, $panel->h] = [1032, 1376];
    check(!$reset->controlWebKitDownload($active, 80, 'defer'), 'no stale checkpoint');
    unset($reset->webKitTransfers[$active]);
    $panel->frame(3);
    $panel->clickLabel('More');
    $panel->frame(3);
    $panel->clickLabel('Keep website data');
    App::dispatch();
    $panel->frame(3);
    check($reset->confirmClearWebKit && $reset->keepsWebsiteData(), 'turning off asks before clearing');
    $panel->clickText('Cancel');
    $panel->frame(3);
    $private = $reset->startPrivateBrowsing();
    check($private->isPrivate() && !$private->keepsWebsiteData(), 'private ignores the saved preference');
    $private->endPrivateBrowsing();
    $record = $reset->profiles->websiteStorage();
    check(strlen($record->token) === 32, 'opaque per-catalog store name');
    $reset->profiles->changeWebsiteStorage(false, clearing: true);
    $pending = $open();
    check(!$pending->keepsWebsiteData() && !$pending->canOpenTab(), 'interrupted deletion blocks stale startup pages');
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
