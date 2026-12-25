<?php

declare(strict_types=1);

// The iPad target does not request location. Check the staged configuration
// and, independently, the merged and localized metadata of a built app.
$check = static function (mixed $info): void {
    if (!$info instanceof stdClass) {
        throw new RuntimeException('Expected an Info.plist dictionary.');
    }
    foreach ($info as $key => $value) {
        // Also cover platform/device variants (-iphoneos, ~ipad).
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
    $target = json_decode((string) file_get_contents(__DIR__ . '/../ipad/myphp.json'), flags: JSON_THROW_ON_ERROR);
    if (
        ($info->CFBundlePackageType ?? null) !== 'APPL'
        || ($info->UIDeviceFamily ?? null) !== [2]
        || ($info->CFBundleIdentifier ?? '') !== $target->identifier
    ) {
        throw new RuntimeException('Expected an iPad-only application.');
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
