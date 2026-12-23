<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Plugins\Sqlite\{OpenOptions, Sqlite};

/**
 * Imports Spaces, Favorites, Pinned Tabs, Folders, Tabs and History from
 * Arc, Safari exports, Dia and user-selected Chromium profiles. Never reads cookies, passwords or Keychain.
 */
final class BrowserImporter
{
    /** @return array{spaces:list<array{title:string,profile:string,pinned:list<array<string,mixed>>,unpinned:list<array<string,mixed>>}>,favorites:array<string,list<array<string,mixed>>>,profileNames:array<string,string>} */
    public static function parseArcDirectory(string $dir): array
    {
        $sidebarPath = rtrim($dir, '/') . '/StorableSidebar.json';
        if (!is_file($sidebarPath)) {
            return ['spaces' => [], 'favorites' => [], 'profileNames' => []];
        }
        $raw = @file_get_contents($sidebarPath);
        if (!is_string($raw) || $raw === '') {
            return ['spaces' => [], 'favorites' => [], 'profileNames' => []];
        }
        $result = self::parseArcSidebarJson($raw);
        $statePath = rtrim($dir, '/') . '/User Data/Local State';
        if (is_file($statePath)) {
            $state = json_decode((string) @file_get_contents($statePath), true);
            $cache = is_array($state['profile']['info_cache'] ?? null) ? $state['profile']['info_cache'] : [];
            foreach ($cache as $key => $info) {
                $name = is_string($info['name'] ?? null) ? trim($info['name']) : '';
                if ($name !== '') {
                    $result['profileNames'][$key === 'Default' ? 'default' : (string) $key] = $name;
                }
            }
        }
        return $result;
    }

    /** @return array{spaces:list<array{title:string,profile:string,pinned:list<array<string,mixed>>,unpinned:list<array<string,mixed>>}>,favorites:array<string,list<array<string,mixed>>>,profileNames:array<string,string>} */
    public static function parseArcSidebarJson(string $json): array
    {
        $root = json_decode($json, true);
        if (!is_array($root)) {
            return ['spaces' => [], 'favorites' => [], 'profileNames' => []];
        }
        $containers = $root['sidebar']['containers'] ?? [];
        if (!is_array($containers)) {
            return ['spaces' => [], 'favorites' => [], 'profileNames' => []];
        }
        $container = null;
        foreach ($containers as $c) {
            if (is_array($c) && isset($c['spaces'])) {
                $container = $c;
                break;
            }
        }
        if ($container === null) {
            return ['spaces' => [], 'favorites' => [], 'profileNames' => []];
        }

        $items = [];
        foreach (self::arcObjects($container['items'] ?? []) as $item) {
            if (is_string($item['id'] ?? null)) {
                $items[$item['id']] = $item;
            }
        }

        $visited = [];
        $walk = static function (array $ids) use (&$walk, &$visited, $items): array {
            $out = [];
            foreach ($ids as $id) {
                if (!is_string($id) || isset($visited[$id]) || !isset($items[$id])) {
                    continue;
                }
                $visited[$id] = true;
                $item = $items[$id];
                $data = is_array($item['data'] ?? null) ? $item['data'] : [];
                $name = is_string($item['title'] ?? null) && trim($item['title']) !== '' ? trim($item['title']) : null;
                $kids = $walk(is_array($item['childrenIds'] ?? null) ? $item['childrenIds'] : []);
                if (is_array($data['tab'] ?? null)) {
                    $tab = $data['tab'];
                    $rawUrl = '';
                    foreach (['savedURL', 'currentURL'] as $field) {
                        if (is_string($tab[$field] ?? null) && trim($tab[$field]) !== '') {
                            $rawUrl = trim($tab[$field]);
                            break;
                        }
                    }
                    $url = self::safeUrl($rawUrl);
                    if ($url !== null) {
                        $savedTitle = is_string($tab['savedTitle'] ?? null) && trim($tab['savedTitle']) !== ''
                            ? trim($tab['savedTitle'])
                            : null;
                        $out[] = ['type' => 'tab', 'url' => $url, 'title' => $name ?? $savedTitle ?? $url];
                    }
                    array_push($out, ...$kids);
                } elseif (isset($data['list'])) {
                    $out[] = ['type' => 'folder', 'title' => $name ?? 'Folder', 'children' => $kids];
                } else {
                    array_push($out, ...$kids);
                }
            }
            return $out;
        };
        $contents = static fn(?string $cid): array => (
            $cid !== null && isset($items[$cid]) && is_array($items[$cid]['childrenIds'] ?? null)
                ? $walk($items[$cid]['childrenIds'])
                : []
        );

        $favorites = [];
        $topPairs = self::arcPairs($container['topAppsContainerIDs'] ?? []);
        if ($topPairs === []) {
            $mirror = $root['sidebarSyncState']['container']['value']['topAppsContainerIDs'] ?? [];
            $topPairs = self::arcPairs($mirror);
        }
        foreach ($topPairs as [$profile, $cid]) {
            $nodes = $contents($cid);
            if ($nodes !== []) {
                $favorites[$profile] = array_merge($favorites[$profile] ?? [], $nodes);
            }
        }

        $spaces = [];
        foreach (self::arcObjects($container['spaces'] ?? []) as $sp) {
            $secPairs = self::arcPairs($sp['containerIDs'] ?? $sp['newContainerIDs'] ?? []);
            $sections = [];
            foreach ($secPairs as [$k, $v]) {
                $sections[$k] ??= $v;
            }
            $title = is_string($sp['title'] ?? null) && trim($sp['title']) !== ''
                ? trim($sp['title'])
                : 'Imported Space';
            $profile = self::arcProfileKey($sp['profile'] ?? null);
            $spaces[] = [
                'title' => $title,
                'profile' => $profile,
                'pinned' => $contents($sections['pinned'] ?? null),
                'unpinned' => $contents($sections['unpinned'] ?? null),
            ];
        }
        return ['spaces' => $spaces, 'favorites' => $favorites, 'profileNames' => []];
    }

