<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Dock;
use MyPHP\UI\Image;

/**
 * Arc-style switchable App Icons, applied live to the macOS Dock via MyPHP\Dock::setIcon: ten styles of the one mark, each
 * a macOS app icon (an 824pt continuous-corner square in a 1024 canvas, its shadow under it; the glyph-only ones on white).
 */
final class BrowserAppIcons
{
    public const CATALOG = [
        'solid' => 'Solid',
        'gradient' => 'Gradient',
        'soft-light' => 'Soft Light',
        'dark-glow' => 'Dark Glow',
        'glass' => 'Glass',
        'soft-3d' => 'Soft 3D',
        'neon-outline' => 'Neon Outline',
        'multicolor' => 'Multicolor',
        'material' => 'Material',
        'dynamic-look' => 'Dynamic Look',
    ];
    /** The app's own icon (myphp.json's icon), and the one chosen when none is. */
    public const DEFAULT = 'multicolor';

    /** @var array<string, Image> */
    private static array $images = [];

    public static function valid(string $id): bool
    {
        return isset(self::CATALOG[$id]);
    }

    public static function path(string $id): string
    {
        $key = self::valid($id) ? $id : self::DEFAULT;
        return __DIR__ . '/../assets/icons/' . $key . '.png';
    }

    public static function previewImage(string $id): ?Image
    {
        $key = self::valid($id) ? $id : self::DEFAULT;
        if (isset(self::$images[$key])) {
            return self::$images[$key];
        }
        $file = self::path($key);
        if (!is_file($file)) {
            return null;
        }
        $bytes = @file_get_contents($file);
        if (!is_string($bytes) || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return null;
        }
        try {
            return self::$images[$key] = Image::fromBytes($bytes, 128);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Applies the chosen icon live to the macOS Dock (no-op safely when running headless). */
    public static function apply(string $id): bool
    {
        $file = self::path($id);
        if (!is_file($file)) {
            return false;
        }
        $bytes = @file_get_contents($file);
        if (!is_string($bytes) || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return false;
        }
        try {
            if (class_exists(Dock::class) && method_exists(Dock::class, 'setIcon')) {
                Dock::setIcon($bytes);
                return true;
            }
        } catch (\Throwable) {
        }
        return false;
    }
}
