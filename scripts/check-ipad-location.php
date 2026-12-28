<?php

declare(strict_types=1);

// Check the preview's declared capabilities in both staging and merged/localized bundle metadata.
$check = static function (mixed $info): void {
    if (!$info instanceof stdClass) {
        throw new RuntimeException('Expected an Info.plist dictionary.');
    }
    foreach ($info as $key => $value) {
        if (
            str_starts_with($key, 'com.apple.developer.web-browser')
            || str_starts_with($key, 'com.apple.developer.associated-domains')
            || str_starts_with($key, 'com.apple.developer.authentication-services.autofill-credential-provider')
        ) {
            throw new RuntimeException('Managed browser and credential privileges are not preview capabilities.');
        }
        // Also cover platform/device variants (-iphoneos, ~ipad).
        if (preg_match('/^UIApplicationSceneManifest(?:[-~]|$)/', $key)) {
            $roles = $value->UISceneConfigurations->UIWindowSceneSessionRoleApplication ?? null;
            if (
                $key !== 'UIApplicationSceneManifest'
                || ($value->UIApplicationSupportsMultipleScenes ?? null) !== true
                || !is_array($roles)
                || count($roles) !== 1
                || ($roles[0]->UISceneDelegateClassName ?? '') !== 'MyphpSceneDelegate'
                || ($roles[0]->UISceneConfigurationName ?? '') !== 'Default'
            ) {
                throw new RuntimeException('Expected the MyPHP scene delegate for every iPad window.');
            }
        }
        if (preg_match('/^CFBundleURLTypes(?:[-~]|$)/', $key)) {
            // Public draft scheme only. HTTP(S) requires a separate, managed browser target.
            if (
                !is_array($value)
                || count($value) !== 1
                || ($value[0]->CFBundleURLSchemes ?? null) !== ['agcbrowser']
            ) {
                throw new RuntimeException('Unexpected iPad preview URL registration.');
            }
        }
        if (
            str_starts_with($key, 'com.apple.developer.icloud-')
            || str_starts_with($key, 'com.apple.developer.ubiquity-')
        ) {
            throw new RuntimeException('Cloud storage is not enabled for the iPad preview.');
        }
        if (str_starts_with($key, 'NSLocation')) {
            throw new RuntimeException('Location declaration in iPad browser metadata: ' . $key);
        }
        if (
            preg_match('/^UIBackgroundModes(?:[-~]|$)/', $key)
            && (!is_array($value) || in_array('location', $value, true))
        ) {
            throw new RuntimeException('Unexpected iPad background location mode or invalid modes.');
        }
    }
};

$read = static function (string $path): mixed {
    $command = '/usr/bin/plutil -convert json -o - -- ' . escapeshellarg($path);
    exec($command, $lines, $status);
    if ($status !== 0) {
        throw new RuntimeException('Cannot inspect ' . basename($path));
    }
    return json_decode(implode("\n", $lines), flags: JSON_THROW_ON_ERROR);
};

try {
    $path = $argv[1] ?? '';
    if ($argc !== 2 || !is_dir($path)) {
        throw new RuntimeException('Expected a staged iPad project or an iOS .app directory.');
    }
    $bundle = str_ends_with(strtolower(rtrim($path, '/')), '.app') || is_file("$path/Info.plist");
    if (!$bundle) {
        $config = json_decode((string) file_get_contents("$path/myphp.json"), flags: JSON_THROW_ON_ERROR);
        $check($config->ios->infoPlist ?? null);
        exit(0);
    }
    $info = $read("$path/Info.plist");
    $check($info);
    $target = json_decode((string) file_get_contents(__DIR__ . '/../myphp.json'), flags: JSON_THROW_ON_ERROR);
    if (
        !isset($info->UIApplicationSceneManifest)
        || ($info->CFBundlePackageType ?? null) !== 'APPL'
        || ($info->UIDeviceFamily ?? null) !== [2]
        || ($info->CFBundleIdentifier ?? '') !== $target->identifier
    ) {
        throw new RuntimeException('Expected an iPad-only application.');
    }
    // The signing profile, not the Info.plist, controls WebAuthn browser privileges.
    // Metadata-only test directories have no executable or signature.
    if (isset($info->CFBundleExecutable) || is_dir("$path/_CodeSignature")) {
        if (
            ($info->CFBundleDisplayName ?? null) !== $target->name
            || ($info->CFBundleName ?? null) !== $target->name
            || ($info->BGTaskSchedulerPermittedIdentifiers ?? null) !== [$target->identifier . '.myphp.download.*']
            || ($info->{'CFBundleIcons~ipad'}->CFBundlePrimaryIcon->CFBundleIconName ?? null) !== 'AppIcon'
            || !is_file("$path/Assets.car")
        ) {
            throw new RuntimeException(
                'Missing iPad identity or icon catalog; rebuild with the matching MyPHP launcher.',
            );
        }
        $bundlePath = escapeshellarg(realpath($path) ?: throw new RuntimeException('No application path.'));
        exec("/usr/bin/codesign --verify --strict --deep $bundlePath 2>&1", $output, $status);
        if ($status !== 0) {
            throw new RuntimeException('Invalid iPad application signature.');
        }
        $entitlements = [];
        exec("/usr/bin/codesign -d --xml --entitlements - $bundlePath 2>/dev/null", $entitlements, $status);
        if ($status !== 0) {
            throw new RuntimeException('Cannot inspect signed entitlements.');
        }
        if ($entitlements !== []) {
            $file = tempnam(sys_get_temp_dir(), 'agc-capabilities-');
            if ($file === false) {
                throw new RuntimeException('Missing entitlement inspection path.');
            }
            try {
                file_put_contents($file, implode("\n", $entitlements));
                $check($read($file));
            } finally {
                unlink($file);
            }
        }
    }
    foreach (new DirectoryIterator($path) as $entry) {
        if ($entry->isDir() && $entry->getExtension() === 'lproj') {
            $localized = $entry->getPathname() . '/InfoPlist.strings';
            if (file_exists($localized)) {
                $check($read($localized));
            }
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