    /** @return array{favorites:list<array{url:string,title:string}>,tabs:list<array{url:string,title:string}>} */
    public static function parseDiaFile(string $path): array
    {
        if (!is_file($path)) {
            return ['favorites' => [], 'tabs' => []];
        }
        return self::parseDiaJson((string) @file_get_contents($path));
    }

    /** @return array{favorites:list<array{url:string,title:string}>,tabs:list<array{url:string,title:string}>} */
    public static function parseDiaJson(string $json): array
    {
        $root = json_decode($json, true);
        if (!is_array($root) || !is_array($root['containers'] ?? null)) {
            return ['favorites' => [], 'tabs' => []];
        }
        $favorites = [];
        $tabs = [];
        foreach ($root['containers'] as $c) {
            if (!is_array($c) || !is_array($c['tabs'] ?? null)) {
                continue;
            }
            $type = $c['id']['container'] ?? [];
            $isFav = is_array($type) && array_key_exists('favorites', $type) && $type['favorites'] !== null;
            $isWin = is_array($type) && array_key_exists('window', $type) && $type['window'] !== null;
            if (!$isFav && !$isWin) {
                continue;
            }
            foreach ($c['tabs'] as $tab) {
                $web = $tab['contents'][0]['variant']['webContent']['_0'] ?? null;
                if (!is_array($web)) {
                    continue;
                }
                $url = self::safeUrl((string) ($web['url'] ?? ''));
                if ($url === null) {
                    continue;
                }
                $title = is_string($web['title'] ?? null) && trim($web['title']) !== '' ? trim($web['title']) : $url;
                if ($isFav) {
                    $favorites[] = ['url' => $url, 'title' => $title];
                } else {
                    $tabs[] = ['url' => $url, 'title' => $title];
                }
            }
        }
        return ['favorites' => $favorites, 'tabs' => $tabs];
    }

