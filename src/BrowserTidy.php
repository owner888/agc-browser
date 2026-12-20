<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Arc Max Tidy suite: deterministic Tidy Tab Titles, Tidy Downloads filename cleaner, and Auto-PiP URL guard. */
final class BrowserTidy
{
    private const TITLE_SUFFIXES = [
        ' - YouTube',
        ' | YouTube',
        ' · GitHub',
        ' - GitHub',
        ' — Wikipedia',
        ' - Wikipedia',
        ' - Google Search',
        ' - Google Docs',
        ' - Google Sheets',
        ' | LinkedIn',
        ' - Stack Overflow',
        ' | Notion',
        ' - Notion',
        ' | X',
        ' / X',
        ' - Reddit',
    ];

    /** Arc's Top App badges: the sites whose unread count puts a dot on their favorite tile, with the dot's color (Arc's
     * TwitterBadgeGray, WhatsAppBadgeRed, GMailBadgeRed). Arc has GitHub's too, read some other way, not done yet. */
    public const UNREAD_SITES = [
        'x.com' => 'gray',
        'twitter.com' => 'gray',
        'web.whatsapp.com' => 'red',
        'mail.google.com' => 'red',
    ];

    /** The dot's color when the page at $url says in $title it has unread items, as "(3) Home / X" or "Inbox (3) - …". */
    public static function unreadBadge(string $url, string $title): ?string
    {
        $host = preg_replace('/^(?:www|mobile)\./', '', strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '';
        $color = self::UNREAD_SITES[$host] ?? null;
        if ($color === null) {
            return null;
        }
        // Gmail puts the count after the mailbox's name, the others before the title.
        $count = $host === 'mail.google.com' ? '/^[^\(]*\S\s\((\d[\d,.]*)\+?\)/u' : '/^\((\d[\d,.]*)\+?\)\s/u';
        return preg_match($count, $title, $m) === 1 && (int) preg_replace('/\D/', '', $m[1]) > 0 ? $color : null;
    }

    /** Cleans verbose page titles into crisp sidebar titles (strips unread counters & common site suffixes). */
    public static function tidyTitle(string $title, int $maxChars = 44): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        if ($t === '') {
            return '';
        }
        // Strip leading unread counters like "(3) Inbox", "[12] Slack", "• Notifications".
        $t = preg_replace('/^(?:\(\d+\+?\)|\[\d+\+?\]|[•●])\s*/u', '', $t) ?? $t;
        foreach (self::TITLE_SUFFIXES as $suf) {
            if (mb_strlen($t) > (mb_strlen($suf) + 2) && str_ends_with($t, $suf)) {
                $t = rtrim(substr($t, 0, -strlen($suf)));
                break;
            }
        }
        $t = trim($t);
        if (mb_strlen($t) > $maxChars) {
            $t = rtrim(mb_substr($t, 0, $maxChars - 1)) . '…';
        }
        return $t;
    }

    /** Returns true when a download filename looks auto-generated or meaningless (e.g. 387494876.pdf, UUID, download.png). */
    public static function isCrypticFilename(string $filename): bool
    {
        $base = pathinfo(trim($filename), PATHINFO_FILENAME);
        if ($base === '') {
            return true;
        }
        $lower = strtolower($base);
        if (in_array(
            $lower,
            ['download', 'document', 'file', 'image', 'photo', 'untitled', 'export', 'attachment', 'index'],
            true,
        )) {
            return true;
        }
        if (preg_match('/^(?:download|document|image|img|photo|file)[\s_-]*\(?\d+\)?$/i', $base) === 1) {
            return true;
        }
        // Pure numeric IDs or hex hashes / UUIDs.
        if (preg_match('/^[0-9_-]{5,}$/', $base) === 1) {
            return true;
        }
        if (preg_match('/^[a-f0-9-]{16,}$/i', $base) === 1) {
            return true;
        }
        return false;
    }

    /** Renames cryptic download filenames using the source page title/host while keeping meaningful names intact. */
    public static function tidyDownloadFilename(
        string $originalName,
        string $pageTitle = '',
        string $pageUrl = '',
    ): string {
        $orig = basename(trim($originalName));
        if ($orig === '' || !self::isCrypticFilename($orig)) {
            return $orig;
        }
        $ext = pathinfo($orig, PATHINFO_EXTENSION);
        $source = self::tidyTitle($pageTitle, 48);
        if ($source === '' && $pageUrl !== '') {
            $source = (string) (parse_url($pageUrl, PHP_URL_HOST) ?? '');
        }
        $slug = trim((string) preg_replace('/[^A-Za-z0-9\p{Han}\p{Hiragana}\p{Katakana}_-]+/u', '-', $source), '-');
        if ($slug === '' || mb_strlen($slug) < 2) {
            return $orig;
        }
        $slug = mb_substr($slug, 0, 60);
        return $ext !== '' ? $slug . '.' . $ext : $slug;
    }

    /** Feeds (YouTube Shorts, TikTok, Instagram) never auto-dock into sidebar PiP (ref: Nook SidebarPiPController). */
    public static function allowsAutoPiP(string $url): bool
    {
        $host = BrowserRouting::normalizeDomain($url);
        if (
            $host === ''
            || $host === 'tiktok.com'
            || str_ends_with($host, '.tiktok.com')
            || $host === 'instagram.com'
            || str_ends_with($host, '.instagram.com')
        ) {
            return false;
        }
        if (
            ($host === 'youtube.com' || str_ends_with($host, '.youtube.com'))
            && str_starts_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '/shorts')
        ) {
            return false;
        }
        return true;
    }
}
