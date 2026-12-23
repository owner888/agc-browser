<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';

use AgcBrowser\{BrowserExtensions, BrowserFilterLists};
use MyPHP\HttpResponse;

use function MyPHP\Tests\{check, same};

$dir = sys_get_temp_dir() . '/agc-filter-cache-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$lists = new BrowserFilterLists();
$known = "[Adblock Plus 2.0]\n||ads.example^\n##.promo\n";
$next = "||other.example^\n@@||ads.example^\n||qualified.example^\$third-party\n@@||other.example^\$script\n";
$file = $dir . '/easylist.txt';
$tagFile = $dir . '/easylist.etag';
file_put_contents($file, $known);
file_put_contents($tagFile, '"old"');
try {
    same(2, $lists->loadFromCache($dir, ['easylist']), 'offline cache loads both network and cosmetic rules');
    same(['ads.example'], $lists->blockedDomains(), 'known download remains usable offline');
    check(str_contains($lists->cosmeticCssForHost('page.example'), '.promo'), 'offline cosmetic rule is compiled');

    $answers = [
        new HttpResponse(503, $next, ['etag' => '"bad"']),
        new HttpResponse(200, '<html>Gateway</html>', ['etag' => '"bad"']),
        new HttpResponse(200, $next, ['content-type' => 'text/html', 'etag' => '"bad"']),
        new HttpResponse(200, str_repeat('x', BrowserFilterLists::MAX_LIST_BYTES + 1), []),
    ];
    foreach ($answers as $i => $answer) {
        $ok = $lists->refreshFromNetwork($dir, ['easylist'], fn() => $answer);
        check(
            !$ok && file_get_contents($file) === $known && file_get_contents($tagFile) === '"old"',
            "invalid response $i retains body and ETag",
        );
    }
    check(!$lists->refreshFromNetwork($dir, ['easylist'], static function (): never {
        throw new RuntimeException('offline');
    }) && file_get_contents($file) === $known, 'offline refresh retains the previous rules');

    $headers = null;
    $notModified = $lists->refreshFromNetwork($dir, ['easylist'], static function (string $url, array $sent) use (
        &$headers,
    ): HttpResponse {
        $headers = [$url, $sent];
        return new HttpResponse(304, '', []);
    });
    check($notModified && file_get_contents($file) === $known, '304 is successful and preserves the cache');
    same(
        [BrowserFilterLists::CATALOG['easylist']['url'], ['If-None-Match' => '"old"']],
        $headers,
        'requests only the catalog URL with a valid cached ETag',
    );
    check($lists->refreshFromNetwork($dir, ['easylist'], fn() => new HttpResponse(200, $next, [
        'etag' => 'W/"next"',
    ])), '200 replaces the selected cached list');
    same(
        [$next, 'W/"next"'],
        [file_get_contents($file), file_get_contents($tagFile)],
        'cache records the new body and ETag',
    );
    same(2, $lists->loadFromCache($dir, ['easylist']), 'qualified network block and exception are not widened');
    same(['other.example'], $lists->blockedDomains(), 'new snapshot replaces the old snapshot');
    same('', $lists->cosmeticCssForHost('page.example'), 'removed cosmetic selector is not retained');
    same(0, $lists->loadFromCache($dir, []), 'disabling the list removes its previously loaded rules');
} finally {
    BrowserExtensions::removeDirectory($dir);
}
