<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Pure tab model: stable identity, order and independent navigation state. The regular windows share one tree of tabs,
 * as Nook's TabsController holds one for all its windows: each window's model shares the items, its selection is its own. */
final class BrowserTabs
{
    /** @var array<string, array{id:string,spaceId:?string,profileId:?string,savedId:?string,sessionKey:string,title:string,customTitle:?string,titleIsFallback:bool,url:string,pendingUrl:?string,showWeb:bool,loading:bool,loadCommitted:bool,back:bool,forward:bool,zoom:float,muted:bool,audible:bool,faviconOrigin:?string,favicon:?\MyPHP\UI\Image,faviconPng:?string,ordPos:?int,loadError:?array{code:int,kind:string,url:string,host:string,title:string,message:string},blockedUrl:?string}> */
    public array $items = [];
    public string $selection = '';
    private int $nextId = 1;

    /** A window's model; given $shared, another window's, it shares that one's tabs and keeps a selection of its own. */
    public function __construct(
        ?self $shared = null,
        private readonly string $prefix = 'tab-',
    ) {
        if ($shared !== null) {
            $this->items = &$shared->items;
            $this->nextId = &$shared->nextId;
        }
    }

    /** The window closes while others go on: its model lets go of the shared tabs, which stay theirs. */
    public function detach(): void
    {
        $items = $this->items;
        $next = $this->nextId;
        unset($this->items, $this->nextId);
        $this->items = $items;
        $this->nextId = $next;
    }

    /** Keep the page listener's stable ID and never recycle it in the receiving window. */
    public function acceptInEmptyWindow(self $source, string $id, string $space): void
    {
        if ($this->items || !isset($source->items[$id])) {
            throw new \LogicException('Expected an existing tab and an empty destination');
        }
        $this->acceptMovedTab($source, $id, $space);
    }

    public function acceptMovedTab(self $source, string $id, string $space): void
    {
        if (isset($this->items[$id]) || !isset($source->items[$id])) {
            throw new \LogicException('Cannot overwrite a tab');
        }
        $this->nextId = max($this->nextId, $source->nextId);
        $this->items[$id] = ['spaceId' => $space, 'ordPos' => null] + $source->items[$id];
        $this->selection = $id;
    }

    public function add(
        string $url,
        bool $select = true,
        ?string $profileId = null,
        ?string $spaceId = null,
        ?string $savedId = null,
        ?string $sessionKey = null,
        bool $lazy = false,
        ?string $title = null,
        ?int $ordPos = null,
    ): string {
        $id = $this->prefix . $this->nextId++;
        $hasTitle = $title !== null && $title !== '';
        $this->items[$id] = [
            'id' => $id,
            'spaceId' => $spaceId,
            'profileId' => $profileId,
            'savedId' => $savedId,
            'sessionKey' => $sessionKey ?? BrowserId::make(),
            'title' => $hasTitle ? $title : self::fallbackTitle($url),
            'customTitle' => null,
            'titleIsFallback' => !$hasTitle,
            'url' => $url,
            'pendingUrl' => null,
            'showWeb' => !$lazy && $url !== 'about:blank',
            'loading' => !$lazy && $url !== 'about:blank',
            'loadCommitted' => false,
            'back' => false,
            'forward' => false,
            'zoom' => 1.0,
            'muted' => false,
            'audible' => false,
            'faviconOrigin' => null,
            'favicon' => null,
            'faviconPng' => null,
            'topColor' => null,
            'ordPos' => $ordPos,
            'loadError' => null,
            'blockedUrl' => null,
        ];
        if ($select || $this->selection === '') {
            $this->selection = $id;
        }
        return $id;
    }

    /** Classify CEF/Chromium net error codes into user-facing native error page states (ref: Nook LoadErrorView).
     * @return array{code:int,kind:string,url:string,host:string,title:string,message:string} */
    /** Seconds before an error page loads itself again, as Chrome's does: the first reload, the second, and so on, the last for every one after (NetErrorAutoReloader, kDelays). */
    public const AUTO_RELOAD_DELAYS = [1.0, 5.0, 30.0, 60.0, 300.0, 600.0, 1800.0];
    /** The title a tab is kept under until a page gives it one: a key of the catalogs, said where it is shown (BrowserState::tabLabel). */
    public const NEW_TAB_TITLE = 'New Tab';
    /**
     * Errors Chrome's error pages do not reload for, which a reload does not mend (NetErrorAutoReloader, ShouldAutoReload): an unknown scheme,
     * a TLS protocol failure, client-certificate failures, a pinned key missing, requests the browser or its administrator blocked, an
     * authentication prompt, an HTTP error status, a refused or revoked network access, an unsafe redirect. Certificate errors besides.
     */
    private const AUTO_RELOAD_NEVER = [
        -302,
        -107,
        -117,
        -134,
        -135,
        -141,
        -177,
        -150,
        -20,
        -22,
        -30,
        -35,
        -338,
        -379,
        -385,
        -33,
        -311,
    ];

