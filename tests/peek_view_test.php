<?php

declare(strict_types=1);

use AgcBrowser\{BrowserProfiles, BrowserState};
use MyPHP\{App, Point, RunLoop};
use MyPHP\Tests\Headless;
use MyPHP\UI\{Content, Node, Preferences};

use function MyPHP\Tests\{check, same};

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';
App::setLocale('en');

$keyed = static function (Headless $ui, string $key): Node {
    $todo = [$ui->root];
    while ($todo !== []) {
        $node = array_pop($todo);
        if ($node->key === $key) {
            return $node;
        }
        array_push($todo, ...$node->kids);
    }
    throw new RuntimeException("No view for $key");
};

foreach ([[1300, 790], [760, 540], [580, 540]] as [$width, $height]) {
    $state = new BrowserState(BrowserProfiles::memory());
    $source = $state->tabs->add('https://example.com/source', true, null, $state->spaces->selection);
    $state->tabs->titleChanged($source, 'Source');
    $state->selectionChanged();
    $state->openPeek('https://example.com/preview', 'Preview Title');
    $ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, $width, $height);
    $ui->frame(3);
    [$x, $y, $w, $h] = $ui->rect($keyed($ui, 'peek-overlay'));
    [$dx, $dy, $dw, $dh] = $ui->rect($keyed($ui, 'peek-dismiss'));
    $close = $ui->byLabel('Close Peek');
    $expand = $ui->byLabel('Expand to Tab');
    $split = $ui->byLabel('Open in Split');
    check($close !== null && $expand !== null && $split !== null, "Peek has three named actions at $width pt");
    if ($close !== null && $expand !== null && $split !== null) {
        [$cx, $cy, $cw, $ch] = $ui->rect($close);
        [$ex, $ey] = $ui->rect($expand);
        [$sx, $sy] = $ui->rect($split);
        same([32.0, 32.0, 40.0, 40.0], [$cw, $ch, $ey - $cy, $sy - $ey], "Peek action rail spacing at $width pt");
        check(
            abs($cx - ($x + $w + 12)) < 0.1 && $cx === $ex && $ex === $sx && ($cx + $cw) <= $width,
            "Peek actions sit to the right of the page and inside the window at $width pt",
        );
    }
    check(
        abs($x + ($w / 2) - ($dx + ($dw / 2))) < 0.1 && $w <= (($dw * 0.82) + 0.1) && abs($h + 24 - $dh) < 0.1,
        "Peek centers on the dimmed detail and uses its live height at $width pt",
    );
    check(
        $ui->byText('Preview Title') === null && $ui->byText('Expand to Tab') === null,
        'Peek has no visible header or button text',
    );
    if ($width === 1300) {
        $sidebar = $ui->byLabel('Address');
        check(
            $sidebar !== null && ($ui->rect($sidebar)[0] + $ui->rect($sidebar)[2]) <= $dx,
            'Peek does not cover the sidebar',
        );
    }
    $ui->clickLabel('Close Peek');
    RunLoop::dispatch();
    $ui->frame(3);
    same(
        [null, $source, 1],
        [$state->peek, $state->tabs->selection, count($state->tabs->items)],
        'Close leaves the original tab selected',
    );
    if ($width === 1300) {
        $other = $state->tabs->add('https://example.com/other', false, null, $state->spaces->selection);
        $state->tabs->titleChanged($other, 'Other tab');
        $state->openPeek('https://example.com/preview');
        $ui->frame(3);
        $ui->clickText('Other tab');
        $ui->frame(3);
        same(
            [null, $other],
            [$state->peek, $state->tabs->selection],
            'Sidebar selection stays reachable and retires the old Peek',
        );
    }
}

// Drive the real workspace on a fixed display clock. Its trailing-aligned
// detail is 1040 pt wide and the synthetic click was at (480, 190).
$state = new BrowserState(BrowserProfiles::memory());
$state->tabs->add('https://example.com/source', true, null, $state->spaces->selection);
$state->selectionChanged();
$state->openPeek('https://example.com/preview', origin: new Point(820, 190));
$ui = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 1300, 790);
$now = 1_000_000_000;
$state->peek['opening'] = $now;
$ui->rt->clock = static function () use (&$now): int {
    return $now;
};
$ui->frame(2);
$card = fn() => $ui->rect($keyed($ui, 'peek-overlay'));
[$x, $y, $w, $h] = $card();
same(
    [480.0, 190.0, 56.0, 28.0],
    [$x + ($w / 2), $y + ($h / 2), $w, $h],
    'Peek starts over the pointer, not window center',
);
check($ui->byLabel('Close Peek') === null, 'Peek controls do not flash at the launch point');
$now += 85_000_000;
$ui->frame(2);
[$mx, $my, $mw, $mh] = $card();
check(($mx + ($mw / 2)) > 480 && ($my + ($mh / 2)) > 190, 'Peek travels toward the detail center');
check((($mw - 56) / (839.68 - 56)) > (($mh - 28) / (766 - 28)), 'Peek height trails its width');
check($ui->byLabel('Close Peek') !== null, 'Peek controls fade in on the moving corner');
$now += 145_000_000;
$ui->frame(2);
[$fx, $fy, $fw, $fh] = $card();
same([360.16, 12.0, 839.68, 766.0], array_map(fn(float $v) => round($v, 2), [
    $fx,
    $fy,
    $fw,
    $fh,
]), 'Peek settles at the static layout');
$prefs = new ReflectionProperty(App::class, 'preferences');
$oldPrefs = $prefs->getValue();
try {
    $prefs->setValue(null, new Preferences(reduceMotion: true));
    $state->peek['opening'] = $now;
    $ui->frame(2);
    same([$fx, $fy, $fw, $fh], $card(), 'Reduce Motion shows the resting viewport even during an opening');
} finally {
    $prefs->setValue(null, $oldPrefs);
}