    /** @return array{bookmarks:list<array<string,mixed>>,history:list<array{url:string,title:string}>} */
    public static function parseSafariPath(string $path): array
    {
        $bookmarks = [];
        $history = [];
        if (is_dir($path)) {
            $htmlFile = rtrim($path, '/') . '/Bookmarks.html';
            $histFile = rtrim($path, '/') . '/History.json';
            if (is_file($htmlFile)) {
                $bookmarks = self::parseBookmarksHtml((string) @file_get_contents($htmlFile));
            }
            if (is_file($histFile)) {
                $history = self::parseSafariHistoryJson((string) @file_get_contents($histFile));
            }
        } elseif (is_file($path)) {
            $raw = (string) @file_get_contents($path);
            if (str_ends_with(strtolower($path), '.json')) {
                $history = self::parseSafariHistoryJson($raw);
            } else {
                $bookmarks = self::parseBookmarksHtml($raw);
            }
        }
        return ['bookmarks' => $bookmarks, 'history' => $history];
    }

    /** Parses standard Netscape Bookmarks HTML (Safari / Chrome / Firefox export) into nested folder/tab nodes.
     * @return list<array<string,mixed>> */
    public static function parseBookmarksHtml(string $html): array
    {
        $root = [];
        $stack = [&$root];
        $pendingFolder = null;
        if (
            preg_match_all(
                '~<(/?DL)\b|<H3[^>]*>(.*?)</H3>|<A\s+[^>]*HREF="([^"]+)"[^>]*>(.*?)</A>~is',
                $html,
                $matches,
                PREG_SET_ORDER,
            ) === 0
        ) {
            return [];
        }
        foreach ($matches as $m) {
            if ($m[1] !== '') {
                if (strcasecmp($m[1], 'DL') === 0) {
                    if ($pendingFolder !== null) {
                        $idx = count($stack) - 1;
                        $stack[$idx][] = ['type' => 'folder', 'title' => $pendingFolder, 'children' => []];
                        $lastKey = count($stack[$idx]) - 1;
                        $stack[] = &$stack[$idx][$lastKey]['children'];
                        $pendingFolder = null;
                    }
                } elseif (count($stack) > 1) {
                    array_pop($stack);
                }
            } elseif ($m[2] !== '') {
                $pendingFolder = html_entity_decode(trim(strip_tags($m[2])), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                ?: 'Bookmarks';
            } elseif ($m[3] !== '') {
                $url = self::safeUrl(html_entity_decode(trim($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($url !== null) {
                    $title = html_entity_decode(trim(strip_tags($m[4])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $idx = count($stack) - 1;
                    $stack[$idx][] = ['type' => 'tab', 'url' => $url, 'title' => $title !== '' ? $title : $url];
                }
            }
        }
        return $root;
    }

    /** @return list<array{url:string,title:string}> */
    public static function parseSafariHistoryJson(string $json): array
    {
        $root = json_decode($json, true);
        if (
            !is_array($root)
            || ($root['metadata']['browser_name'] ?? null) !== 'Safari'
            || !is_array($root['history'] ?? null)
        ) {
            return [];
        }
        $out = [];
        foreach ($root['history'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = self::safeUrl((string) ($row['url'] ?? ''));
            if ($url === null) {
                continue;
            }
            $title = is_string($row['title'] ?? null) && trim($row['title']) !== '' ? trim($row['title']) : $url;
            $out[] = ['url' => $url, 'title' => $title];
        }
        return $out;
    }

    /** @return array{bookmarks:list<array<string,mixed>>,history:list<array{url:string,title:string,visits:int,visitedAt:int}>} */
    public static function parseChromiumDirectory(string $dir): array
    {
        $bookmarks = [];
        $history = [];
        $bookmarkFile = rtrim($dir, '/') . '/Bookmarks';
        if (is_file($bookmarkFile) && !is_link($bookmarkFile)) {
            $limit = 8 * 1024 * 1024;
            $bytes = @file_get_contents($bookmarkFile, length: $limit + 1);
            if (is_string($bytes) && strlen($bytes) <= $limit) {
                $roots = json_decode($bytes, true, 64)['roots'] ?? null;
                if (is_array($roots)) {
                    $remaining = 5000;
                    foreach (['bookmark_bar', 'other', 'synced'] as $root) {
                        $node = self::chromiumBookmark($roots[$root] ?? null, $remaining);
                        if ($node !== null) {
                            $bookmarks[] = $node;
                        }
                    }
                }
            }
        }
        $dbFile = rtrim($dir, '/') . '/History';
        if (!is_file($dbFile) || is_link($dbFile) || is_link($dbFile . '-wal') || is_link($dbFile . '-shm')) {
            return ['bookmarks' => $bookmarks, 'history' => []];
        }
        $db = Sqlite::open($dbFile, new OpenOptions(readOnly: true, busyTimeout: 0.25));
        try {
            $db->execute('PRAGMA trusted_schema = OFF');
            $tables = $db->query(
                "SELECT name FROM pragma_table_list('urls') WHERE schema = 'main' AND type = 'table'",
            )->values;
            if ($tables === []) {
                return ['bookmarks' => $bookmarks, 'history' => []];
            }
            // Chromium stores microseconds since the Windows epoch (1601 UTC).
            $epoch = 11_644_473_600_000_000;
            $last = $epoch + (int) (microtime(true) * 1_000_000);
            $seen = [];
            foreach ($db->query(
                'SELECT url, substr(title, 1, 512), visit_count, last_visit_time FROM main.urls '
                . 'WHERE hidden = 0 AND visit_count > 0 AND last_visit_time BETWEEN ? AND ? AND length(url) <= 8192 '
                . 'ORDER BY last_visit_time DESC, id DESC LIMIT 2000',
                $epoch + 1000,
                $last,
            )->values as [$rawUrl, $title, $visits, $visitTime]) {
                $url = is_string($rawUrl) ? self::safeUrl($rawUrl) : null;
                if ($url === null || isset($seen[$url]) || !is_int($visits) || !is_int($visitTime)) {
                    continue;
                }
                $seen[$url] = true;
                $history[] = [
                    'url' => $url,
                    'title' => is_string($title) && mb_check_encoding($title, 'UTF-8') ? trim($title) : '',
                    'visits' => min($visits, 2147483647),
                    'visitedAt' => intdiv($visitTime - $epoch, 1000),
                ];
            }
        } finally {
            $db->close();
        }
        return ['bookmarks' => $bookmarks, 'history' => $history];
    }

    /** @return array<string,mixed>|null */
    private static function chromiumBookmark(mixed $node, int &$remaining): ?array
    {
        if (!is_array($node) || $remaining <= 0) {
            return null;
        }
        --$remaining;
        $name = is_string($node['name'] ?? null) ? trim($node['name']) : '';
        if (($node['type'] ?? null) === 'url') {
            $url = is_string($node['url'] ?? null) && strlen($node['url']) <= 8192 ? self::safeUrl($node['url']) : null;
            return $url === null ? null : ['type' => 'tab', 'title' => $name !== '' ? $name : $url, 'url' => $url];
        }
        if (($node['type'] ?? null) !== 'folder' || !is_array($node['children'] ?? null)) {
            return null;
        }
        $children = [];
        foreach ($node['children'] as $child) {
            if ($remaining <= 0) {
                break;
            }
            $item = self::chromiumBookmark($child, $remaining);
            if ($item !== null) {
                $children[] = $item;
            }
        }
        return $children === [] ? null : ['type' => 'folder', 'title' => $name, 'children' => $children];
    }

    /** Read labels only, not code, grants or preferences. Neither the label nor
     * the source manifest is trusted for installation. Only a fixed Store URL
     * constructed from the validated directory ID can be opened for review.
     * @return list<array{id:string,name:string}>
     */
    public static function chromiumStoreListings(string $profile): array
    {
        $dir = rtrim($profile, '/') . '/Extensions';
        if (!is_dir($dir) || is_link($dir) || !is_readable($dir)) {
            return [];
        }
        $out = [];
        $budget = 4096;
        foreach (new \DirectoryIterator($dir) as $entry) {
            if (--$budget < 1 || count($out) >= 256) {
                break;
            }
            $id = $entry->getFilename();
            if (!preg_match('/^[a-p]{32}$/D', $id) || $entry->isLink() || !$entry->isDir() || !$entry->isReadable()) {
                continue;
            }
            $latest = '';
            foreach (new \DirectoryIterator($entry->getPathname()) as $version) {
                if (--$budget < 1) {
                    break;
                }
                $v = $version->getFilename();
                if (
                    !$version->isLink()
                    && $version->isDir()
                    && preg_match('/^\d+(?:\.\d+){0,3}_\d+$/D', $v)
                    && ($latest === '' || version_compare($v, $latest, '>'))
                ) {
                    $latest = $v;
                }
            }
            $path = $entry->getPathname() . '/' . $latest . '/manifest.json';
            if ($latest === '' || is_link($path) || !is_file($path)) {
                continue;
            }
            $raw = @file_get_contents($path, length: 262145);
            if (!is_string($raw) || strlen($raw) > 262144) {
                continue;
            }
            $manifest = json_decode($raw, true, 48);
            if (
                ($manifest['update_url'] ?? '') !== 'https://clients2.google.com/service/update2/crx'
                || !in_array($manifest['manifest_version'] ?? null, [2, 3], true)
            ) {
                continue;
            }
            $name = $manifest['name'] ?? '';
            $name = is_string($name) ? trim((string) preg_replace('/\p{C}/u', '', $name)) : '';
            $out[] = [
                'id' => $id,
                'name' => $name === '' || str_starts_with($name, '__MSG_') ? $id : mb_substr($name, 0, 80),
            ];
        }
        return $out;
    }

    public static function defaultArcDirectory(): string
    {
        return (getenv('HOME') ?: '') . '/Library/Application Support/Arc';
    }

    public static function defaultDiaFile(): string
    {
        return (getenv('HOME') ?: '') . '/Library/Application Support/Dia/StorableProfileContainers.json';
    }

    private static function safeUrl(string $raw): ?string
    {
        try {
            $u = NavigationInput::url($raw);
            return $u === 'about:blank' ? null : $u;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<array<string,mixed>> */
    private static function arcObjects(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (is_array($entry)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** @return list<array{0:string,1:string}> */
    private static function arcPairs(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        if (array_is_list($value)) {
            for ($i = 0; ($i + 1) < count($value); $i += 2) {
                $k = self::arcKey($value[$i]);
                $v = is_string($value[$i + 1]) ? $value[$i + 1] : null;
                if ($k !== null && $v !== null) {
                    $out[] = [$k, $v];
                }
            }
        } else {
            foreach ($value as $k => $v) {
                if (is_string($v)) {
                    $out[] = [(string) $k, $v];
                }
            }
        }
        return $out;
    }

    private static function arcKey(mixed $v): ?string
    {
        if (is_string($v)) {
            return $v;
        }
        if (!is_array($v)) {
            return null;
        }
        if (isset($v['default'])) {
            return 'default';
        }
        if (is_array($v['custom'] ?? null) && is_string($v['custom']['_0']['directoryBasename'] ?? null)) {
            return $v['custom']['_0']['directoryBasename'];
        }
        return null;
    }

    private static function arcProfileKey(mixed $v): string
    {
        return self::arcKey($v) ?? 'default';
    }
}
