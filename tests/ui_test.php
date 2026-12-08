<?php
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/BrowserTabs.php';
require __DIR__ . '/../src/NavigationInput.php';
require __DIR__ . '/../src/BrowserState.php';

use AgcBrowser\{BrowserState, BrowserTabs, NavigationInput};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;
use function MyPHP\Tests\{check, same};

same('about:blank', NavigationInput::url(' '), 'empty address is blank');
same('https://example.com', NavigationInput::url('example.com'), 'bare domain uses HTTPS');
same('https://example.com/', NavigationInput::url('HTTPS://example.com/'), 'scheme is case-insensitive');
same('http://localhost:8080/', NavigationInput::url('http://localhost:8080/'), 'explicit local HTTP URL');
foreach (['file:///fixture', 'javascript:fixture', 'https://user@example.invalid/', 'https://', 'search words', 'custom:foo'] as $url) {
    $rejected = false;
    try { NavigationInput::url($url); } catch (InvalidArgumentException) { $rejected = true; }
    check($rejected, 'unsupported address rejected');
}

$tabs = new BrowserTabs();
$a = $tabs->add('https://example.com/');
$b = $tabs->add('https://example.org/');
$c = $tabs->add('about:blank');
same([$a, $b, $c], array_keys($tabs->items), 'stable insertion order');
same(['New Tab', false, false], [$tabs->items[$c]['title'], $tabs->items[$c]['loading'], $tabs->items[$c]['showWeb']], 'untouched blank tab uses native placeholder');
$tabs->beginNavigation($c, 'https://example.com/');
same(['about:blank', true, true], [$tabs->items[$c]['url'], $tabs->items[$c]['loading'], $tabs->items[$c]['showWeb']], 'first navigation mounts WebView before commit');
$tabs->commit($c, 'about:blank');
check($tabs->items[$c]['showWeb'], 'late initial blank commit cannot hide requested WebView');
$tabs->commit($c, 'https://example.com/');
$tabs->update($c, ['loading' => false]);
check($tabs->items[$c]['showWeb'], 'completion or stop keeps committed WebView mounted');
$tabs->beginNavigation($c, 'about:blank');
check(!$tabs->items[$c]['showWeb'], 'explicit New Tab request can hide the WebView');
$tabs->update($a, ['title' => 'Page A', 'back' => true]);
same('example.org', $tabs->items[$b]['title'], 'title update does not cross tabs');
same(false, $tabs->items[$b]['back'], 'history flags independent');
$tabs->update($a, ['zoom' => 1.25]);
same(1.0, $tabs->items[$b]['zoom'], 'tab record zoom updates independently');
$tabs->update($a, ['loading' => true]);
$tabs->update($a, ['loading' => false]);
same(['https://example.com/', 'Page A', 1.25], [$tabs->items[$a]['url'], $tabs->items[$a]['title'], $tabs->items[$a]['zoom']], 'stop loading leaves committed document and zoom record intact');
$tabs->selection = $b;
$tabs->remove($b);
same($c, $tabs->selection, 'closing selected tab chooses next sibling');
$tabs->remove($c);
same($a, $tabs->selection, 'closing last sibling chooses preceding tab');
$tabs->remove($a);
same('', $tabs->selection, 'no tabs leaves empty selection');
check($tabs->add('about:blank') !== $a, 'tab identity is never reused');

// UI layout only: no mock browser and no CEF/native process in headless tests.
$state = new BrowserState();
$left = $state->tabs->add('https://example.com/');
$right = $state->tabs->add('https://example.org/');
$state->tabs->update($left, ['title' => 'First Page']);
$state->tabs->update($right, ['title' => 'Second Page']);
$state->selectionChanged();
$h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1120, 760);
$h->frame();
check($h->byText('First Page') !== null && $h->byText('Second Page') !== null, 'both stable tab rows rendered');
$h->clickText('First Page'); $h->frame();
same($left, $state->tabs->selection, 'sidebar selects correct tab');
same('https://example.com/', $state->address, 'address follows selection');
$state->focusAddress(); $h->frame();
$h->type('ZZZ'); $h->frame();
check(str_contains($state->address, 'ZZZ'), 'explicit address focus reaches native text field');
exit(empty($GLOBALS['failures']) ? 0 : 1);
