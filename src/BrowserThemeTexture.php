<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Image;
use MyPHP\UI\NoiseTexture;

/** Thin adapter delegating Space background noise tiles to reusable MyPHP\UI\NoiseTexture. */
final class BrowserThemeTexture
{
    public static function image(string $kind): Image
    {
        return NoiseTexture::image($kind);
    }
}
