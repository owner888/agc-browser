<?php

declare(strict_types=1);

namespace AgcBrowser\IPad;

use MyPHP\{ContentRules, DevTools, LoadError, NavigateEvent, PageOptions, WebEngine, WebView, WebViewOptions, Window};
use MyPHP\Native\iOS;

/** Only bundled documents until the native WKNavigationDelegate/security gate passes. */
final class WebKitPreview
{
    public const int TAB_LIMIT = 12;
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

    /** Compile once from the startup Fiber, before the first native tab. */
    public function prepare(): void
    {
        $this->networkBlock ??= ContentRules::compile('agc.preview.offline', <<<'JSON'
        [
            {"trigger":{"url-filter":"^https?://"},"action":{"type":"block"}},
            {"trigger":{"url-filter":"^wss?://"},"action":{"type":"block"}}
        ]
        JSON);
    }

    /** Only needed if WebKit stops before the very first commit. Never use a tab title or URL as HTML. */
    private \WeakMap $numbers;

    public function __construct()
    {
        $this->numbers = new \WeakMap();
    }

    /** @return array{string, ?WebView} A headless workspace has no native window. */
    public function create(?Window $window): array
    {
        $number = ++$this->sequence;
        $title = "Preview $number";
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
            page: new PageOptions(untrusted: true, devTools: DevTools::Disabled, contentRules: [$this->networkBlock]),
            engine: WebEngine::System,
        ));
        try {
            // MyPHP blocks local links synchronously. Deny any further requests
            // that reach the app; explicit HTML reload is handled before this hook.
            $view->page()->on('willNavigate', static fn(NavigateEvent $event) => $event->preventDefault());
            $this->numbers[$view] = $number;
            $this->loadInitial($view);
        } catch (\Throwable $error) {
            $view->destroy();
            throw $error;
        }
        return [$title, $view];
    }

    public function loadInitial(WebView $view): void
    {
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
