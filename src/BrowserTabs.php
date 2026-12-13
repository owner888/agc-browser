<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Pure tab model: stable identity, order and independent navigation state. */
final class BrowserTabs
{
    /** @var array<string, array{id:string,spaceId:?string,profileId:?string,savedId:?string,sessionKey:string,title:string,customTitle:?string,titleIsFallback:bool,url:string,pendingUrl:?string,showWeb:bool,loading:bool,loadCommitted:bool,back:bool,forward:bool,zoom:float,muted:bool,audible:bool,faviconOrigin:?string,favicon:?\MyPHP\UI\Image,faviconPng:?string,ordPos:?int,loadError:?array{code:int,kind:string,url:string,host:string,title:string,message:string},blockedUrl:?string}> */
    public array $items = [];
    public string $selection = '';
    private int $nextId = 1;

    public function add(string $url, bool $select = true, ?string $profileId = null, ?string $spaceId = null, ?string $savedId = null, ?string $sessionKey = null, bool $lazy = false, ?string $title = null, ?int $ordPos = null): string
    {
        $id = 'tab-' . $this->nextId++;
        $hasTitle = $title !== null && $title !== '';
        $this->items[$id] = ['id' => $id, 'spaceId' => $spaceId, 'profileId' => $profileId, 'savedId' => $savedId, 'sessionKey' => $sessionKey ?? \MyPHP\Plugins\Chromium\Profile::newId(), 'title' => $hasTitle ? $title : self::fallbackTitle($url), 'customTitle' => null, 'titleIsFallback' => !$hasTitle, 'url' => $url, 'pendingUrl' => null, 'showWeb' => !$lazy && $url !== 'about:blank', 'loading' => !$lazy && $url !== 'about:blank', 'loadCommitted' => false, 'back' => false, 'forward' => false, 'zoom' => 1.0, 'muted' => false, 'audible' => false, 'faviconOrigin' => null, 'favicon' => null, 'faviconPng' => null, 'ordPos' => $ordPos, 'loadError' => null, 'blockedUrl' => null];
        if ($select || $this->selection === '') { $this->selection = $id; }
        return $id;
    }

    /** Classify CEF/Chromium net error codes into user-facing native error page states (ref: Nook LoadErrorView).
     * @return array{code:int,kind:string,url:string,host:string,title:string,message:string} */
    /** Seconds before an error page loads itself again, as Chrome's does: the first reload, the second, and so on, the last for every one after (NetErrorAutoReloader, kDelays). */
    public const AUTO_RELOAD_DELAYS = [1.0, 5.0, 30.0, 60.0, 300.0, 600.0, 1800.0];
    /**
     * Errors Chrome's error pages do not reload for, which a reload does not mend (NetErrorAutoReloader, ShouldAutoReload): an unknown scheme,
     * a TLS protocol failure, client-certificate failures, a pinned key missing, requests the browser or its administrator blocked, an
     * authentication prompt, an HTTP error status, a refused or revoked network access, an unsafe redirect. Certificate errors besides.
     */
    private const AUTO_RELOAD_NEVER = [-302, -107, -117, -134, -135, -141, -177, -150, -20, -22, -30, -35, -338, -379, -385, -33, -311];

