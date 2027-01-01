<?php

declare(strict_types=1);

use AgcBrowser\{BrowserProfiles, BrowserSavedItems, BrowserState};
use MyPHP\{App, MenuItem, RunLoop};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
App::setLocale('en');

foreach ([1, 20] as $count) {
    $state = new BrowserState(BrowserProfiles::memory());
    $space = $state->spaces->selection;
    $favorite = $state->tabs->add('https://favorite.example/home', true, null, $space);
    $state->tabs->titleChanged($favorite, 'Favorite Home');
    $state->pinTab($favorite, BrowserSavedItems::FAVORITE);
    for ($i = 1; $i < $count; ++$i) {
        $state->saved->create($space, BrowserSavedItems::FAVORITE, "https://tile$i.example/", "Tile $i");
    }
    $other = $state->tabs->add('https://other.example/', true, null, $space);
    $state->selectionChanged();
    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1200, 760);
    $ui->frame(3);
    $tile = $ui->byLabel('Favorite Home') ?? throw new RuntimeException('Missing favorite tile');
    [$x, $y] = $ui->middle($tile);
    $resetItem = static function () use ($ui): ?MenuItem {
        $edit = array_find($ui->menu['items'] ?? [], static fn(MenuItem $item) => $item->label === 'Edit Pinned Page');
        return array_find($edit?->submenu ?? [], static fn(MenuItem $item) => $item->label === 'Reset to Pinned URL');
    };
    $ui->rightClick($x, $y);
    check($resetItem() === null, 'No redundant reset menu command at home');
    $ui->closeMenu();
    $state->tabs->addressChanged($favorite, 'https://favorite.example/away');
    $ui->hover($x, $y);
    $ui->frame(3);
    check($ui->byLabel('Reset to Pinned URL: Favorite Home') === null, "No corner arrow with $count Favorites");
    $ui->rightClick($x, $y);
    $reset = $resetItem();
    check($reset !== null && !$reset->disabled, "Right-click reset stays available with $count Favorites");
    $ui->closeMenu();
    same($other, $state->tabs->selection, 'Opening the context menu does not select the Favorite');
    $ui->click($x, $y);
    RunLoop::dispatch();
    same(
        [$favorite, 'https://favorite.example/away'],
        [$state->tabs->selection, $state->tabs->active()['url']],
        'Single-click selects the same live Favorite without resetting it',
    );
}
