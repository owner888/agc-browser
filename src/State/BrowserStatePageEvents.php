<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{LoadError, TitleEvent, WebView};

/** Document lifecycle shared by the two engines; engine-specific services stay at creation. */
trait BrowserStatePageEvents
{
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
        return $weak;
    }
}
