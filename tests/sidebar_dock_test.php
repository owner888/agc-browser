<?php

declare(strict_types=1);

use AgcBrowser\{BrowserProfiles, BrowserSpaces, BrowserState};
use MyPHP\{App, RunLoop};
use MyPHP\Plugins\Sqlite\Sqlite;
use MyPHP\Tests\Headless;
use MyPHP\UI\{Content, Node};

use function MyPHP\Tests\{check, same};

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
App::setLocale('en');

$find = static function (Headless $ui, string $key): Node {
    $pending = [$ui->root];
    while ($pending !== []) {
        $node = array_pop($pending);
        if ($node->key === $key) {
            return $node;
        }
        array_push($pending, ...$node->kids);
    }
    throw new RuntimeException("Missing view $key");
};

$db = tempnam(sys_get_temp_dir(), 'agc-dock-');
try {
    $profiles = BrowserProfiles::open($db);
    $profiles->setSidebarWidth(214.0);
    $spaces = $profiles->spaces();
    $first = $spaces->selection;
    $spaces->setIcon($first, 'star');
    $second = $spaces->create('Another Space', null);
    foreach (['Third Space', 'Fourth Space', 'Fifth Space'] as $name) {
        $spaces->create($name, null);
    }
    unset($profiles, $spaces);
    $legacy = Sqlite::open($db);
    $legacy->execute('ALTER TABLE "BrowserSpaceRecord" DROP COLUMN "iconVariant"');
    $legacy->close();
    $profiles = BrowserProfiles::open($db);
    same(
        'star',
        $profiles->spaces()->get($first)->displayIcon(),
        'Additive icon metadata preserves existing native icons',
    );
    $profiles->spaces()->setIcon($first, BrowserSpaces::SATURN_ICON);
    unset($profiles);
    $state = new BrowserState(BrowserProfiles::open($db));
    same(
        [BrowserSpaces::SATURN_ICON, 'circle.fill'],
        [$state->spaces->get($first)->displayIcon(), $state->spaces->get($second)->displayIcon()],
        'Saturn is an individual saved Space choice; the rest keep their dot',
    );
    same('star', $state->spaces->get($first)->icon, 'Older builds can still read the native fallback icon');
    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1200, 720);
    $ui->frame(3);
    [$libraryX, $libraryY, $libraryW, $libraryH] = $ui->rect($find($ui, 'sidebar-library'));
    [$createX, $createY, $createW, $createH] = $ui->rect($find($ui, 'sidebar-create'));
    $midX = static fn(array $r): float => $r[0] + ($r[2] / 2);
    $midY = static fn(array $r): float => $r[1] + ($r[3] / 2);
    $marks = array_map(fn(string $id) => $ui->rect($find($ui, 'space-mark-' . $id)), array_keys($state->spaces->items));
    same(
        [30.0, 30.0, 30.0, 30.0],
        [$libraryW, $libraryH, $createW, $createH],
        'New glyphs keep the same 30 pt desktop targets',
    );
    same(
        [23.0, 191.0],
        [$libraryX + ($libraryW / 2), $createX + ($createW / 2)],
        'Desktop end-control centers remain 23 pt from the edges',
    );
    $pitch = $midX($marks[1]) - $midX($marks[0]);
    check(
        abs($pitch - 26.5) < 0.02 && abs($midX($marks[2]) - 107.0) < 0.02,
        'Five desktop Spaces use the centered 26.5 pt pitch',
    );
    check(
        array_all($marks, fn(array $r) => abs($midY($r) - ($libraryY + ($libraryH / 2))) < 0.02)
        && $libraryY === $createY,
        'Saturn, dots, Library and plus share the same baseline center',
    );
    $ui->clickLabel('Another Space');
    RunLoop::dispatch();
    same($second, $state->spaces->selection, 'Space mark still selects its Space');
    $ui->clickLabel('Actions');
    RunLoop::dispatch();
    check($state->createMenuVisible, 'New plus still opens Create');
    // Do not hit through the Create popover's dismissal layer.
    $libraryState = new BrowserState(BrowserProfiles::open($db));
    $libraryUI = new Headless(Content::file(__DIR__ . '/../view.php', $libraryState)->view, 1200, 720);
    $libraryUI->frame(3);
    $libraryUI->clickLabel('Library');
    RunLoop::dispatch();
    check($libraryState->libraryVisible, 'Box and confetti still open Library');
} finally {
    unlink($db);
}