    /** Whether the error page of a load that failed with $code loads itself again. */
    public static function autoReloads(int $code, string $url): bool
    {
        $certificate = $code <= -200 && $code > -220;
        return (
            in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && !$certificate
            && !in_array($code, self::AUTO_RELOAD_NEVER, true)
        );
    }

    /** Seconds before an error page that already reloaded itself $count times does so again. */
    public static function autoReloadDelay(int $count): float
    {
        return self::AUTO_RELOAD_DELAYS[min($count, count(self::AUTO_RELOAD_DELAYS) - 1)];
    }

    /** A page process's crashes that make one burst: those this many seconds apart (Nook's PageSession). */
    public const CRASH_BURST = 30.0;
    /** The crashes of a burst after which the page is left without a process, Reload trying again. */
    public const CRASH_RELOADS = 4;

    /**
     * Which crash of its burst a page's process ending at $now is: its last crash at $lastAt, the $lastCount of that burst, or none;
     * the system woke at $wokeAt, which begins a new burst, as the services new processes need start again then.
     */
    public static function crashCount(?float $lastAt, int $lastCount, float $now, float $wokeAt): int
    {
        return $lastAt !== null && ($now - $lastAt) <= self::CRASH_BURST && $lastAt >= $wokeAt ? $lastCount + 1 : 1;
    }

    /** Seconds before a page whose process ended for the $count-th time of its burst loads again: 2, 4, 6, 8. */
    public static function crashReloadDelay(int $count): float
    {
        return $count * 2.0;
    }

