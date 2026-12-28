<?php

declare(strict_types=1);

namespace AgcBrowser\IPad;

use MyPHP\{ContentRules, DevTools, LoadError, NavigateEvent, PageOptions, WebEngine, WebView, WebViewOptions, Window};
use MyPHP\Native\iOS;

/** In-memory iPad WebKit factory. Tests default to a completely offline workspace. */
final class WebKitPreview
{
    /** Fixed bound for isolated fixtures and private workspaces. */
    public const int TAB_LIMIT = 12;
    public const int WORKSPACE_LIMIT = 48;
    public const int LIVE_TARGET = 12;
    public const string LOCAL_ONLY = 'This preview only opens built-in test pages.';

    public const array PROCESS_ERROR = [
        'code' => 2, // WKErrorWebContentProcessTerminated
        'host' => '',
        'kind' => 'terminated',
        'title' => 'This page isn’t working',
        'words' => [],
        'name' => 'WKErrorWebContentProcessTerminated',
        'message' => '',
        'url' => '',
    ];

    /** Match only Foundation URL errors. Never persist a failed URL or display native diagnostic text. */
    public static function loadError(LoadError $failure): ?array
    {
        $code = $failure->getCode();
        $network = $failure->domain === 'NSURLErrorDomain';
        if ($network && $code === -999) {
            return null; // NSURLErrorCancelled is not an error page.
        }
        [$kind, $title] = match ($network ? $code : null) {
            -1009, -1018, -1020 => ['offline', 'No internet'],
            -1003, -1006 => ['hostNotFound', 'This site can’t be reached'],
            -1001, -1004, -1005 => ['noAnswer', 'This site can’t be reached'],
            -1201, -1202, -1203, -1204 => ['certificate', 'Connection is not private'],
            -1200, -1022 => ['secure', 'This site can’t provide a secure connection'],
            -1002 => ['blocked', 'AGC Browser blocked this page'],
            default => ['other', 'This page isn’t working'],
        };
        return [
            'code' => $code,
            'host' => '',
            'kind' => $kind,
            'title' => $title,
            'words' => [],
            'name' => $network ? "NSURLErrorDomain $code" : "Error $code",
            'message' => $kind === 'offline' ? 'Check your internet connection and try again.' : '',
            'url' => '',
        ];
    }

    private int $sequence = 0;
    private ?ContentRules $networkBlock = null;
    private ?ContentRules $privacyBlock = null;
    private \WeakMap $exceptions;

    /** A separate list cannot undo the transport restrictions with an allow rule. */
    public static function privacyRules(): string
    {
        $rules = [];
        foreach (\AgcBrowser\BrowserContentBlocker::DEFAULT_BLOCKED_DOMAINS as $domain) {
            $pattern = str_replace('.', '[.]', $domain);
            foreach (['', '[a-z0-9.-]+[.]'] as $prefix) {
                $rules[] = [
                    'trigger' => ['url-filter' => "^[a-z]+://{$prefix}{$pattern}[.]?/"],
                    'action' => ['type' => 'block'],
                ];
            }
        }
        return json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function blocksTrackers(WebView $view): bool
    {
        return $this->privacyBlock !== null && isset($this->numbers[$view]) && !isset($this->exceptions[$view]);
    }

    public function blockTrackers(WebView $view, bool $on): void
    {
        if (!$this->networkBlock || !$this->privacyBlock || !isset($this->numbers[$view]) || $view->isDestroyed()) {
            throw new \LogicException('No online page');
        }
        $view->page()->setContentRules($this->networkBlock, $on ? $this->privacyBlock : null);
        if ($on) {
            unset($this->exceptions[$view]);
        } else {
            $this->exceptions[$view] = true;
        }
    }

    private ?string $mode = null;

    public function scriptless(): bool
    {
        return $this->mode === 'scriptless';
    }

    public function usesSystemLocation(): bool
    {
        return $this->mode === 'system-location';
    }

    public function browsing(): bool
    {
        return $this->mode !== null && $this->networkBlock !== null;
    }

    /** An explicit HTML search shortcut. User-defined Site Searches take priority. */
    public function resolve(string $draft, string $engine, array $searches): string
    {
        $searches[] = [
            'id' => 'ipad-ddg',
            'keyword' => '!ddg',
            'name' => 'DuckDuckGo HTML',
            'template' => \AgcBrowser\NavigationInput::DUCKDUCKGO_HTML,
        ];
        return \AgcBrowser\NavigationInput::resolve(
            $draft,
            $engine,
            $searches,
            scriptless: $this->mode === 'scriptless',
        );
    }

    /** NavigationInput owns URL vs search. Never send a rejected address to search instead. */
    public static function destination(string $url): string
    {
        $url = \AgcBrowser\NavigationInput::url($url);
        if (
            !preg_match('~^https://([a-z0-9.-]+)(?::443)?(?=[/?#]|$)~iD', $url, $match)
            || !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z-]+$/iD', $match[1])
            || preg_match('/\.(localhost|local|internal|localdomain|arpa|onion)$/iD', $match[1])
        ) {
            throw new \InvalidArgumentException('Enter a public HTTPS website without credentials or a custom port.');
        }
        return $url;
    }

