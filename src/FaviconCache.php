<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\UI\Image;

/** Session-only, profile + origin scoped image cache; accessed on navigation, not every frame. */
final class FaviconCache
{
    public const LIMIT = 200;

    /** @var array<string, array{image:Image,digest:string,png:?string}> oldest to newest */
    private array $images = [];

    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    public static function scoped(?string $profileId, ?string $origin): ?string
    {
        return $origin === null ? null : ($profileId === null ? $origin : $profileId . '|' . $origin);
    }

    public function clear(): void
    {
        $this->images = [];
    }

    public function get(?string $origin): ?Image
    {
        if ($origin === null || !isset($this->images[$origin])) {
            return null;
        }
        $entry = $this->images[$origin];
        unset($this->images[$origin]);
        $this->images[$origin] = $entry;
        return $entry['image'];
    }

    /** Like get(), but without moving the entry to the newest position. For views that look icons up on every frame, such as the Library's rows. */
    public function peek(?string $origin): ?Image
    {
        return $origin === null ? null : $this->images[$origin]['image'] ?? null;
    }

    public function matching(string $origin, string $digest): ?Image
    {
        return ($this->images[$origin]['digest'] ?? null) === $digest ? $this->get($origin) : null;
    }

    public function png(?string $origin): ?string
    {
        return $origin === null ? null : $this->images[$origin]['png'] ?? null;
    }

    public function put(string $origin, Image $image, string $digest, ?string $png = null): void
    {
        unset($this->images[$origin]);
        $this->images[$origin] = ['image' => $image, 'digest' => $digest, 'png' => $png];
        if (count($this->images) > self::LIMIT) {
            unset($this->images[array_key_first($this->images)]);
        }
    }
}