    /** What Chromium's error page says of a failed load it has no other words for (localized_error.cc, the default of GetErrorMapEntry). */
    private const
        NET_ERROR_HEADING = 'This site can’t be reached',
        NET_ERROR_SUMMARY = 'The webpage at {url} might be temporarily down or it may have moved permanently to a new web address.'
    ;
    /**
     * Chromium's words for a failed load, by its network error: the error's name, the heading and the summary of Chromium's own
     * error page ({host} and {url} are the page's), from net_error_options of components/error_page/common/localized_error.cc and
     * the strings of components/error_page_strings.grdp, Chromium 158. Left out: the errors of an administrator's policy, which
     * this browser has none of; the request an extension blocked and the pinned key, whose words are elsewhere in Chromium.
     */
    private const NET_ERRORS = [
        -7 => ['ERR_TIMED_OUT', 'This site can’t be reached', '{host} took too long to respond.'],
        -118 => ['ERR_CONNECTION_TIMED_OUT', 'This site can’t be reached', '{host} took too long to respond.'],
        -100 => ['ERR_CONNECTION_CLOSED', 'This site can’t be reached', '{host} unexpectedly closed the connection.'],
        -101 => ['ERR_CONNECTION_RESET', 'This site can’t be reached', 'The connection was reset.'],
        -102 => ['ERR_CONNECTION_REFUSED', 'This site can’t be reached', '{host} refused to connect.'],
        -104 => ['ERR_CONNECTION_FAILED', 'This site can’t be reached', '{host} is currently unreachable.'],
        -105 => [
            'ERR_NAME_NOT_RESOLVED',
            'This site can’t be reached',
            '{host}’s server IP address could not be found.',
        ],
        -166 => [
            'ERR_ICANN_NAME_COLLISION',
            'This site can’t be reached',
            'This site on the company, organization or school intranet has the same URL as an external website. Try contacting your system administrator.',
        ],
        -109 => ['ERR_ADDRESS_UNREACHABLE', 'This site can’t be reached', '{url} is unreachable.'],
        -138 => [
            'ERR_NETWORK_ACCESS_DENIED',
            'Your Internet access is blocked',
            'Firewall or antivirus software may have blocked the connection.',
        ],
        -130 => [
            'ERR_PROXY_CONNECTION_FAILED',
            'No internet',
            'There is something wrong with the proxy server, or the address is incorrect.',
        ],
        -6 => ['ERR_FILE_NOT_FOUND', 'Your file couldn’t be accessed', 'It may have been moved, edited, or deleted.'],
        -14 => [
            'ERR_UPLOAD_FILE_CHANGED',
            'Your file couldn’t be accessed',
            'It may have been moved, edited, or deleted.',
        ],
        -400 => [
            'ERR_CACHE_MISS',
            'This site can’t be loaded from the cache',
            'The saved (cached) copy of this site was unreadable.',
        ],
        -401 => [
            'ERR_CACHE_READ_FAILURE',
            'This site can’t be loaded from the cache',
            'The saved (cached) copy of this site was unreadable.',
        ],
        -331 => ['ERR_NETWORK_IO_SUSPENDED', 'Your connection was interrupted', 'Your computer went to sleep.'],
        -310 => ['ERR_TOO_MANY_REDIRECTS', 'This page isn’t working', '{host} redirected you too many times.'],
        -324 => ['ERR_EMPTY_RESPONSE', 'This page isn’t working', '{host} didn’t send any data.'],
        -346 => [
            'ERR_RESPONSE_HEADERS_MULTIPLE_CONTENT_LENGTH',
            'This page isn’t working',
            '{host} sent an invalid response.',
        ],
        -349 => [
            'ERR_RESPONSE_HEADERS_MULTIPLE_CONTENT_DISPOSITION',
            'This page isn’t working',
            '{host} sent an invalid response.',
        ],
        -350 => [
            'ERR_RESPONSE_HEADERS_MULTIPLE_LOCATION',
            'This page isn’t working',
            '{host} sent an invalid response.',
        ],
        -370 => ['ERR_INVALID_HTTP_RESPONSE', 'This page isn’t working', '{host} sent an invalid response.'],
        -354 => [
            'ERR_CONTENT_LENGTH_MISMATCH',
            'This page isn’t working',
            '{host} unexpectedly closed the connection.',
        ],
        -355 => [
            'ERR_INCOMPLETE_CHUNKED_ENCODING',
            'This page isn’t working',
            '{host} unexpectedly closed the connection.',
        ],
        -303 => ['ERR_INVALID_REDIRECT', 'This page isn’t working', '{host} sent an invalid response.'],
        -107 => [
            'ERR_SSL_PROTOCOL_ERROR',
            'This site can’t provide a secure connection',
            '{host} sent an invalid response.',
        ],
        -117 => [
            'ERR_BAD_SSL_CLIENT_AUTH_CERT',
            'Access to {host} was denied',
            '{host} didn’t accept your login certificate, or one may not have been provided.',
        ],
        -141 => [
            'ERR_SSL_CLIENT_AUTH_SIGNATURE_FAILED',
            'Access to {host} was denied',
            'There was a problem using your login certificate.',
        ],
        -135 => [
            'ERR_SSL_CLIENT_AUTH_CERT_NO_PRIVATE_KEY',
            'Access to {host} was denied',
            'There was a problem using your login certificate.',
        ],
        -177 => [
            'ERR_SSL_CLIENT_AUTH_NO_COMMON_ALGORITHMS',
            'Access to {host} was denied',
            'There was a problem using your login certificate.',
        ],
        -164 => [
            'ERR_SSL_CLIENT_AUTH_CERT_BAD_FORMAT',
            'Access to {host} was denied',
            'There was a problem using your login certificate.',
        ],
        -180 => ['ERR_TLS13_DOWNGRADE_DETECTED', 'This site can’t be reached', '{host} is currently unreachable.'],
        -139 => [
            'ERR_TEMPORARILY_THROTTLED',
            'This site can’t be reached',
            'The webpage at {url} might be temporarily down or it may have moved permanently to a new web address.',
        ],
        -385 => [
            'ERR_BLOCKED_BY_LOCAL_NETWORK_ACCESS_CHECKS',
            '{host} is blocked',
            'The connection is blocked because it was initiated by a public page to connect to devices or servers on your local network.',
        ],
        -30 => [
            'ERR_BLOCKED_BY_CSP',
            '{host} is blocked',
            'This content is blocked. Contact the site owner to fix the issue.',
        ],
        -21 => ['ERR_NETWORK_CHANGED', 'Your connection was interrupted', 'A network change was detected.'],
        -113 => [
            'ERR_SSL_VERSION_OR_CIPHER_MISMATCH',
            'This site can’t provide a secure connection',
            '{host} uses an unsupported protocol.',
        ],
        -172 => [
            'ERR_SSL_OBSOLETE_CIPHER',
            'This site can’t provide a secure connection',
            '{host} uses an unsupported protocol.',
        ],
        -167 => [
            'ERR_SSL_SERVER_CERT_BAD_FORMAT',
            'This site can’t provide a secure connection',
            '{host} doesn\'t adhere to security standards.',
        ],
        -27 => ['ERR_BLOCKED_BY_RESPONSE', '{host} is blocked', '{host} refused to connect.'],
        -20 => [
            'ERR_BLOCKED_BY_CLIENT',
            '{host} is blocked',
            'Requests to the server have been blocked by an extension.',
        ],
        // Chromium's page lists things to try here, in place of a summary: these are this browser's own words.
        -106 => ['ERR_INTERNET_DISCONNECTED', 'No internet', 'Check your internet connection and try again.'],
    ];

