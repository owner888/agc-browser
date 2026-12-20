<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Site-Aware Live Folders & Live Favorites (e.g. GitHub Pull Requests live folder; ref: Arc Live Folders & Nook v1.2.3). */
final class BrowserLiveFeeds
{
    public static function normalizeRepo(string $input): string
    {
        $r = trim($input);
        if (str_contains($r, 'github.com/')) {
            $path = trim((string) parse_url($r, PHP_URL_PATH), '/');
            $parts = explode('/', $path);
            if (count($parts) >= 2) {
                $r = $parts[0] . '/' . $parts[1];
            }
        }
        return preg_match('/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/', $r) === 1 ? $r : '';
    }

    /** Parses GitHub REST `/pulls` JSON into bounded PR items.
     * @return list<array{number:int,title:string,url:string,author:string,draft:bool}> */
    public static function parseGitHubPrsJson(string $json, int $limit = 10): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['number'], $item['title'], $item['html_url'])) {
                continue;
            }
            $url = (string) $item['html_url'];
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if ($scheme !== 'https') {
                continue;
            }
            $out[] = [
                'number' => (int) $item['number'],
                'title' => mb_substr(trim((string) $item['title']), 0, 120),
                'url' => $url,
                'author' => (string) ($item['user']['login'] ?? ''),
                'draft' => !empty($item['draft']),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Fetches open pull requests for $repo (`owner/repo`) from GitHub API.
     * @return list<array{number:int,title:string,url:string,author:string,draft:bool}> */
    public static function fetchGitHubPrs(string $repo, #[\SensitiveParameter] string $token = ''): array
    {
        $norm = self::normalizeRepo($repo);
        if ($norm === '') {
            return [];
        }
        $url = "https://api.github.com/repos/{$norm}/pulls?state=open&per_page=10";
        $headers = ['User-Agent: AGC-Browser/0.0.1', 'Accept: application/vnd.github+json'];
        if (trim($token) !== '') {
            $headers[] = 'Authorization: Bearer ' . trim($token);
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 10,
            'ignore_errors' => true,
            'header' => implode("\r\n", $headers) . "\r\n",
        ]]);
        $raw = @file_get_contents($url, false, $ctx, 0, 262144);
        return is_string($raw) && $raw !== '' ? self::parseGitHubPrsJson($raw) : [];
    }
}
