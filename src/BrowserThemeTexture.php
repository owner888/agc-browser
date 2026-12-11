<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Image;

/** Four periodic, app-owned noise tiles. Generated once, not a new texture
 * or a per-pixel calculation on each frame. RGBA is premultiplied. */
final class BrowserThemeTexture
{
    private const SIZE = ['grain' => 256, 'sand' => 192, 'denim' => 300, 'tweed' => 128];
    /** @var array<string,Image> */
    private static array $tiles = [];

    public static function image(string $kind): Image
    {
        if (isset(self::$tiles[$kind])) { return self::$tiles[$kind]; }
        $n = self::SIZE[$kind] ?? throw new \InvalidArgumentException('Unknown theme texture');
        if (method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'generateNoiseTile')
            && ($native = \MyPHP\Plugins\Chromium\Runtime::generateNoiseTile($kind, $n)) !== null) {
            $tile = Image::fromPixels($n, $n, $native); $tile->pixelated();
            return self::$tiles[$kind] = $tile;
        }
        $noise = new \Random\Randomizer(new \Random\Engine\Mt19937(73419 + $n));
        $samples = $noise->getBytes($n * $n);
        $out = '';
        for ($y = 0; $y < $n; ++$y) {
            for ($x = 0; $x < $n; ++$x) {
                $v = ord($samples[$y * $n + $x]) / 255 - 0.5;
                if ($kind === 'sand') {
                    $sum = 0;
                    for ($dy = -1; $dy <= 1; ++$dy) {
                        $row = (($y + $dy + $n) % $n) * $n;
                        for ($dx = -1; $dx <= 1; ++$dx) { $sum += ord($samples[$row + ($x + $dx + $n) % $n]); }
                    }
                    $v = ($sum / (9 * 255) - 0.5) * 3;
                } elseif ($kind === 'denim') {
                    $sum = 0;
                    for ($d = -4; $d <= 4; ++$d) { $sum += ord($samples[(($y + $d + $n) % $n) * $n + ($x + $d + $n) % $n]); }
                    $v = ($sum / (9 * 255) - 0.5) * 3.5;
                } elseif ($kind === 'tweed') {
                    // Alternating warp and weft bands with a little irregular fiber.
                    $warp = intdiv($x, 4) % 2; $weft = intdiv($y, 4) % 2;
                    $v = ($warp + $weft - 1) * 0.22 + $v * 0.7;
                } else { $v *= 1.35; }
                $a = chr((int)round(255 * min(1, abs($v) * 2)));
                $p = $v > 0 ? $a : "\0";
                $out .= $p . $p . $p . $a;
            }
        }
        $tile = Image::fromPixels($n, $n, $out); $tile->pixelated();
        return self::$tiles[$kind] = $tile;
    }
}
