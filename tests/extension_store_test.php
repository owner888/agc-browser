<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run with myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/bootstrap.php';

use AgcBrowser\{BrowserApplication, BrowserExtensions, BrowserProfiles, BrowserSettingsPages, BrowserState};
use MyPHP\Tests\Headless;

use function MyPHP\Tests\{check, same};

$id = str_repeat('a', 32);
$origin = 'https://chromewebstore.google.com';
same($id, BrowserExtensions::webStoreId("$origin/detail/$id"), 'accepts a bare Chrome store item URL');
same(
    $id,
    BrowserExtensions::webStoreId("$origin/detail/fixture/$id?hl=zh-CN#details"),
    'accepts a canonical store listing',
);
foreach ([
    "http://chromewebstore.google.com/detail/$id",
    "https://chromewebstore.google.com.example/detail/$id",
    "https://someone@chromewebstore.google.com/detail/$id",
    "https://chromewebstore.google.com:8443/detail/$id",
    "$origin/search/$id",
    "$origin/detail/$id/more",
    "$origin/detail/fixture/x$id",
] as $unsafe) {
    same(null, BrowserExtensions::webStoreId($unsafe), 'rejects a noncanonical or foreign store URL');
}
$profiles = BrowserProfiles::memory();
$state = new BrowserState($profiles);
$state->openTab("$origin/detail/fixture/$id");
check(
    !$state->canInstallWebStoreExtension() && !$state->installSelectedWebStoreExtension(),
    'there is no unpacked fallback without a native installer',
);
$app = new BrowserApplication($profiles);
$item = $app->menu()->itemById('browser-ext-store-install');
check(
    $item !== null && !$item->isEnabled(),
    'the native menu begins disabled until the runtime and selected page qualify',
);
$state->storeInventory[''] = [[
    'id' => $id,
    'name' => 'Verified',
    'version' => '1.2',
    'manifestVersion' => 3,
    'enabled' => true,
]];
$rows = [];
foreach (range(1, 255) as $i) {
    $rows[] = ['id' => strtr(sprintf('%032x', $i), '0123456789abcdef', 'abcdefghijklmnop'), 'name' => "Listing $i"];
}
$state->storeSuggestions[''] = $rows;
$ui = new Headless(fn() => BrowserSettingsPages::page('extensions', $state), 700, 640);
$ui->frame(3);
check($ui->byText('Verified 1.2') !== null, 'native installed extension is visible');
check($ui->byText('Listing 1') !== null && $ui->byText('Listing 255') === null, 'migration reviews are virtualized');
$start = hrtime(true);
$ui->frame(100);
printf("Store settings, 256 entries: %.3f ms/frame\n", (hrtime(true) - $start) / 100e6);
