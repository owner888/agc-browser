<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Dock;
use MyPHP\UI\Image;

/** Arc-style switchable App Icons (6 cohesive PNG variants, applied live to macOS Dock via MyPHP\Dock::setIcon). */
final class BrowserAppIcons
{
    public const CATALOG = [
        'classic' => 'Classic',
        'midnight' => 'Midnight',
        'emerald' => 'Emerald',
        'sunset' => 'Sunset',
        'hologram' => 'Hologram',
        'blueprint' => 'Blueprint',
    ];

    /** @var array<string, Image> */
    private static array $images = [];

    public static function valid(string $id): bool
    {
        return isset(self::CATALOG[$id]);
    }

    public static function path(string $id): string
    {
        $key = self::valid($id) ? $id : 'classic';
        return __DIR__ . '/../assets/icons/' . $key . '.png';
    }

    public static function previewImage(string $id): ?Image
    {
        $key = self::valid($id) ? $id : 'classic';
        if (isset(self::$images[$key])) { return self::$images[$key]; }
        $file = self::path($key);
        if (!is_file($file)) { return null; }
        $bytes = @file_get_contents($file);
        if (!is_string($bytes) || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) { return null; }
        try { return self::$images[$key] = Image::fromBytes($bytes, 128); }
        catch (\Throwable) { return null; }
    }

    /** Applies the chosen icon live to the macOS Dock (no-op safely when running headless). */
    public static function apply(string $id): bool
    {
        $file = self::path($id);
        if (!is_file($file)) { return false; }
        $bytes = @file_get_contents($file);
        if (!is_string($bytes) || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) { return false; }
        try {
            if (class_exists(Dock::class) && method_exists(Dock::class, 'setIcon')) {
                Dock::setIcon($bytes);
                return true;
            }
        } catch (\Throwable) {}
        return false;
    }
}