    /** Restrict URL authorities before network access. Not a DNS or LAN firewall. */
    private static function onlineRules(string $mode): string
    {
        $rule = static fn(string $filter, string $type = 'block') => [
            'trigger' => ['url-filter' => $filter],
            'action' => ['type' => $type],
        ];
        $rules = [$rule('^https?://'), $rule('^wss?://')];
        foreach (in_array($mode, ['standard', 'system-location'], true) ? ['https', 'wss'] : ['https'] as $scheme) {
            $rules[] = $rule("^$scheme://[a-z0-9.-]+[.][a-z][a-z-]+/", 'ignore-previous-rules');
            foreach (['localhost', 'local', 'internal', 'localdomain', 'arpa', 'onion'] as $suffix) {
                $rules[] = $rule("^$scheme://[a-z0-9.-]+[.]$suffix/");
            }
        }
        return json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Compile once from the startup Fiber, before the first native tab. */
    public function prepare(): void
    {
        if ($this->online) {
            $mode = iOS::isolatedURLMode() ?? throw new \LogicException('This launcher cannot open isolated websites.');
            $this->privacyBlock ??= ContentRules::compile('agc.ipad.privacy', self::privacyRules());
            $this->networkBlock ??= ContentRules::compile('agc.ipad.https', self::onlineRules($mode));
            $this->mode = $mode;
            return;
        }
        $this->networkBlock ??= ContentRules::compile('agc.preview.offline', <<<'JSON'
        [
            {"trigger":{"url-filter":"^https?://"},"action":{"type":"block"}},
            {"trigger":{"url-filter":"^wss?://"},"action":{"type":"block"}}
        ]
        JSON);
    }

    /** Only needed if WebKit stops before the very first commit. Never use a tab title or URL as HTML. */
    private \WeakMap $numbers;
    private \WeakMap $persistent;

    public function __construct(
        private readonly bool $online = false,
    ) {
        $this->numbers = new \WeakMap();
        $this->exceptions = new \WeakMap();
        $this->persistent = new \WeakMap();
    }

    /** @return array{string, ?WebView} A headless workspace has no native window. */
    public function create(
        ?Window $window,
        ?\MyPHP\Session $session = null,
        bool $initial = true,
        bool $uploads = false,
        bool $historyHosts = false,
    ): array {
        $number = ++$this->sequence;
        $title = $this->browsing() ? 'New Tab' : "Preview $number";
        if ($window === null) {
            return [$title, null];
        }
        if ($this->networkBlock === null) {
            throw new \LogicException('Preview network rules are not ready');
        }
        // A previous install may already have a location grant. Check the
        // live host as well as the staged metadata before allocating a page.
        if (!iOS::locationUndeclaredAndUngranted()) {
            throw new \LogicException('The preview requires an app without location access.');
        }
        $view = $window->newWebView(new WebViewOptions(
            page: new PageOptions(
                untrusted: true,
                allowsCrossOriginRedirects: $this->browsing(),
                allowsCrossOriginFrames: $this->browsing(),
                allowsSameOriginDownloadRedirects: $this->browsing() && $uploads,
                allowsFormReturn: $this->mode === 'standard',
                formReturnLimit: 3,
                swipeNavigation: $this->browsing(),
                swipeNavigationHost: $this->browsing() && $historyHosts,
                session: $this->browsing() ? $session : null,
                allowsFileUploads: $this->browsing() && $uploads,
                devTools: DevTools::Disabled,
                contentRules: $this->privacyBlock ? [$this->networkBlock, $this->privacyBlock] : [$this->networkBlock],
                allowsContentJavaScript: $this->mode !== 'scriptless',
            ),
            engine: WebEngine::System,
        ));
        try {
            if ($this->browsing()) {
                $view->page()->setLinkMenu(
                    String(localized: 'Open'),
                    String(localized: 'Open in New Tab'),
                    String(localized: 'Open in Background'),
                    String(localized: 'Copy Link'),
                    download: $uploads ? String(localized: 'Save Download') : null,
                );
                $view->page()->setFormResubmissionPrompt(
                    String(localized: 'Send this form again? This may repeat an action such as a purchase.'),
                    String(localized: 'Cancel'),
                    String(localized: 'Send'),
                );
            }
            // The native delegate checks origin and host command identity first.
            $view->page()->on('willNavigate', function (NavigateEvent $event): void {
                if ($this->browsing()) {
                    try {
                        self::destination($event->url);
                        return;
                    } catch (\InvalidArgumentException) {
                    }
                }
                $event->preventDefault();
            });
            $this->numbers[$view] = $number;
            $this->persistent[$view] = $session !== null && !$session->isEphemeral();
            if ($initial || !$this->browsing()) {
                $this->loadInitial($view);
            }
        } catch (\Throwable $error) {
            $view->destroy();
            throw $error;
        }
        return [$title, $view];
    }

    public function loadInitial(WebView $view): void
    {
        if ($this->browsing()) {
            $note = $this->persistent[$view] ?? false
                ? 'This profile keeps website data between launches. Clear Site Data turns this off.'
                : 'Tabs in this profile share temporary website data until the last tab closes.';
            if ($this->mode === 'scriptless') {
                $note .= ' Website JavaScript is off on iPadOS 26. Some sites and search results may not work.';
            }
            // Only this bundled document opts in to WebKit's native dark
            // canvas and ink. No style/script permission or remote injection.
            $view->page()->loadHTML(<<<HTML
            <!doctype html><html lang="en"><meta charset="utf-8">
            <meta name="color-scheme" content="light dark">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; base-uri 'none'; form-action 'none'">
            <title>New Tab</title><main><p>Search or enter an HTTPS address in the address bar.</p><p>$note</p><p>For DuckDuckGo HTML search, type <code>!ddg</code> followed by your search terms.</p></main>
            HTML);
            return;
        }
        $number = $this->numbers[$view];
        $view->page()->loadHTML(<<<HTML
        <!doctype html>
        <html lang="en">
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
        <title>Preview $number</title>
        <style>
          :root { color-scheme: light dark; background: Canvas; color: CanvasText; }
          body { font: 17px system-ui; margin: 32px; }
        </style>
        <main>
          <h1>Preview $number</h1>
          <p>Local WebKit test page. No website is loaded.</p>
          <details><summary>Test page interaction</summary>Switch tabs and return. This should stay open.</details>
        </main>
        </html>
        HTML);
    }
}
