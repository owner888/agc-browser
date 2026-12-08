<?php
declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;

final class NavigationInput
{
    /** First preview accepts an HTTP(S) address, not a search query or credentials. */
    public static function url(string $input): string
    {
        $url = trim($input);
        if ($url === '' || $url === 'about:blank') { return 'about:blank'; }
        if (preg_match('/[\x00-\x20\x7f]/', $url)) { throw new InvalidArgumentException('Enter an HTTP(S) address without spaces.'); }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $url, $m)) {
            $url = strtolower($m[1]) . substr($url, strlen($m[1]));
        } else {
            if (!str_contains($url, '.')) { throw new InvalidArgumentException('Enter a website address. Web search is not available in this preview.'); }
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Only HTTP(S) addresses without embedded credentials are supported.');
        }
        return $url;
    }
}
