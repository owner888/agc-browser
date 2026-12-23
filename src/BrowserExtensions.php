<?php

declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;
use RuntimeException;

/** Browser Extension manifest validator, permission consent describer, and safe staging store (ref: Nook ExtensionManager & ExtensionsSettingsView). */
final class BrowserExtensions
{
    public const MAX_MANIFEST_BYTES = 262144;

    private const PERMISSION_LABELS = [
        'tabs' => 'Read your open tabs and browsing activity',
        'activeTab' => 'Access the current tab when you click the extension',
        'cookies' => 'Read and modify cookies on websites',
        'history' => 'Read and change your browsing history',
        'bookmarks' => 'Read and change your bookmarks',
        'downloads' => 'Manage your downloads',
        'storage' => 'Store extension settings locally',
        'clipboardRead' => 'Read data you copy and paste',
        'clipboardWrite' => 'Modify data you copy and paste',
        'notifications' => 'Display system notifications',
        'webRequest' => 'Observe and analyze network traffic',
        'declarativeNetRequest' => 'Block or modify network requests',
        'scripting' => 'Inject scripts into websites',
        'nativeMessaging' => 'Communicate with cooperating native applications',
    ];

    /** The selected trusted store listing only; never infer an ID from a download URL or page text. */
    public static function webStoreId(string $url): ?string
    {
        $p = parse_url($url);
        if (
            !is_array($p)
            || strtolower($p['scheme'] ?? '') !== 'https'
            || strtolower($p['host'] ?? '') !== 'chromewebstore.google.com'
            || ($p['port'] ?? 443) !== 443
            || isset($p['user'])
            || isset($p['pass'])
        ) {
            return null;
        }
        return preg_match('~^/detail/(?:[^/]+/)?([a-p]{32})$~D', $p['path'] ?? '', $m) === 1 ? $m[1] : null;
    }

    /** Extracts the ZIP payload from a Chrome CRX2 or CRX3 package into a temporary .zip file. */
    public static function stripCrxToZip(string $crxPath): string
    {
        $raw = @file_get_contents($crxPath);
        if (!is_string($raw) || strlen($raw) < 16 || substr($raw, 0, 4) !== 'Cr24') {
            throw new InvalidArgumentException('Invalid CRX extension package header.');
        }
        $ver = unpack('V', substr($raw, 4, 4))[1] ?? 0;
        if ($ver === 2) {
            $pubLen = unpack('V', substr($raw, 8, 4))[1] ?? 0;
            $sigLen = unpack('V', substr($raw, 12, 4))[1] ?? 0;
            $offset = 16 + $pubLen + $sigLen;
        } elseif ($ver === 3) {
            $hdrLen = unpack('V', substr($raw, 8, 4))[1] ?? 0;
            $offset = 12 + $hdrLen;
        } else {
            throw new InvalidArgumentException('This CRX package version is not supported.');
        }
        if ($offset >= strlen($raw) || substr($raw, $offset, 2) !== 'PK') {
            throw new InvalidArgumentException('CRX archive does not contain a valid ZIP payload.');
        }
        $tmpZip = rtrim(sys_get_temp_dir(), '/') . '/agc-crx-' . bin2hex(random_bytes(6)) . '.zip';
        file_put_contents($tmpZip, substr($raw, $offset));
        return $tmpZip;
    }

