<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Air Traffic Control (site-to-Space routing), Site Search keyword resolution, and agc-browser:// launcher URL parser (ref: Nook SiteRoutingManager & nook://). */
final class BrowserRouting
{
    public static function normalizeDomain(string $input): string
    {
        $d = strtolower(trim($input));
        if ($d === '') { return ''; }
        if (str_contains($d, '://')) {
            $d = strtolower((string)parse_url($d, PHP_URL_HOST));
        } else {
            $d = preg_replace('#/.*$#', '', $d) ?? $d;
        }
        $d = ltrim($d, '*.');
        if (str_starts_with($d, 'www.')) { $d = substr($d, 4); }
        if ($d === '' || strlen($d) > 253 || preg_match('/^[a-z0-9.-]+$/', $d) !== 1 || !str_contains($d, '.')) {
            return '';
        }
        return $d;
    }

    /** Returns true for likely OAuth/SSO URLs so sign-ins remain in the initiating Space. */
    public static function isLikelyOAuth(string $url): bool
    {
        $path = strtolower((string)parse_url($url, PHP_URL_PATH));
        $query = strtolower((string)parse_url($url, PHP_URL_QUERY));
        if (str_contains($path, '/oauth') || str_contains($path, '/authorize') || str_contains($path, '/sso/')) {
            return true;
        }
        return str_contains($query, 'client_id=') && (str_contains($query, 'redirect_uri=') || str_contains($query, 'response_type='));
    }

    /** Matches $url against enabled routing rules (exact host or subdomain), preferring the longest domain match.
     * @param list<array{id:string,domain:string,spaceId:string,enabled:bool}> $rules
     * @param list<string> $liveSpaceIds */
    public static function matchSpace(string $url, array $rules, array $liveSpaceIds): ?string
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return null; }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') { return null; }
        $bestLen = -1;
        $bestSpace = null;
        foreach ($rules as $r) {
            if (!($r['enabled'] ?? true)) { continue; }
            $dom = self::normalizeDomain((string)($r['domain'] ?? ''));
            $sp = (string)($r['spaceId'] ?? '');
            if ($dom === '' || $sp === '' || !in_array($sp, $liveSpaceIds, true)) { continue; }
            if ($host === $dom || str_ends_with($host, '.' . $dom)) {
                $len = strlen($dom);
                if ($len > $bestLen) {
                    $bestLen = $len;
                    $bestSpace = $sp;
                }
            }
        }
        return $bestSpace;
    }

    /** Resolves a Site Search keyword prefix (e.g. "gh myphp") if it matches a configured site search template.
     * @param list<array{id:string,keyword:string,name:string,template:string}> $siteSearches */
    public static function resolveSiteSearch(string $input, array $siteSearches): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '' || !str_contains($trimmed, ' ')) { return null; }
        [$kw, $rest] = explode(' ', $trimmed, 2);
        $kw = strtolower(trim($kw));
        $rest = trim($rest);
        if ($kw === '' || $rest === '') { return null; }
        foreach ($siteSearches as $entry) {
            if (strtolower((string)($entry['keyword'] ?? '')) !== $kw) { continue; }
            $tpl = (string)($entry['template'] ?? '');
            if (!self::validSearchTemplate($tpl)) { continue; }
            return str_replace(['{q}', '{query}'], rawurlencode($rest), $tpl);
        }
        return null;
    }

    public static function validSearchTemplate(string $template): bool
    {
        $t = trim($template);
        if ($t === '' || strlen($t) > 1024) { return false; }
        $scheme = strtolower((string)parse_url($t, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') { return false; }
        return str_contains($t, '{q}') || str_contains($t, '{query}');
    }

    /** Parses an agc-browser:// launcher URL into a validated action payload.
     * Supports: open?url=...&space=...&reuse=1, search?q=...&space=..., space?name=...
     * @return ?array{action:string,url?:string,query?:string,space?:string,reuse?:bool} */
    public static function parseLauncherUrl(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 4096) { return null; }
        $parts = parse_url($raw);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'agc-browser') { return null; }
        $action = strtolower((string)($parts['host'] ?? ''));
        $params = [];
        parse_str((string)($parts['query'] ?? ''), $params);
        $space = is_string($params['space'] ?? null) ? trim($params['space']) : '';
        if ($action === 'open') {
            $url = is_string($params['url'] ?? null) ? trim($params['url']) : '';
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            if ($scheme !== 'http' && $scheme !== 'https') { return null; }
            $reuse = ($params['reuse'] ?? '') === '1' || strtolower((string)($params['reuse'] ?? '')) === 'true';
            return ['action' => 'open', 'url' => $url, 'space' => $space, 'reuse' => $reuse];
        }
        if ($action === 'search') {
            $q = is_string($params['q'] ?? null) ? trim($params['q']) : '';
            if ($q === '') { return null; }
            return ['action' => 'search', 'query' => $q, 'space' => $space];
        }
        if ($action === 'space') {
            $name = is_string($params['name'] ?? null) ? trim($params['name']) : $space;
            if ($name === '') { return null; }
            return ['action' => 'space', 'space' => $name];
        }
        return null;
    }
}
