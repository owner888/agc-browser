<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Bounded, cookie-free Link Preview metadata fetcher (ref: Nook LinkPreviewCard). */
final class BrowserLinkPreview
{
    public const MAX_BYTES = 65536;

    /** Parses HTML head metadata (<title>, og:description, meta description) cleanly.
     * @return array{url:string,host:string,title:string,summary:string} */
    public static function parseHtml(string $url, string $html): array
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? $url));
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $title = trim(
                preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                ?? '',
            );
        }
        $summary = '';
        if (
            preg_match(
                '#<meta[^>]+(?:name=["\']description["\']|property=["\']og:description["\'])[^>]+content=["\']([^"\']+)["\']#is',
                $html,
                $m,
            )
            || preg_match(
                '#<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:name=["\']description["\']|property=["\']og:description["\'])#is',
                $html,
                $m,
            )
        ) {
            $summary = trim(
                preg_replace('/\s+/', ' ', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '',
            );
        }
        return [
            'url' => $url,
            'host' => $host,
            'title' => $title !== '' ? mb_substr($title, 0, 140) : $host,
            'summary' => $summary !== ''
                ? mb_substr($summary, 0, 260)
                : String(localized: 'Preview ready — open in Peek or a full tab.'),
        ];
    }

    /** Fetches up to 64 KB of an http(s) URL without cookies to build a Link Preview card.
     * @return array{url:string,host:string,title:string,summary:string} */
    public static function fetch(string $url): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? $url));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return ['url' => $url, 'host' => $host, 'title' => $host, 'summary' => ''];
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => "User-Agent: AGC-Browser/0.0.1\r\nAccept: text/html\r\n",
        ]]);
        $raw = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES);
        if (!is_string($raw) || $raw === '') {
            return [
                'url' => $url,
                'host' => $host,
                'title' => $host,
                'summary' => String(localized: 'Could not load preview metadata.'),
            ];
        }
        return self::parseHtml($url, $raw);
    }
}
