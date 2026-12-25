<?php

declare(strict_types=1);

namespace AgcBrowser;

use InvalidArgumentException;

final class NavigationInput
{
    public const string DUCKDUCKGO_HTML = 'https://html.duckduckgo.com/html/?q={q}';

    /** Strict navigation target, also used for links opened by the browser.
     * Never turn a forbidden URL or embedded credentials into a search query. */
    public static function url(string $input): string
    {
        $url = trim($input);
        if ($url === '' || $url === 'about:blank') {
            return 'about:blank';
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('Enter an HTTP(S) address without spaces.');
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $url, $m) && !self::hostPort($url)) {
            $url = strtolower($m[1]) . substr($url, strlen($m[1]));
        } else {
            if (!self::looksLikeHost($url)) {
                throw new InvalidArgumentException('Enter a website address.');
            }
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || str_contains($url, '\\')
        ) {
            throw new InvalidArgumentException('Only HTTP(S) addresses without embedded credentials are supported.');
        }
        return $url;
    }

    /** Presentation only; the strict URL parser still validates submission. */
    public static function isAddress(string $input): bool
    {
        try {
            return self::url($input) !== 'about:blank';
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Omnibox only: ordinary text uses Site Search keywords or the configured search engine. No network work here.
     * @param list<array{id:string,keyword:string,name:string,template:string}> $siteSearches */
    public static function resolve(
        string $input,
        string $searchEngine = 'google',
        array $siteSearches = [],
        bool $scriptless = false,
    ): string {
        $text = trim($input);
        if ($text === '' || $text === 'about:blank') {
            return 'about:blank';
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Remove control characters from the address or search.');
        }
        // Explicit URLs, host-like input and credential-shaped input are
        // validated locally, even if malformed. Do not send them to a search engine.
        if (
            preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $text)
            || str_starts_with($text, '/')
            || str_starts_with($text, '\\')
            || !str_contains($text, ' ') && (str_contains($text, '@') || self::looksLikeHost($text))
        ) {
            return self::url($text);
        }
        if ($siteSearches !== [] && ($siteUrl = BrowserRouting::resolveSiteSearch($text, $siteSearches)) !== null) {
            return $siteUrl;
        }
        $template =
            BrowserPreferences::SEARCH_ENGINES[$searchEngine]['template']
            ?? BrowserPreferences::SEARCH_ENGINES['google']['template'];
        if ($scriptless && $searchEngine === 'duckduckgo') {
            // Its standard page redirects to another origin without JS.
            // Start at the selected provider's HTML endpoint instead.
            $template = self::DUCKDUCKGO_HTML;
        }
        return str_replace('{q}', rawurlencode($text), $template);
    }

    private static function hostPort(string $text): bool
    {
        return preg_match('~^[^/:?#]+:\d+(?:[/?#]|$)~D', $text) === 1 && self::looksLikeHost($text);
    }

    private static function looksLikeHost(string $text): bool
    {
        // parse_url may replace high bytes in a Unicode host under the C
        // locale. Inspect the original authority while using it for port validation.
        if (!is_array(parse_url('https://' . $text))) {
            return false;
        }
        $authority = substr($text, 0, strcspn($text, '/?#'));
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/D', $authority, $m)) {
            return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
        if (!preg_match('/^([^:]+)(?::\d+)?$/D', $authority, $m)) {
            return false;
        }
        $host = $m[1];
        if (strcasecmp($host, 'localhost') === 0 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        // Unicode domain labels are normalized by Chromium itself. Require a
        // dotted hostname, not arbitrary punctuation or a search sentence.
        return (
            preg_match('/\A(?:[\pL\pN](?:[\pL\pN-]*[\pL\pN])?\.)+[\pL\pN](?:[\pL\pN-]*[\pL\pN])?\.?\z/u', $host) === 1
        );
    }
}
