<?php

declare(strict_types=1);

// Stage the common app identity without the desktop engine or its permissions.
$root = dirname(__DIR__);
$project = $argv[1] ?? '';
if (!is_dir($project) || is_file("$project/myphp.json")) {
    throw new RuntimeException('Expected an empty staging project.');
}
$app = json_decode((string) file_get_contents("$root/myphp.json"), flags: JSON_THROW_ON_ERROR);
$target = [
    'name' => $app->name,
    'identifier' => $app->identifier,
    'version' => $app->version,
    'entry' => $app->entry,
    'myphp' => $app->myphp,
    'ios' => $app->ios,
];

// The shared macOS artwork has an 824 px white tile with a transparent
// surround and a shadow. Keep the mark at its tile-relative size. iPadOS
// supplies the mask and shadow itself, so extend the white field to the edge.
if (!extension_loaded('gd')) {
    throw new RuntimeException('iPad staging needs PHP GD to render the shared app icon.');
}
$source = imagecreatefrompng("$root/$app->icon");
if (!$source || imagesx($source) !== 1024 || imagesy($source) !== 1024) {
    throw new RuntimeException('Expected the 1024 px macOS app icon.');
}
$tile = imagecreatetruecolor(824, 824);
imagefill($tile, 0, 0, 0xffffff);
imagecopy($tile, $source, 92, 92, 192, 192, 640, 640);
$icon = imagecreatetruecolor(1024, 1024);
imagecopyresampled($icon, $tile, 0, 0, 0, 0, 1024, 1024, 824, 824);
$set = "$project/ios/Assets.xcassets/AppIcon.appiconset";
if (!mkdir($set, 0755, true) || !imagepng($icon, "$set/Icon.png")) {
    throw new RuntimeException('Cannot stage the iPad app icon.');
}
if (!copy("$root/ipad/PrivacyInfo.xcprivacy", "$project/ios/PrivacyInfo.xcprivacy")) {
    throw new RuntimeException('Cannot stage the iPad privacy manifest.');
}
$catalog = [
    'images' => [['filename' => 'Icon.png', 'idiom' => 'universal', 'platform' => 'ios', 'size' => '1024x1024']],
    'info' => ['author' => 'xcode', 'version' => 1],
];
foreach (["$set/Contents.json" => $catalog, "$project/myphp.json" => $target] as $path => $data) {
    if (!file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n")) {
        throw new RuntimeException("Cannot write $path");
    }
}
