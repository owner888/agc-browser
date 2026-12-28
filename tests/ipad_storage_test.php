<?php

declare(strict_types=1);

namespace AgcBrowser;

use function MyPHP\Tests\same;

require (getenv('MYPHP_HOME') ?: throw new \RuntimeException('Run with myphp test.')) . '/tests/Headless.php';
require_once __DIR__ . '/../src/BrowserPadSessions.php';

// Simulate a full app container without consuming the host's free space.
function disk_free_space(string $directory): float|false
{
    return 0.0;
}

$file = tempnam(sys_get_temp_dir(), 'agc-pad-storage-');
try {
    file_put_contents($file, 'previous');
    $blocked = false;
    try {
        BrowserPadSessions::replace($file, 'replacement');
    } catch (\RuntimeException) {
        $blocked = true;
    }
    same(true, $blocked, 'insufficient space reports a save error to the window owner');
    same('previous', file_get_contents($file), 'the last restorable snapshot survives low space');
    same(false, file_exists("$file.tmp"), 'no partial snapshot is staged');
} finally {
    unlink($file);
}
