<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Product record IDs keep their existing 128-bit lowercase hex representation on every engine. */
final class BrowserId
{
    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function valid(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }
}