    /** Inspects an unpacked extension folder, a .zip archive, or a Chrome .crx (CRX2/CRX3) package.
     * @return array{name:string,version:string,manifestVersion:int,description:string,permissions:list<string>,hostPermissions:list<string>,popup:?string,sourcePath:string} */
    public static function inspectSource(string $path): array
    {
        if (is_file($path) && str_ends_with(strtolower($path), '.crx')) {
            $tmpZip = self::stripCrxToZip($path);
            try {
                return self::inspectSource($tmpZip);
            } finally {
                @unlink($tmpZip);
            }
        }
        if (is_file($path) && str_ends_with(strtolower($path), '.zip')) {
            if (!class_exists(\ZipArchive::class)) {
                throw new RuntimeException('ZIP extension support is unavailable in this PHP build');
            }
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                throw new InvalidArgumentException('Could not open extension ZIP archive.');
            }
            $tmp = rtrim(sys_get_temp_dir(), '/') . '/agc-ext-unzip-' . bin2hex(random_bytes(6));
            mkdir($tmp, 0700, true);
            try {
                for ($i = 0; $i < $zip->numFiles && $i < 2000; ++$i) {
                    $entry = $zip->getNameIndex($i);
                    if (
                        !is_string($entry)
                        || $entry === ''
                        || str_starts_with($entry, '/')
                        || str_contains($entry, '..')
                    ) {
                        continue;
                    }
                    $target = $tmp . '/' . $entry;
                    if (str_ends_with($entry, '/')) {
                        if (!is_dir($target)) {
                            @mkdir($target, 0700, true);
                        }
                    } else {
                        $parent = dirname($target);
                        if (!is_dir($parent)) {
                            @mkdir($parent, 0700, true);
                        }
                        $stream = $zip->getStream($entry);
                        if ($stream !== false) {
                            file_put_contents($target, stream_get_contents($stream, 4 * 1024 * 1024));
                            fclose($stream);
                        }
                    }
                }
            } finally {
                $zip->close();
            }
            // Handle single top-level wrapper folder inside ZIP if present.
            if (!is_file($tmp . '/manifest.json')) {
                foreach (scandir($tmp) ?: [] as $sub) {
                    if ($sub !== '.' && $sub !== '..' && is_file("$tmp/$sub/manifest.json")) {
                        return self::inspectDirectory("$tmp/$sub");
                    }
                }
            }
            return self::inspectDirectory($tmp);
        }
        return self::inspectDirectory($path);
    }

    /** Validates an unpacked extension directory's manifest.json and returns normalized metadata.
     * @return array{name:string,version:string,manifestVersion:int,description:string,permissions:list<string>,hostPermissions:list<string>,sourcePath:string} */
    public static function inspectDirectory(string $dir): array
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException('Extension folder does not exist.');
        }
        $manifestPath = $real . '/manifest.json';
        if (!is_file($manifestPath) || is_link($manifestPath) || filesize($manifestPath) > self::MAX_MANIFEST_BYTES) {
            throw new InvalidArgumentException('Missing or oversized manifest.json in extension folder.');
        }
        $data = json_decode((string) @file_get_contents($manifestPath), true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('Invalid JSON in manifest.json.');
        }
        $mv = (int) ($data['manifest_version'] ?? 0);
        if ($mv !== 2 && $mv !== 3) {
            throw new InvalidArgumentException('Only Chrome Manifest V2 and V3 extensions are supported.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        $version = trim((string) ($data['version'] ?? ''));
        if ($name === '' || strlen($name) > 120 || $version === '' || strlen($version) > 40) {
            throw new InvalidArgumentException('Extension manifest must declare a valid name and version.');
        }
        $desc = trim(substr((string) ($data['description'] ?? ''), 0, 300));
        $perms = [];
        $hosts = [];
        foreach (is_array($data['permissions'] ?? null) ? $data['permissions'] : [] as $p) {
            if (!is_string($p) || trim($p) === '') {
                continue;
            }
            $p = trim($p);
            if ($p === '<all_urls>' || str_contains($p, '://')) {
                $hosts[] = $p;
            } else {
                $perms[] = $p;
            }
        }
        foreach (is_array($data['host_permissions'] ?? null) ? $data['host_permissions'] : [] as $hp) {
            if (is_string($hp) && trim($hp) !== '') {
                $hosts[] = trim($hp);
            }
        }
        $popup = null;
        foreach ([
            $data['action']['default_popup'] ?? null,
            $data['browser_action']['default_popup'] ?? null,
            $data['page_action']['default_popup'] ?? null,
        ] as $cand) {
            if (is_string($cand) && trim($cand) !== '' && !str_contains($cand, '..') && !str_starts_with($cand, '/')) {
                $popup = ltrim(trim($cand), './');
                break;
            }
        }
        return [
            'name' => $name,
            'version' => $version,
            'manifestVersion' => $mv,
            'description' => $desc,
            'permissions' => array_values(array_unique($perms)),
            'hostPermissions' => array_values(array_unique($hosts)),
            'popup' => $popup,
            'sourcePath' => $real,
        ];
    }

    /** Translates manifest permissions & host patterns into human-readable consent lines.
     * @param list<string> $permissions @param list<string> $hostPermissions @return list<string> */
    public static function describePermissions(array $permissions, array $hostPermissions): array
    {
        $lines = [];
        foreach ($hostPermissions as $hp) {
            if ($hp === '<all_urls>' || $hp === '*://*/*' || $hp === 'http://*/*' || $hp === 'https://*/*') {
                $lines[] = String(localized: 'Read and change all your data on all websites');
            } else {
                $lines[] = String(localized: 'Read and change your data on {site}', site: $hp);
            }
        }
        foreach ($permissions as $p) {
            $lines[] = isset(self::PERMISSION_LABELS[$p])
                ? String(localized: self::PERMISSION_LABELS[$p])
                : String(localized: 'Use browser permission: {permission}', permission: $p);
        }
        return array_values(array_unique($lines));
    }

    /** Safely copies an unpacked extension directory into $destDir (rejecting symlinks). */
    public static function stageDirectory(string $sourceDir, string $destDir): void
    {
        $realSrc = realpath($sourceDir);
        if ($realSrc === false || !is_dir($realSrc)) {
            throw new RuntimeException('Extension source directory unavailable');
        }
        if (!is_dir($destDir) && !@mkdir($destDir, 0700, true)) {
            throw new RuntimeException('Could not create extension directory');
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($realSrc, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isLink()) {
                continue;
            } // never copy symlinks from untrusted extensions
            $rel = substr($item->getPathname(), strlen($realSrc) + 1);
            if ($rel === '' || str_contains($rel, '..')) {
                continue;
            }
            $target = $destDir . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    @mkdir($target, 0700, true);
                }
            } else {
                @copy($item->getPathname(), $target);
            }
        }
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
