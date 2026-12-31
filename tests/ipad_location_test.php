<?php

declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with myphp test.')) . '/tests/Headless.php';

use function MyPHP\Tests\same;

$root = dirname(__DIR__);
$verify = static function (string $dir) use ($root): int {
    $script = escapeshellarg("$root/scripts/check-ipad-location.php");
    exec(escapeshellarg(PHP_BINARY) . " $script " . escapeshellarg($dir) . ' 2>&1', $output, $status);
    return $status;
};
same(0, $verify($root), 'iPad target has no location request');
$dir = sys_get_temp_dir() . '/agc-location-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$bundle = "$dir/Probe.app";
try {
    $write = static function (mixed $info) use ($dir): void {
        file_put_contents("$dir/myphp.json", json_encode(['ios' => ['infoPlist' => $info]], JSON_THROW_ON_ERROR));
    };
    $write(['NSLocalNetworkUsageDescription' => 'Fixture', 'UIBackgroundModes' => ['audio']]);
    same(0, $verify($dir), 'local network usage is not a location request');
    foreach ([
        ['UIApplicationSceneManifest' => ['UIApplicationSupportsMultipleScenes' => true]],
        ['UIApplicationSceneManifest~ipad' => ['UIApplicationSupportsMultipleScenes' => 'false']],
        ['CFBundleURLTypes' => [['CFBundleURLSchemes' => ['agcbrowser', 'https']]]],
        ['CFBundleURLTypes-iphoneos' => [['CFBundleURLSchemes' => ['http']]]],
        ['CFBundleURLTypes' => [['CFBundleURLSchemes' => ['agcbrowser']], ['CFBundleURLSchemes' => ['other']]]],
        ['com.apple.developer.icloud-services' => ['CloudKit']],
        ['com.apple.developer.icloud-container-identifiers' => ['iCloud.example.invalid']],
        ['com.apple.developer.ubiquity-kvstore-identifier' => 'fixture'],
        ['com.apple.developer.web-browser' => true],
        ['com.apple.developer.web-browser.public-key-credential' => true],
        ['com.apple.developer.associated-domains' => ['webcredentials:example.invalid']],
        ['com.apple.developer.authentication-services.autofill-credential-provider' => true],
        ['NSLocationWhenInUseUsageDescription' => ''],
        ['NSLocationAlwaysAndWhenInUseUsageDescription~ipad' => 'Fixture'],
        ['NSLocationTemporaryUsageDescriptionDictionary' => ['key' => 'Fixture']],
        ['NSLocationUsageDescription-iphoneos' => 'Fixture'],
        ['UIBackgroundModes' => ['audio', 'location']],
        ['UIBackgroundModes~ipad' => ['location']],
        ['UIBackgroundModes' => 'location'],
        null,
    ] as $i => $invalid) {
        $write($invalid);
        same(1, $verify($dir), "reject unsafe or malformed metadata $i");
    }
    if (PHP_OS_FAMILY === 'Darwin') {
        mkdir("$bundle/en.lproj", 0700, true);
        $plist = "$bundle/Info.plist";
        $strings = "$bundle/en.lproj/InfoPlist.strings";
        $target = json_decode((string) file_get_contents("$root/myphp.json"), flags: JSON_THROW_ON_ERROR);
        $stage = "$dir/staged";
        mkdir($stage);
        try {
            $identity = escapeshellarg("$root/scripts/stage-ipad-identity.php");
            exec(escapeshellarg(PHP_BINARY) . " $identity " . escapeshellarg($stage), $output, $exit);
            same(0, $exit, 'derive the iPad identity from the shared app configuration');
            $config = json_decode((string) file_get_contents("$stage/myphp.json"), flags: JSON_THROW_ON_ERROR);
            same($target->identifier, $config->identifier, 'same bundle identifier as macOS');
            same($target->name, $config->name, 'same display name as macOS');
            same($target->version, $config->version, 'same app version as macOS');
            same('26.0', $config->ios->minimumVersion ?? null, 'minimum matches the supported iPadOS versions');
            same(
                file_get_contents("$root/ipad/PrivacyInfo.xcprivacy"),
                @file_get_contents("$stage/ios/PrivacyInfo.xcprivacy"),
                'stage the reviewed iPad privacy manifest',
            );
            same(false, isset($config->chromium) || isset($config->macos), 'no desktop engine or permissions');
            same(0, $verify($stage), 'staged iPad capabilities');
            $image = "$stage/ios/Assets.xcassets/AppIcon.appiconset/Icon.png";
            $png = (string) file_get_contents($image);
            same([1024, 1024], array_slice(getimagesize($image), 0, 2), 'full-size iOS icon');
            same(2, ord($png[25]), 'RGB PNG without alpha channel');
            $icon = imagecreatefrompng($image);
            same(0xffffff, imagecolorat($icon, 0, 0), 'let the system mask the white tile');
            $accent = imagecolorat($icon, 634, 534);
            same(
                true,
                ($accent >> 16) > 224 && (($accent >> 8) & 255) < 136 && ($accent & 255) > 128 && ($accent & 255) < 224,
                'iPad icon keeps the pink arc from the shared Multicolor artwork',
            );
        } finally {
            MyPHP\Tests\removeTree($stage);
        }
        $info = (array) $target->ios->infoPlist;
        same(true, $info['MyPHPWebKitSystemLocationOnIOS26'] ?? null, 'explicit WebKit system location policy on 26');
        same(
            ['processing', 'audio'],
            $info['UIBackgroundModes'] ?? null,
            'continued downloads and media playback only, no background location',
        );
        same(
            [$target->identifier . '.myphp.download.*'],
            $info['BGTaskSchedulerPermittedIdentifiers'] ?? null,
            'only the current app download prefix is permitted',
        );
        same(
            false,
            isset($info['NSPhotoLibraryUsageDescription']),
            'saving a web image does not require Photos read access',
        );
        foreach ([
            'NSPhotoLibraryAddUsageDescription',
            'NSCameraUsageDescription',
            'NSMicrophoneUsageDescription',
        ] as $key) {
            same(true, is_string($info[$key] ?? null) && trim($info[$key]) !== '', "required media purpose $key");
        }
        same(['agcbrowser'], $info['CFBundleURLTypes'][0]->CFBundleURLSchemes, 'only the explicit review scheme');
        same(true, $info['UIApplicationSupportsIndirectInputEvents'], 'native pointer input is enabled');
        same(true, $info['UIApplicationSceneManifest']->UIApplicationSupportsMultipleScenes, 'independent scene hosts');
        $base =
            [
                'CFBundlePackageType' => 'APPL',
                'CFBundleIdentifier' => $target->identifier,
            ] + $info;
        file_put_contents($plist, json_encode($base, JSON_THROW_ON_ERROR));
        exec('/usr/bin/plutil -convert binary1 -- ' . escapeshellarg($plist), $lines, $status);
        same(0, $status, 'created binary metadata, not an application');
        file_put_contents($strings, '"CFBundleDisplayName" = "Preview";');
        same(0, $verify($bundle), 'accept clean merged and localized dictionaries');
        file_put_contents($strings, '"NSLocationWhenInUseUsageDescription" = "Fixture";');
        same(1, $verify($bundle), 'localization cannot introduce a purpose string');
        unlink($strings);
        file_put_contents($plist, json_encode([
            ...$base,
            'UIBackgroundModes' => ['processing', 'location'],
        ], JSON_THROW_ON_ERROR));
        same(1, $verify($bundle), 'reject location in final metadata despite clean project');
        foreach ([
            ['UIApplicationSceneManifest' => ['UIApplicationSupportsMultipleScenes' => true]],
            ['CFBundleURLTypes' => [['CFBundleURLSchemes' => ['https', 'http']]]],
            ['CFBundleExecutable' => 'Unsigned'],
        ] as $unexpected) {
            file_put_contents($plist, json_encode($unexpected + $base, JSON_THROW_ON_ERROR));
            same(1, $verify($bundle), 'reject unsupported merged capabilities');
        }
        file_put_contents($plist, 'not a plist');
        same(1, $verify($bundle), 'unreadable metadata fails closed');
    }
} finally {
    if (is_dir($bundle)) {
        @unlink("$bundle/en.lproj/InfoPlist.strings");
        @unlink("$bundle/Info.plist");
        rmdir("$bundle/en.lproj");
        rmdir($bundle);
    }
    unlink("$dir/myphp.json");
    rmdir($dir);
}
