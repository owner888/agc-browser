<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Per-site Boosts (custom font/scale/CSS) and Site Tweaks (YouTube/Reddit cleanup) compiler (ref: Nook BoostTweaks & NookTweaks). */
final class BrowserBoosts
{
    public const FONT_FAMILIES = [
        '' => 'Default',
        'system-ui, -apple-system, sans-serif' => 'System Sans',
        'Georgia, serif' => 'Serif',
        'ui-monospace, SFMono-Regular, monospace' => 'Monospace',
    ];

    public const SITE_TWEAKS = [
        'youtubeHideShorts' => 'Hide YouTube Shorts',
        'youtubeHideComments' => 'Hide YouTube Comments',
        'redditHidePromoted' => 'Hide Reddit Promoted Posts',
    ];

    /** Compiles enabled Boosts and Site Tweaks for $host into a single safe CSS stylesheet.
     * @param list<array{id:string,host:string,name:string,enabled:bool,fontFamily:string,fontScale:int,customCss:string}> $boosts
     * @param array<string,bool> $tweaks */
    public static function compileCss(array $boosts, string $host, array $tweaks = []): string
    {
        $h = BrowserRouting::normalizeDomain($host);
        if ($h === '') {
            return '';
        }
        $chunks = [];
        foreach ($boosts as $b) {
            if (!($b['enabled'] ?? true)) {
                continue;
            }
            $dom = BrowserRouting::normalizeDomain((string) ($b['host'] ?? ''));
            if ($dom === '' || $h !== $dom && !str_ends_with($h, '.' . $dom)) {
                continue;
            }
            $rules = [];
            $font = (string) ($b['fontFamily'] ?? '');
            if ($font !== '' && isset(self::FONT_FAMILIES[$font])) {
                $rules[] = "body, body * { font-family: {$font} !important; }";
            }
            $scale = (int) ($b['fontScale'] ?? 100);
            if ($scale >= 75 && $scale <= 150 && $scale !== 100) {
                $rules[] = "html { font-size: {$scale}% !important; }";
            }
            $zaps = [];
            foreach (is_array($b['zapSelectors'] ?? null) ? $b['zapSelectors'] : [] as $sel) {
                if (is_string($sel) && self::safeSelector($sel)) {
                    $zaps[] = trim($sel);
                }
            }
            if ($zaps !== []) {
                $rules[] = implode(', ', array_unique($zaps)) . ' { display: none !important; }';
            }
            $custom = trim((string) ($b['customCss'] ?? ''));
            if ($custom !== '' && strlen($custom) <= 32768) {
                $rules[] = $custom;
            }
            if ($rules !== []) {
                $chunks[] = implode("\n", $rules);
            }
        }
        // Built-in Site Tweaks (CSS-only, zero native bridge).
        if ($h === 'youtube.com' || str_ends_with($h, '.youtube.com')) {
            if ($tweaks['youtubeHideShorts'] ?? false) {
                $chunks[] = 'ytd-reel-shelf-renderer, ytd-rich-section-renderer[is-shorts], a[title="Shorts"] { display: none !important; }';
            }
            if ($tweaks['youtubeHideComments'] ?? false) {
                $chunks[] = '#comments, ytd-comments { display: none !important; }';
            }
        }
        if ($h === 'reddit.com' || str_ends_with($h, '.reddit.com')) {
            if ($tweaks['redditHidePromoted'] ?? false) {
                $chunks[] = 'shreddit-ad-post, .promotedlink { display: none !important; }';
            }
        }
        return implode("\n", $chunks);
    }

    public static function safeSelector(string $sel): bool
    {
        $s = trim($sel);
        return (
            $s !== ''
            && strlen($s) <= 256
            && !str_contains($s, '{')
            && !str_contains($s, '}')
            && !str_contains($s, '</style')
        );
    }

    /** Exports a single Boost definition to portable JSON for sharing across machines.
     * @param array<string,mixed> $boost */
    public static function exportJson(array $boost): string
    {
        $payload = [
            'format' => 'agc-boost-v1',
            'host' => BrowserRouting::normalizeDomain((string) ($boost['host'] ?? '')),
            'name' => trim((string) ($boost['name'] ?? '')),
            'fontFamily' => (string) ($boost['fontFamily'] ?? ''),
            'fontScale' => max(75, min(150, (int) ($boost['fontScale'] ?? 100))),
            'zapSelectors' => array_values(array_filter(
                is_array($boost['zapSelectors'] ?? null) ? $boost['zapSelectors'] : [],
                static fn($s) => is_string($s) && self::safeSelector($s),
            )),
            'customCss' => substr((string) ($boost['customCss'] ?? ''), 0, 32768),
        ];
        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /** Validates and parses an imported Boost JSON payload (strictly CSS-only, zero scripts).
     * @return ?array{host:string,name:string,fontFamily:string,fontScale:int,zapSelectors:list<string>,customCss:string} */
    public static function importJson(string $json): ?array
    {
        if (strlen($json) > 65536) {
            return null;
        }
        $d = json_decode($json, true);
        if (!is_array($d)) {
            return null;
        }
        $host = BrowserRouting::normalizeDomain((string) ($d['host'] ?? ''));
        if ($host === '') {
            return null;
        }
        $font = (string) ($d['fontFamily'] ?? '');
        if (!isset(self::FONT_FAMILIES[$font])) {
            $font = '';
        }
        $zaps = [];
        foreach (is_array($d['zapSelectors'] ?? null) ? $d['zapSelectors'] : [] as $sel) {
            if (is_string($sel) && self::safeSelector($sel)) {
                $zaps[] = trim($sel);
            }
        }
        return [
            'host' => $host,
            'name' => trim((string) ($d['name'] ?? '')) ?: $host . ' Boost',
            'fontFamily' => $font,
            'fontScale' => max(75, min(150, (int) ($d['fontScale'] ?? 100))),
            'zapSelectors' => array_values(array_unique($zaps)),
            'customCss' => substr((string) ($d['customCss'] ?? ''), 0, 32768),
        ];
    }
}