    /** Whether the error page of a load that failed with $code loads itself again. */
    public static function autoReloads(int $code, string $url): bool
    {
        $certificate = $code <= -200 && $code > -220;
        return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) && !$certificate && !in_array($code, self::AUTO_RELOAD_NEVER, true);
    }

    /** Seconds before an error page that already reloaded itself $count times does so again. */
    public static function autoReloadDelay(int $count): float { return self::AUTO_RELOAD_DELAYS[min($count, count(self::AUTO_RELOAD_DELAYS) - 1)]; }

    public static function classifyLoadError(int $code, string $url, string $description = ''): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $hostStr = is_string($host) && $host !== '' ? $host : ($url !== '' ? $url : 'this site');
        if ($code === -106) {
            return ['code' => $code, 'kind' => 'offline', 'url' => $url, 'host' => $hostStr,
                'title' => "You're offline", 'message' => 'Check your internet connection and try again.'];
        }
        if ($code === -105 || $code === -137) {
            return ['code' => $code, 'kind' => 'hostNotFound', 'url' => $url, 'host' => $hostStr,
                'title' => 'Site not found', 'message' => "AGC Browser couldn't find {$hostStr}. Check the address for typos."];
        }
        if (in_array($code, [-100, -101, -102, -103, -104, -109, -118, -138], true)) {
            return ['code' => $code, 'kind' => 'noAnswer', 'url' => $url, 'host' => $hostStr,
                'title' => "Site can't be reached", 'message' => "{$hostStr} didn't respond. The site may be temporarily down."];
        }
        if ($code <= -200 && $code > -220) {
            return ['code' => $code, 'kind' => 'certificate', 'url' => $url, 'host' => $hostStr,
                'title' => 'Connection is not private',
                'message' => "{$hostStr}'s security certificate isn't valid, so AGC Browser refused the connection. No exception was added."];
        }
        $msg = trim($description) !== '' ? trim($description) : "Could not load {$hostStr} (error {$code}).";
        return ['code' => $code, 'kind' => 'other', 'url' => $url, 'host' => $hostStr, 'title' => 'Page failed to load', 'message' => $msg];
    }

    public function active(): ?array { return $this->items[$this->selection] ?? null; }

    public function displayAddress(): string
    {
        $tab = $this->active();
        $url = $tab['pendingUrl'] ?? $tab['url'] ?? '';
        return $url === 'about:blank' ? '' : $url;
    }

    private static function fallbackTitle(string $url): string
    {
        return $url === '' || $url === 'about:blank' ? 'New Tab' : $url;
    }

    /** Mount the browser and label an unloaded tab before starting navigation. */
    public function beginNavigation(string $id, string $url): void
    {
        if (!isset($this->items[$id])) { return; }
        $changes = ['pendingUrl' => $url, 'showWeb' => $url !== 'about:blank', 'loading' => $url !== 'about:blank', 'loadCommitted' => false, 'loadError' => null, 'blockedUrl' => null];
        if ($this->items[$id]['titleIsFallback']) { $changes['title'] = self::fallbackTitle($url); }
        $this->update($id, $changes);
    }

    public function titleChanged(string $id, string $title): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) { return; }
        // CEF first creates about:blank. Its empty/synthetic title must not
        // erase a known destination or an already reported real title.
        if ($title === '' || $title === 'about:blank') {
            if ($tab['titleIsFallback']) { $this->update($id, ['title' => self::fallbackTitle($tab['pendingUrl'] ?? $tab['url'])]); }
            return;
        }
        $this->update($id, ['title' => $title, 'titleIsFallback' => false]);
    }

    /** The initial blank commit and canceled loads must not hide a requested page. */
    public function commit(string $id, string $url): void
    {
        $this->addressChanged($id, $url);
        if ($url !== 'about:blank') { $this->update($id, ['loadCommitted' => true]); } // the blank document a new web view starts with is not the load's
        if ($url !== 'about:blank' && isset($this->items[$id]) && $this->items[$id]['loadError'] !== null) {
            $this->update($id, ['loadError' => null]);
        }
        if ($url === 'about:blank' && ($this->items[$id]['pendingUrl'] ?? null) === null) {
            $this->update($id, ['title' => 'New Tab', 'titleIsFallback' => true]);
        }
    }

    /**
     * $url as a page reports it, less the parameter the engine adds to a PDF's address to hide the viewer's toolbar
     * ("toolbar=0" in the fragment, MYPHP_CEF_HIDE_PDF_TOOLBAR): the address the user asked for, which is the one
     * to show, copy, and keep in the history and the session.
     */
    public static function withoutPdfToolbarParameter(string $url): string
    {
        if (str_ends_with($url, '#toolbar=0')) { return substr($url, 0, -strlen('#toolbar=0')); }
        if (str_ends_with($url, '&toolbar=0') && str_contains($url, '#')) { return substr($url, 0, -strlen('&toolbar=0')); }
        return $url;
    }

    /** An address notification can be a same-document history change. */
    public function addressChanged(string $id, string $url): void
    {
        if ($url === '' || !isset($this->items[$id])) { return; }
        $pending = $this->items[$id]['pendingUrl'];
        // The initial blank document may report after a real URL was requested.
        $changes = ['url' => $url];
        if ($url !== 'about:blank' || $pending === 'about:blank') { $changes['pendingUrl'] = null; }
        if ($url !== 'about:blank') {
            $changes['showWeb'] = true;
            if ($this->items[$id]['titleIsFallback']) { $changes['title'] = self::fallbackTitle($url); }
        }
        $this->update($id, $changes);
    }

    public function cancelNavigation(string $id): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) { return; }
        $changes = ['pendingUrl' => null];
        if ($tab['titleIsFallback']) { $changes['title'] = self::fallbackTitle($tab['url']); }
        $this->update($id, $changes);
    }

    public function update(string $id, array $changes): void
    {
        if (!isset($this->items[$id])) { return; }
        foreach (['profileId', 'spaceId'] as $owner) {
            if (array_key_exists($owner, $changes) && $changes[$owner] !== $this->items[$id][$owner]) { throw new \LogicException('A tab cannot change its owning space or profile'); }
        }
        $this->items[$id] = array_replace($this->items[$id], $changes);
    }

    public function remove(string $id): void
    {
        if (!isset($this->items[$id])) { return; }
        $space = $this->items[$id]['spaceId'];
        $keys = array_keys(array_filter($this->items, static fn(array $row) => $row['spaceId'] === $space));
        $index = array_search($id, $keys, true);
        unset($this->items[$id]);
        if ($this->selection !== $id) { return; }
        $remaining = array_keys(array_filter($this->items, static fn(array $row) => $row['spaceId'] === $space));
        $this->selection = $remaining[min($index, count($remaining) - 1)] ?? '';
    }

    /** Reorder $id within its Space's ordinary tabs, placing it after $afterId (null = first). */
    public function reorder(string $id, ?string $afterId): void
    {
        $target = $this->items[$id] ?? null;
        if ($target === null || $target['savedId'] !== null || $id === $afterId) { return; }
        $space = $target['spaceId'];
        $siblings = array_values(array_filter($this->items, static fn(array $r) => $r['spaceId'] === $space && $r['savedId'] === null && $r['id'] !== $id));
        if ($afterId === null) {
            array_unshift($siblings, $target);
        } else {
            $idx = array_find_key($siblings, static fn(array $r) => $r['id'] === $afterId);
            if ($idx === null) { return; }
            array_splice($siblings, $idx + 1, 0, [$target]);
        }
        $next = []; $placed = false;
        foreach ($this->items as $k => $row) {
            if ($row['spaceId'] === $space && $row['savedId'] === null) {
                if (!$placed) {
                    foreach ($siblings as $s) { $next[$s['id']] = $s; }
                    $placed = true;
                }
                continue;
            }
            $next[$k] = $row;
        }
        if (!$placed) {
            foreach ($siblings as $s) { $next[$s['id']] = $s; }
        }
        $this->items = $next;
    }
}
