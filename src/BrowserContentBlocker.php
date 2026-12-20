<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Built-in Ad & Tracker Blocker, per-site allowlist, tracking parameter stripper, and redirect-page skipper (ref: Nook NookBlocker). */
final class BrowserContentBlocker
{
    /** Default curated ad & tracker host blocklist (exact & subdomain matched). */
    public const DEFAULT_BLOCKED_DOMAINS = [
        'doubleclick.net',
        'googlesyndication.com',
        'googleadservices.com',
        'adservice.google.com',
        'pagead2.googlesyndication.com',
        'google-analytics.com',
        'googletagmanager.com',
        'amazon-adsystem.com',
        'taboola.com',
        'outbrain.com',
        'criteo.com',
        'criteo.net',
        'pubmatic.com',
        'rubiconproject.com',
        'openx.net',
        'adnxs.com',
        'adsrvr.org',
        'scorecardresearch.com',
        'quantserve.com',
        'hotjar.com',
        'mixpanel.com',
        'segment.io',
        'ads.twitter.com',
        'analytics.tiktok.com',
        'ads.tiktok.com',
        'bat.bing.com',
        'adsystem.com',
        'moatads.com',
        'casalemedia.com',
        'advertising.com',
        'popads.net',
        'zedo.com',
        'mgid.com',
        'revcontent.com',
        'buysellads.com',
        'carbonads.net',
        'omtrdc.net',
        'demdex.net',
        'krxd.net',
        'bluekai.com',
        'exelator.com',
    ];

    /** Common tracking query parameters stripped when stripTracking is enabled (ref: Nook TrackingParamStripper). */
    private const TRACKING_PARAMS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'utm_id',
        'fbclid',
        'gclid',
        'dclid',
        'gbraid',
        'wbraid',
        'msclkid',
        'mc_cid',
        'mc_eid',
        'igshid',
        'yclid',
        '_hsenc',
        '_hsmi',
        'vero_id',
        'ref_src',
    ];

    /** Known redirect wrapper paths mapped to their destination query parameter (ref: Nook URLSkipper). */
    private const REDIRECT_WRAPPERS = [
        'l.facebook.com' => ['path' => '/l.php', 'param' => 'u'],
        'lm.facebook.com' => ['path' => '/l.php', 'param' => 'u'],
        'www.google.com' => ['path' => '/url', 'param' => 'q'],
        'google.com' => ['path' => '/url', 'param' => 'q'],
        'out.reddit.com' => ['path' => '/', 'param' => 'url'],
    ];

    /** @param list<string> $domains */
    public static function hostMatches(string $host, array $domains): ?string
    {
        $h = strtolower(trim($host));
        if ($h === '') {
            return null;
        }
        foreach ($domains as $rule) {
            $r = BrowserRouting::normalizeDomain($rule);
            if ($r === '') {
                continue;
            }
            if ($h === $r || str_ends_with($h, '.' . $r)) {
                return $r;
            }
        }
        return null;
    }

    /** Returns the covering allowlist rule for $host, or null if blocking is active.
     * @param list<string> $allowlist */
    public static function coveringAllowlistRule(string $host, array $allowlist): ?string
    {
        return self::hostMatches($host, $allowlist);
    }

    /** Whether top-level navigation to $url should show the native Blocked Page view.
     * @param list<string> $allowlist @param list<string> $sessionBypassHosts @param list<string> $extraBlocked */
    public static function shouldBlockNavigation(
        string $url,
        bool $enabled,
        array $allowlist,
        array $sessionBypassHosts = [],
        array $extraBlocked = [],
    ): bool {
        if (!$enabled) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        if (self::hostMatches($host, $allowlist) !== null || self::hostMatches($host, $sessionBypassHosts) !== null) {
            return false;
        }
        $blocked = $extraBlocked === []
            ? self::DEFAULT_BLOCKED_DOMAINS
            : array_merge(self::DEFAULT_BLOCKED_DOMAINS, $extraBlocked);
        return self::hostMatches($host, $blocked) !== null;
    }

    /** Unwraps known redirect wrapper URLs (e.g. l.facebook.com/l.php?u=...) to their real http(s) target. */
    public static function unwrapRedirect(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $rule = self::REDIRECT_WRAPPERS[$host] ?? null;
        if ($rule === null) {
            return $url;
        }
        $path = (string) ($parts['path'] ?? '/');
        if ($rule['path'] !== '/' && $path !== $rule['path']) {
            return $url;
        }
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        $target = $query[$rule['param']] ?? null;
        if (!is_string($target) || trim($target) === '') {
            return $url;
        }
        $target = trim($target);
        $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return $url;
        }
        return $target;
    }

    /** Strips known tracking query parameters while preserving all functional parameters and fragments. */
    public static function stripTrackingParams(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['query']) || $parts['query'] === '') {
            return $url;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return $url;
        }
        $pairs = explode('&', $parts['query']);
        $kept = [];
        $changed = false;
        foreach ($pairs as $pair) {
            if ($pair === '') {
                continue;
            }
            $key = strtolower(rawurldecode(explode('=', $pair, 2)[0]));
            if (in_array($key, self::TRACKING_PARAMS, true)) {
                $changed = true;
                continue;
            }
            $kept[] = $pair;
        }
        if (!$changed) {
            return $url;
        }
        $rebuilt = $parts['scheme'] . '://' . ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }
        $rebuilt .= $parts['path'] ?? '';
        if ($kept !== []) {
            $rebuilt .= '?' . implode('&', $kept);
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }
        return $rebuilt;
    }

    /** Applies redirect unwrapping + tracking parameter stripping cleanly. */
    public static function sanitizeUrl(string $url, bool $stripTracking = true): string
    {
        if (!$stripTracking) {
            return $url;
        }
        return self::stripTrackingParams(self::unwrapRedirect($url));
    }
}
