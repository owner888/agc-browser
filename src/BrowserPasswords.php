<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Plugins\Chromium\PasswordEntry;

/** Pure domain helpers for Chromium-backed Password Manager: URL normalization, grouping, search, and Chrome CSV import/export. */
final class BrowserPasswords
{
    /** Strict HTTP(S) URL without embedded user:pass credentials. Bare hosts default to https://. */
    public static function normalizeUrl(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 2048 || preg_match('/[\x00-\x1f\s]/', $raw) === 1) {
            return null;
        }
        if (!str_contains($raw, '://')) {
            $raw = 'https://' . $raw;
        }
        $parts = parse_url($raw);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if ($scheme !== 'https' && $scheme !== 'http' || $host === '') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        return $raw;
    }

    /** Chromium HTML form signon_realm convention: canonical origin with trailing slash (e.g. "https://example.com/"). */
    public static function signonRealmForUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $authority = $port !== null && $port !== $defaultPort ? "$host:$port" : $host;
        return "$scheme://$authority/";
    }

    public static function hostForUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    /** Fixed-length masked dots for UI display without disclosing exact secret length. */
    public static function maskPassword(string $password): string
    {
        return $password === '' ? '' : '••••••••••••';
    }

    /**
     * Splits entries into saved logins and declined ("never saved") sites, applying multi-word case-insensitive filtering
     * and sorting stably by host then username.
     * @param list<PasswordEntry> $entries
     * @return array{saved: list<PasswordEntry>, blocked: list<PasswordEntry>}
     */
    public static function filterEntries(array $entries, string $query): array
    {
        $terms = array_values(array_filter(
            preg_split('/\s+/', mb_strtolower(trim($query))) ?: [],
            static fn(string $t): bool => $t !== '',
        ));
        $saved = [];
        $blocked = [];
        foreach ($entries as $entry) {
            if ($terms !== []) {
                $haystack = mb_strtolower(implode(' ', [
                    $entry->host(),
                    $entry->url,
                    $entry->signonRealm,
                    $entry->username,
                    $entry->note,
                ]));
                $ok = true;
                foreach ($terms as $t) {
                    if (!str_contains($haystack, $t)) {
                        $ok = false;
                        break;
                    }
                }
                if (!$ok) {
                    continue;
                }
            }
            if ($entry->blockedByUser) {
                $blocked[] = $entry;
            } else {
                $saved[] = $entry;
            }
        }
        $cmp = static fn(PasswordEntry $a, PasswordEntry $b): int => (
            strcmp($a->host(), $b->host()) ?: strcmp(
                mb_strtolower($a->username),
                mb_strtolower($b->username),
            ) ?: strcmp($a->url, $b->url)
        );
        usort($saved, $cmp);
        usort($blocked, $cmp);
        return ['saved' => $saved, 'blocked' => $blocked];
    }

    /**
     * Parses standard Chrome / Chromium / 1Password / Bitwarden password CSV ("name,url,username,password,note").
     * Rejects non-HTTP(S) URLs, embedded-credential URLs, and rows with empty passwords.
     * @return array{entries: list<array{url: string, signonRealm: string, username: string, password: string, note: string}>, skipped: int}
     */
    public static function parseChromeCsv(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $rows = self::parseCsvRows($csv);
        if ($rows === []) {
            return ['entries' => [], 'skipped' => 0];
        }
        $header = array_map(static fn(string $h): string => strtolower(trim($h)), $rows[0]);
        $urlCol = array_search('url', $header, true);
        $userCol = array_search('username', $header, true);
        $passCol = array_search('password', $header, true);
        $noteCol = array_search('note', $header, true);
        if ($urlCol === false) {
            $urlCol = array_search('login_uri', $header, true);
        }
        if ($userCol === false) {
            $userCol = array_search('login_username', $header, true);
        }
        if ($passCol === false) {
            $passCol = array_search('login_password', $header, true);
        }
        if ($noteCol === false) {
            $noteCol = array_search('notes', $header, true);
        }
        if ($urlCol === false || $passCol === false) {
            return ['entries' => [], 'skipped' => max(0, count($rows) - 1)];
        }
        $entries = [];
        $skipped = 0;
        for ($i = 1, $n = count($rows); $i < $n; $i++) {
            $row = $rows[$i];
            if ($row === [''] || $row === []) {
                continue;
            }
            $url = self::normalizeUrl((string) ($row[$urlCol] ?? ''));
            $password = (string) ($row[$passCol] ?? '');
            $username = $userCol !== false ? (string) ($row[$userCol] ?? '') : '';
            $note = $noteCol !== false ? (string) ($row[$noteCol] ?? '') : '';
            if ($url === null || $password === '' || str_contains($password, "\0") || str_contains($username, "\0")) {
                $skipped++;
                continue;
            }
            $entries[] = [
                'url' => $url,
                'signonRealm' => self::signonRealmForUrl($url),
                'username' => $username,
                'password' => $password,
                'note' => $note,
            ];
        }
        return ['entries' => $entries, 'skipped' => $skipped];
    }

    /** Exports saved (non-blocklisted) credentials in Chrome's standard "name,url,username,password,note" CSV format.
     * @param list<PasswordEntry> $entries */
    public static function exportChromeCsv(array $entries): string
    {
        $lines = ['name,url,username,password,note'];
        foreach ($entries as $entry) {
            if ($entry->blockedByUser || $entry->password === '') {
                continue;
            }
            $fields = [
                $entry->host(),
                $entry->url,
                $entry->username,
                $entry->password,
                $entry->note,
            ];
            $lines[] = implode(',', array_map(self::csvField(...), $fields));
        }
        return implode("\n", $lines) . "\n";
    }

    private static function csvField(string $value): string
    {
        if (strpbrk($value, ",\"\r\n") === false) {
            return $value;
        }
        return '"' . str_replace('"', '""', $value) . '"';
    }

    /** RFC 4180 CSV parser handling quoted fields, escaped quotes, and embedded newlines. @return list<list<string>> */
    private static function parseCsvRows(string $csv): array
    {
        $rows = [];
        $row = [];
        $field = '';
        $inQuotes = false;
        $len = strlen($csv);
        for ($i = 0; $i < $len; $i++) {
            $ch = $csv[$i];
            if ($inQuotes) {
                if ($ch === '"') {
                    if (($i + 1) < $len && $csv[$i + 1] === '"') {
                        $field .= '"';
                        $i++;
                    } else {
                        $inQuotes = false;
                    }
                } else {
                    $field .= $ch;
                }
                continue;
            }
            if ($ch === '"' && $field === '') {
                $inQuotes = true;
            } elseif ($ch === ',') {
                $row[] = $field;
                $field = '';
            } elseif ($ch === "\r") {
                if (($i + 1) < $len && $csv[$i + 1] === "\n") {
                    $i++;
                }
                $row[] = $field;
                $rows[] = $row;
                $row = [];
                $field = '';
            } elseif ($ch === "\n") {
                $row[] = $field;
                $rows[] = $row;
                $row = [];
                $field = '';
            } else {
                $field .= $ch;
            }
        }
        if ($field !== '' || $row !== []) {
            $row[] = $field;
            $rows[] = $row;
        }
        return $rows;
    }
}
