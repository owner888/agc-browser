<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Look It Up multi-page web research digest (ref: Nook v1.7.0 LookupManager). */
final class BrowserLookItUp
{
    /** Parses DuckDuckGo HTML search results into safe http(s) source entries.
     * @return list<array{title:string,host:string,url:string,snippet:string}> */
    public static function parseDuckDuckGoHtml(string $html, int $limit = 4): array
    {
        $out = [];
        if (preg_match_all(
            '#<a[^>]+class="[^"]*result__a[^"]*"[^>]+href="([^"]+)"[^>]*>(.*?)</a>#is',
            $html,
            $matches,
            PREG_SET_ORDER,
        )) {
            preg_match_all(
                '#<a[^>]+class="[^"]*result__snippet[^"]*"[^>]*>(.*?)</a>|<div[^>]+class="[^"]*result__snippet[^"]*"[^>]*>(.*?)</div>#is',
                $html,
                $snips,
            );
            foreach ($matches as $i => $m) {
                $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (str_contains($href, 'uddg=')) {
                    parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
                    if (is_string($q['uddg'] ?? null)) {
                        $href = $q['uddg'];
                    }
                }
                $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));
                if ($scheme !== 'http' && $scheme !== 'https') {
                    continue;
                }
                $host = strtolower((string) (parse_url($href, PHP_URL_HOST) ?? ''));
                $title = trim(
                    preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                    ?? '',
                );
                $rawSnip = ($snips[1][$i] ?? '') !== '' ? $snips[1][$i] : $snips[2][$i] ?? '';
                $snippet = trim(
                    preg_replace(
                        '/\s+/',
                        ' ',
                        html_entity_decode(strip_tags((string) $rawSnip), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    ) ?? '',
                );
                $out[] = [
                    'title' => $title !== '' ? $title : $host,
                    'host' => $host,
                    'url' => $href,
                    'snippet' => $snippet,
                ];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** Builds a clean structured research digest from fetched sources + optional AI synthesis.
     * @param list<array{title:string,host:string,url:string,snippet:string}> $sources
     * @return array{query:string,summary:string,sources:list<array{title:string,host:string,url:string,snippet:string}>} */
    public static function buildDigest(string $query, array $sources, ?string $aiSummary = null): array
    {
        if ($aiSummary !== null && trim($aiSummary) !== '') {
            $summary = trim($aiSummary);
        } elseif ($sources === []) {
            $summary = String(localized: 'No web sources were found for "{query}".', query: $query);
        } else {
            $lines = [];
            foreach ($sources as $idx => $s) {
                $n = $idx + 1;
                $lines[] = "[{$n}] {$s['title']} ({$s['host']}): " . ($s['snippet'] !== '' ? $s['snippet'] : $s['url']);
            }
            $summary = implode("\n\n", $lines);
        }
        return ['query' => $query, 'summary' => $summary, 'sources' => $sources];
    }

    /** Fetches top sources from DuckDuckGo HTML (cookie-free) and enriches missing snippets via BrowserLinkPreview.
     * @return list<array{title:string,host:string,url:string,snippet:string}> */
    public static function fetchSources(string $query, int $limit = 4): array
    {
        $url = 'https://html.duckduckgo.com/html/?q=' . rawurlencode(trim($query));
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 8,
            'ignore_errors' => true,
            'header' => "User-Agent: AGC-Browser/0.0.1\r\nAccept: text/html\r\n",
        ]]);
        $html = @file_get_contents($url, false, $ctx, 0, 262144);
        if (!is_string($html) || $html === '') {
            return [];
        }
        $sources = self::parseDuckDuckGoHtml($html, $limit);
        foreach ($sources as &$s) {
            if ($s['snippet'] === '') {
                $meta = BrowserLinkPreview::fetch($s['url']);
                if ($meta['summary'] !== '') {
                    $s['snippet'] = $meta['summary'];
                }
            }
        }
        unset($s);
        return $sources;
    }
}
