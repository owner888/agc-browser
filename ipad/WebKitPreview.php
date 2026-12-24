<?php

declare(strict_types=1);

namespace AgcBrowser\IPad;

use MyPHP\{ContentRules, DevTools, NavigateEvent, PageOptions, WebEngine, WebView, WebViewOptions, Window};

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