    /**
     * How a failed load is shown: its kind, which picks the symbol; Chromium's name for the error, its heading and its summary. A
     * certificate error keeps this browser's own words, since Chromium shows those on another page, one with a way past it.
     * The heading and the summary are messages of the catalog, said by the view in the language of the moment with 'words',
     * their placeholders: Text($error['title'], ...$error['words']).
     */
    public static function classifyLoadError(int $code, string $url, string $description = ''): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $hostStr = is_string($host) && $host !== '' ? $host : ($url !== '' ? $url : String(localized: 'this site'));
        $kind = match (true) {
            $code === -106 => 'offline',
            $code === -105 || $code === -137 => 'hostNotFound',
            in_array($code, [-100, -101, -102, -103, -104, -109, -118, -138], true) => 'noAnswer',
            $code <= -200 && $code > -220 || $code === -150 => 'certificate', // net::IsCertificateError: the range, and the pinned key
            default => 'other',
        };
        // The engine gives the name of an error this table does not hold.
        $name =
            self::NET_ERRORS[$code][0]
            ?? (preg_match('/^ERR_[A-Z0-9_]+$/', trim($description)) === 1 ? trim($description) : "Error $code");
        [, $title, $message] = $kind === 'certificate'
            ? [
                null,
                'Connection is not private',
                "{host}'s security certificate isn't valid, so AGC Browser refused the connection. No exception was added.",
            ]
            : self::NET_ERRORS[$code] ?? [null, self::NET_ERROR_HEADING, self::NET_ERROR_SUMMARY];
        return [
            'code' => $code,
            'kind' => $kind,
            'url' => $url,
            'host' => $hostStr,
            'name' => $name,
            'title' => $title,
            'message' => $message,
            'words' => ['host' => $hostStr, 'url' => $url !== '' ? $url : $hostStr],
        ];
    }

    public function active(): ?array
    {
        return $this->items[$this->selection] ?? null;
    }

    public function displayAddress(): string
    {
        $tab = $this->active();
        $url = $tab['pendingUrl'] ?? $tab['url'] ?? '';
        return $url === 'about:blank' ? '' : $url;
    }

    private static function fallbackTitle(string $url): string
    {
        return $url === '' || $url === 'about:blank' ? self::NEW_TAB_TITLE : $url;
    }

    /** Mount the browser and label an unloaded tab before starting navigation. */
    public function beginNavigation(string $id, string $url): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        $changes = [
            'pendingUrl' => $url,
            'showWeb' => $url !== 'about:blank',
            'loading' => $url !== 'about:blank',
            'loadCommitted' => false,
            'loadError' => null,
            'blockedUrl' => null,
        ];
        if ($this->items[$id]['titleIsFallback']) {
            $changes['title'] = self::fallbackTitle($url);
        }
        $this->update($id, $changes);
    }

    public function titleChanged(string $id, string $title): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) {
            return;
        }
        // CEF first creates about:blank. Its empty/synthetic title must not
        // erase a known destination or an already reported real title.
        if ($title === '' || $title === 'about:blank') {
            if ($tab['titleIsFallback']) {
                $this->update($id, ['title' => self::fallbackTitle($tab['pendingUrl'] ?? $tab['url'])]);
            }
            return;
        }
        $this->update($id, ['title' => $title, 'titleIsFallback' => false]);
    }

    /** The initial blank commit and canceled loads must not hide a requested page. */
    public function commit(string $id, string $url): void
    {
        $this->addressChanged($id, $url);
        if ($url !== 'about:blank') {
            $this->update($id, ['loadCommitted' => true]);
        } // the blank document a new web view starts with is not the load's
        if ($url !== 'about:blank' && isset($this->items[$id]) && $this->items[$id]['loadError'] !== null) {
            $this->update($id, ['loadError' => null]);
        }
        if ($url === 'about:blank' && ($this->items[$id]['pendingUrl'] ?? null) === null) {
            $this->update($id, ['title' => self::NEW_TAB_TITLE, 'titleIsFallback' => true]);
        }
    }

    /**
     * $url as a page reports it, less the parameter the engine adds to a PDF's address to hide the viewer's toolbar
     * ("toolbar=0" in the fragment, MYPHP_CEF_HIDE_PDF_TOOLBAR): the address the user asked for, which is the one
     * to show, copy, and keep in the history and the session.
     */
    public static function withoutPdfToolbarParameter(string $url): string
    {
        if (str_ends_with($url, '#toolbar=0')) {
            return substr($url, 0, -strlen('#toolbar=0'));
        }
        if (str_ends_with($url, '&toolbar=0') && str_contains($url, '#')) {
            return substr($url, 0, -strlen('&toolbar=0'));
        }
        return $url;
    }

    /** An address notification can be a same-document history change. */
    public function addressChanged(string $id, string $url): void
    {
        if ($url === '' || !isset($this->items[$id])) {
            return;
        }
        $pending = $this->items[$id]['pendingUrl'];
        // The initial blank document may report after a real URL was requested.
        $changes = ['url' => $url];
        if ($url !== 'about:blank' || $pending === 'about:blank') {
            $changes['pendingUrl'] = null;
        }
        if ($url !== 'about:blank') {
            $changes['showWeb'] = true;
            if ($this->items[$id]['titleIsFallback']) {
                $changes['title'] = self::fallbackTitle($url);
            }
        }
        $this->update($id, $changes);
    }

    public function cancelNavigation(string $id): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) {
            return;
        }
        $changes = ['pendingUrl' => null];
        if ($tab['titleIsFallback']) {
            $changes['title'] = self::fallbackTitle($tab['url']);
        }
        $this->update($id, $changes);
    }

    public function update(string $id, array $changes): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        foreach (['profileId', 'spaceId'] as $owner) {
            if (array_key_exists($owner, $changes) && $changes[$owner] !== $this->items[$id][$owner]) {
                throw new \LogicException('A tab cannot change its owning space or profile');
            }
        }
        $this->items[$id] = array_replace($this->items[$id], $changes);
    }

    public function remove(string $id): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        $space = $this->items[$id]['spaceId'];
        $keys = array_keys(array_filter($this->items, static fn(array $row) => $row['spaceId'] === $space));
        $index = array_search($id, $keys, true);
        unset($this->items[$id]);
        if ($this->selection !== $id) {
            return;
        }
        $remaining = array_keys(array_filter($this->items, static fn(array $row) => $row['spaceId'] === $space));
        $this->selection = $remaining[min($index, count($remaining) - 1)] ?? '';
    }

    /** Reorder $id within its Space's ordinary tabs, placing it after $afterId (null = first). */
    public function reorder(string $id, ?string $afterId): void
    {
        $target = $this->items[$id] ?? null;
        if ($target === null || $target['savedId'] !== null || $id === $afterId) {
            return;
        }
        $space = $target['spaceId'];
        $siblings = array_values(array_filter(
            $this->items,
            static fn(array $r) => $r['spaceId'] === $space && $r['savedId'] === null && $r['id'] !== $id,
        ));
        if ($afterId === null) {
            array_unshift($siblings, $target);
        } else {
            $idx = array_find_key($siblings, static fn(array $r) => $r['id'] === $afterId);
            if ($idx === null) {
                return;
            }
            array_splice($siblings, $idx + 1, 0, [$target]);
        }
        $next = [];
        $placed = false;
        foreach ($this->items as $k => $row) {
            if ($row['spaceId'] === $space && $row['savedId'] === null) {
                if (!$placed) {
                    foreach ($siblings as $s) {
                        $next[$s['id']] = $s;
                    }
                    $placed = true;
                }
                continue;
            }
            $next[$k] = $row;
        }
        if (!$placed) {
            foreach ($siblings as $s) {
                $next[$s['id']] = $s;
            }
        }
        $this->items = $next;
    }
}
