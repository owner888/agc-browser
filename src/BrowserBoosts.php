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
        if ($h === '') { return ''; }
        $chunks = [];
        foreach ($boosts as $b) {
            if (!($b['enabled'] ?? true)) { continue; }
            $dom = BrowserRouting::normalizeDomain((string)($b['host'] ?? ''));
            if ($dom === '' || ($h !== $dom && !str_ends_with($h, '.' . $dom))) { continue; }
            $rules = [];
            $font = (string)($b['fontFamily'] ?? '');
            if ($font !== '' && isset(self::FONT_FAMILIES[$font])) {
                $rules[] = "body, body * { font-family: {$font} !important; }";
            }
            $scale = (int)($b['fontScale'] ?? 100);
            if ($scale >= 75 && $scale <= 150 && $scale !== 100) {
                $rules[] = "html { font-size: {$scale}% !important; }";
            }
            $custom = trim((string)($b['customCss'] ?? ''));
            if ($custom !== '' && strlen($custom) <= 32768) {
                $rules[] = $custom;
            }
            if ($rules !== []) { $chunks[] = implode("\n", $rules); }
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
}
