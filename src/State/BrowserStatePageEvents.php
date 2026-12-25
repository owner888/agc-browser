<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{LoadError, TitleEvent, WebView};

/** Document lifecycle shared by the two engines; engine-specific services stay at creation. */
trait BrowserStatePageEvents
{
    private function previewLoadFailed(string $id, LoadError $failure): void
    {
        $view = $this->views[$id] ?? null;
        $tab = $this->tabs->items[$id] ?? null;
        if ($view === null || $view->isDestroyed() || $tab === null) {
            return;
        }
        $page = $view->page();
        $error = WebKitPreview::loadError($failure);
        if ($this->preview?->browsing()) {
            $this->tabs->cancelNavigation($id);
            $this->syncAddress($id);
        }
        if ($error === null) {
            $this->tabs->update($id, ['loading' => $page->isLoading()]);
            return;
        }
        // The tab starts with a placeholder about:blank, but only WebKit's
        // committed URL proves there is a document behind a failed request.
        if ($tab['showWeb'] && $page->url() !== '') {
            $this->tabs->update($id, ['loading' => $page->isLoading()]);
            if ($this->tabs->selection === $id) {
                $this->showToast(
                    'exclamationmark.triangle',
                    String(localized: $error['title']),
                    $error['name'],
                    tabId: $id,
                );
            }
            return;
        }
        // Keep a failed first load (or failed recovery) in its own pane.
        // retryFailedLoad reloads only the bundled source, not the denied URL.
        $this->tabs->update($id, [
            'loading' => false,
            'loadCommitted' => false,
            'showWeb' => false,
            'loadError' => $error,
        ]);
    }

    private function observePage(WebView $view, string $id): BrowserPageOwner
    {
        // The page's events reach the window it is in, which the page can move between (Nook's TabsController.window(for:)).
        $weak = new BrowserPageOwner($this->siblings, $id);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak, $id): void {
            $weak->get()?->titled($id, $e->title);
        });
        $view->page()->on('didNavigate', static function (string $url) use ($weak, $id): void {
            $weak->get()?->navigated($id, $url);
        });
        $view->page()->on('loadingChanged', static function (bool $loading, bool $back, bool $forward) use (
            $weak,
            $id,
        ): void {
            $weak->get()?->loading($id, $loading, $back, $forward);
        });
        $view->page()->on('didFinishLoad', static function () use ($weak, $id): void {
            $weak->get()?->finished($id);
        });
        $view->page()->on('didFailLoad', static function (LoadError $e) use ($weak, $id): void {
            $weak->get()?->failed($id, $e);
        });
        $view->page()->on('renderProcessGone', static function (string $reason) use ($weak, $id): void {
            $weak->get()?->rendererGone($id, $reason);
        });
        $view->page()->on('mouseDown', static function () use ($weak, $id): void {
            $weak->get()?->pageMouseDown($id);
        });
        return $weak;
    }
}
