<?php
declare(strict_types=1);

namespace AgcBrowser;

/** App-owned chrome colors. Coordinates are normalized to the editor canvas;
 * the system appearance is never changed by a Space. */
final class BrowserTheme
{
    public function __construct(public float $x = 0.5, public float $y = 0.5, public float $intensity = 0.6,
        public int $colors = 1, public bool $complementary = false)
    {
        if (!self::unit($x) || !self::unit($y) || !self::unit($intensity) || $colors < 1 || $colors > 3) {
            throw new \InvalidArgumentException('Invalid Space theme');
        }
    }

    private static function unit(float $v): bool { return is_finite($v) && $v >= 0 && $v <= 1; }
    public function hue(): float { return atan2(0.5 - $this->y, $this->x - 0.5); }
    public function saturation(): float { return min(1, 2 * hypot($this->x - 0.5, $this->y - 0.5)); }
    /** @return list<float> hues in radians */
    public function hues(): array
    {
        $offsets = match ($this->colors) {
            1 => [0],
            2 => [0, $this->complementary ? 180 : 40],
            3 => $this->complementary ? [0, 150, 210] : [0, 40, -40],
        };
        return array_map(fn(int $offset) => $this->hue() + deg2rad($offset), $offsets);
    }
    /** @return list<array{float,float}> canvas centers, key then companion colors */
    public function points(): array
    {
        $points = [[$this->x, $this->y]]; $radius = $this->saturation() / 2;
        foreach (array_slice($this->hues(), 1) as $h) { $points[] = [0.5 + $radius * cos($h), 0.5 - $radius * sin($h)]; }
        return $points;
    }
    public function accent(): int { return self::rgb(0.64, 0.16 * $this->saturation(), $this->hue()); }
    public function puck(float $h, bool $dark): int
    {
        $s = $this->saturation();
        return self::rgb($dark ? 0.12 + 0.56 * $s : 0.99 - 0.27 * $s, 0.17 * $s, $h);
    }
    /** One point still has a top-to-bottom lightness gradient; companion
     * points become additional stops, not overlapping native controls. */
    public function stops(bool $dark, bool $active = true): array
    {
        $s = $this->saturation() * (0.25 + 0.75 * $this->intensity) * ($active ? 1 : 0.55);
        $l = $dark ? 0.21 + 0.17 * $s : 0.955 - 0.11 * $s;
        $c = ($dark ? 0.13 : 0.11) * $s;
        if ($this->colors === 1) { return [self::rgb($l + 0.025, $c, $this->hue()), self::rgb($l - 0.02, $c, $this->hue())]; }
        return array_map(static fn(float $h) => self::rgb($l, $c, $h), $this->hues());
    }

    /** Standard OKLab inverse transform and sRGB transfer function. Reduce
     * chroma for out-of-gamut colors while preserving hue and lightness. */
    private static function rgb(float $l, float $c, float $h): int
    {
        $linear = static function (float $chroma) use ($l, $h): array {
            $a = $chroma * cos($h); $b = $chroma * sin($h);
            $p = ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
            $q = ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
            $r = ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
            return [4.0767416621 * $p - 3.3077115913 * $q + 0.2309699292 * $r,
                -1.2684380046 * $p + 2.6097574011 * $q - 0.3413193965 * $r,
                -0.0041960863 * $p - 0.7034186147 * $q + 1.7076147010 * $r];
        };
        $v = $linear($c);
        if (min($v) < 0 || max($v) > 1) {
            $lo = 0.0; $hi = $c;
            for ($i = 0; $i < 16; ++$i) {
                $mid = ($lo + $hi) / 2; $test = $linear($mid);
                if (min($test) >= 0 && max($test) <= 1) { $lo = $mid; } else { $hi = $mid; }
            }
            $v = $linear($lo);
        }
        $byte = static fn(float $n) => (int)round(255 * max(0, min(1, $n <= 0.0031308 ? $n * 12.92 : 1.055 * $n ** (1 / 2.4) - 0.055)));
        return ($byte($v[0]) << 16) | ($byte($v[1]) << 8) | $byte($v[2]);
    }
}
