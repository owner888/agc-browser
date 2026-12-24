<?php

declare(strict_types=1);

namespace AgcBrowser\IPad;

use AgcBrowser\BrowserTabs;
use MyPHP\{DevTools, PageOptions, WebEngine, WebView, WebViewOptions, Window};
use NavigationSplitViewVisibility;

/** A local-only WebKit session. The browser model owns order, selection and IDs. */
final class PreviewState
{
    public const int TAB_LIMIT = 12;

    public ?Window $window = null;
    public readonly BrowserTabs $tabs;
    public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::automatic;

    /** @var array<string, WebView> */
    private array $pages = [];
    private int $fixture = 0;

    public function __construct()
    {
        $this->tabs = new BrowserTabs();
    }

    public function canOpenTab(): bool
    {
        return count($this->tabs->items) < self::TAB_LIMIT;
    }

    public function openTab(): void
    {
        if (!$this->canOpenTab()) {
            return;
        }
        $number = ++$this->fixture;
        $id = $this->tabs->add('about:blank', title: "Preview $number");
        if ($this->window === null) {
            return;
        }
        $page = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true, devTools: DevTools::Disabled),
            engine: WebEngine::System,
        ));
        $page->page()->loadHTML(<<<HTML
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
        $this->pages[$id] = $page;
    }

    public function closeTab(string $id): void
    {
        ($this->pages[$id] ?? null)?->destroy();
        unset($this->pages[$id]);
        $this->tabs->remove($id);
    }

    public function activeView(): ?WebView
    {
        return $this->pages[$this->tabs->selection] ?? null;
    }

    public function tabLabel(array $row): string
    {
        return $row['title'];
    }
}
