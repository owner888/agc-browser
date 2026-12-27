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
$s = new BrowserState(BrowserProfiles::memory(), preview: new WebKitPreview());
$s->openTab();
$data = $s->websiteData;
$ui = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1032, 1376);
$ui->rt->touch = true;
$ui->theme = MyPHP\UI\Theme::phone(false);
$now = 1_000_000_000;
$ui->rt->clock = static function () use (&$now): int {
    return $now;
};
$settle = static function () use ($ui, &$now): void {
    App::dispatch();
    $ui->frame(2);
    $now += 500_000_000;
    $ui->frame(3);
};
$settle();
$ui->clickLabel('Actions');
$settle();
$ui->clickLabel('Website Data');
$settle();
check(
    $data->visible && $data->error !== '' && $ui->byText('Website Data') !== null,
    'sheet opens; no native store does not imply success',
);
$data->error = '';
$records = [];
for ($i = 0; $i < 1000; ++$i) {
    $records[] = ['displayName' => "fixture$i.example", 'hasCookies' => ($i % 2) === 0];
}
new ReflectionProperty($data, 'rows')->setValue($data, $records);
$settle();
check($ui->byText('fixture0.example') !== null && $ui->byText('fixture999.example') === null, 'visible records only');
$t = hrtime(true);
$ui->frame(60);
printf("Website Data: 1000 rows, %.2f ms/frame\n", (hrtime(true) - $t) / 60e6);
$data->query = 'FIXTURE999.';
$settle();
same(1, count($data->filtered()), 'filter by host');
$ui->clickLabel('Remove stored data for fixture999.example?');
$settle();
check($data->confirm && $data->selected === 'fixture999.example', 'exact scope shown before deleting');
$ui->clickText('Cancel');
$settle();
check(!$data->confirm && count($data->filtered()) === 1, 'cancel keeps the records');
$ui->clickLabel('Remove stored data for fixture999.example?');
$settle();
$ui->clickText('Clear Site Data');
$settle();
check(!$data->confirm && $data->error !== '' && count($data->filtered()) === 1, 'no host does not report a deletion');
$ui->clickLabel('Done');
$settle();
check(!$data->visible && $data->filtered() === [] && $data->query === '', 'dismissal forgets all records');
$s->tabs->commit($s->tabs->selection, 'https://example.com/');
$s->tabs->update($s->tabs->selection, ['showWeb' => true, 'secureContent' => true, 'loading' => false]);
$settle();
$ui->clickLabel('Actions');
$settle();
$ui->clickLabel('Site Permissions…');
$settle();
check(
    $s->webKitMediaVisible && $ui->byText('example.com') !== null && $ui->byText('Site Permissions') !== null,
    'site permissions bound to current host',
);
check(
    $ui->byText('Camera') !== null && $ui->byText('Microphone') !== null && $ui->byText('Location') !== null,
    'both media controls and blocked location',
);
same([], $s->webKitMedia['chain'], 'no invented certificate when the engine has no trust snapshot');
$s->webKitMedia['chain'] = [[
    'subject' => "sample\u{202E}.example",
    'sha256' => str_repeat('A', 64),
    'notBefore' => 1704067200,
    'notAfter' => 1735689600,
]];
$settle();
$ui->clickLabel('Certificate Chain');
$settle();
check(
    $ui->byText('1 · sample.example') !== null && $ui->byText('SHA-256') !== null,
    'certificate display removes directional overrides',
);
$ui->clickLabel('Back');
$settle();
$stale = ['context' => 8, 'camera' => true, 'microphone' => true] + $s->webKitMedia;
$s->resetWebKitMedia($stale);
check($s->webKitMediaVisible && !$s->webKitMedia['context'], 'an obsolete reset cannot change the current document');
$s->chooseWebKitMedia($s->webKitMedia, 'camera', 'ask');
check(
    !$s->webKitMedia['camera'] && !$s->webKitMedia['microphone'] && !$s->webKitMedia['context'],
    'never enable a prompt without a native document token',
);
$ui->clickLabel('Done');
$settle();
check(!$s->webKitMediaVisible, 'permissions sheet dismissed');
$s->tabs->update($s->tabs->selection, ['secureContent' => false]);
$s->showWebKitMedia();
check(!$s->webKitMediaVisible, 'no choices on insecure content');
$s->showError = false;
$private = $s->startPrivateBrowsing();
$private->showWebKitMedia();
check(!$private->webKitMediaVisible && !$s->webKitMedia, 'private workspace cannot inherit or enable media');
$private->websiteData->open($private);
check(!$private->websiteData->visible, 'private workspace has no data browser');
$private->endPrivateBrowsing();
