<?php

declare(strict_types=1);

namespace AgcBrowser;

use AgcBrowser\IPad\WebKitPreview;
use MyPHP\{DownloadProgress, LoadError, TitleEvent, WebView};

/** Document lifecycle shared by the two engines; engine-specific services stay at creation. */
trait BrowserStatePageEvents
{
    private int $linkSequence = 0;
    /** @var ?\WeakMap<WebView, string> One explicit direction per live regular tab. */
    private ?\WeakMap $directWebKitLinks = null;

    public function webKitLinkPair(array $offer): ?string
    {
        if (
            $offer['new']
            || ($offer['download'] ?? false)
            || $this->isPrivate()
            || !self::restorableWebKitURL($offer['source'])
            || !self::restorableWebKitURL($offer['url'])
        ) {
            return null;
        }
        $from = strtolower((string) parse_url($offer['source'], PHP_URL_HOST));
        $to = strtolower((string) parse_url($offer['url'], PHP_URL_HOST));
        if ($to === $from || strlen($from) > 32 || strlen($to) > 32) {
            return null;
        }
        return "$from → $to";
    }

    /** @var ?array{tab:string,source:string,url:string,new:bool,download?:bool,sequence?:int} Never a gesture or permission. */
    public ?array $linkOffer = null;
    /** @var array<string,array{host:string,started:int,profile:string}> Never retain a download URL or a Files path. */
    private array $pendingExports = [];
    /** @var array<string,DownloadProgress> Native transfer tokens are scoped to the owning tab. */
    public array $webKitTransfers = [];
    public bool $confirmDeferDownload = false;
    public ?int $deferDownloadToken = null;

    public function controlWebKitDownload(string $id, int $token, string $action): bool
    {
        if (
            $this->closed
            || $this->privateWorkspace !== null
            || $this->isPrivate()
            || $this->tabs->selection !== $id
            || ($this->webKitTransfers[$id]->id ?? null) !== $token
        ) {
            return false;
        }
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) {
            return false;
        }
        $snapshot = $this->webKitTransfers[$id];
        return match ($action) {
            'cancel' => $view->page()->cancelDownload($token),
            'defer' => $this->keepsWebsiteData()
                && $snapshot->status === \MyPHP\DownloadStatus::Paused
                && $view->page()->deferDownload($token),
            'pause' => $snapshot->canPause && $view->page()->pauseDownload($token),
            'resume' => $snapshot->status === \MyPHP\DownloadStatus::Paused && $view->page()->resumeDownload($token),
            default => false,
        };
    }

    private function blockedLink(string $id, string $url, bool $new, bool $download = false): void
    {
        $tab = $this->tabs->active();
        if (
            !$this->preview?->browsing()
            || $this->closed
            || ($tab['id'] ?? null) !== $id
            || !$tab['showWeb']
            || $tab['loading']
            || $this->addressPanelVisible()
            || $this->linkOffer !== null
            || $this->privateWorkspace !== null
            || $download
            && (isset($this->pendingExports[$id]) || $this->isPrivate() || ($tab['secureContent'] ?? false) !== true)
        ) {
            return;
        }
        try {
            $url = WebKitPreview::destination($url);
        } catch (\InvalidArgumentException) {
            return;
        }
        if ($download && FaviconCache::origin($url) !== FaviconCache::origin($tab['url'])) {
            return;
        }
        $this->linkOffer = [
            'tab' => $id,
            'source' => $tab['url'],
            'url' => $url,
            'new' => $new,
            'sequence' => ++$this->linkSequence,
        ];
        if ($download) {
            $this->linkOffer['download'] = true;
            $this->showToast(
                'arrow.down.circle',
                String(localized: 'Save Download'),
                parse_url($url, PHP_URL_HOST),
                tabId: $id,
            );
            return;
        }
        $view = $this->activeView();
        if (
            $view
            && isset($this->directWebKitLinks[$view])
            && $this->directWebKitLinks[$view] === $this->webKitLinkPair($this->linkOffer)
        ) {
            $this->reviewLink($this->linkOffer, 'open');
            return;
        }
        $this->showToast('link', String(localized: 'Open Link'), parse_url($url, PHP_URL_HOST), tabId: $id);
    }

    /** Even scripted links need an exact offer and explicit per-link or per-pair approval. */
    public function reviewLink(array $offer, string $action = 'edit'): void
    {
        if ($this->linkOffer !== $offer || $this->closed) {
            return;
        }
        $this->linkOffer = null;
        $tab = $this->tabs->active();
        if (
            ($tab['id'] ?? null) !== $offer['tab']
            || $tab['url'] !== $offer['source']
            || $this->privateWorkspace !== null
            || $tab['loading']
            || !$tab['showWeb']
            || $this->addressPanelVisible()
        ) {
            return;
        }
        $this->dismissToast();
        if ($action === 'dismiss') {
            return;
        }
        if ($offer['download'] ?? false) {
            if ($action === 'edit') {
                $this->performLinkAction($offer['tab'], $offer['url'], 'download');
            }
            return;
        }
        if ($action === 'edit') {
            $this->beginAddress($offer['new'], true, link: $offer['url']);
            return;
        }
        if ($action === 'remember') {
            $pair = $this->webKitLinkPair($offer);
            $view = $this->activeView();
            if (
                !$pair
                || !$view
                || $view->isDestroyed()
                || $view->page()->url() !== $offer['source']
                || $view->page()->isLoading()
                || $this->historyVisible
                || $this->libraryVisible
            ) {
                return;
            }
            $this->directWebKitLinks ??= new \WeakMap();
            $this->directWebKitLinks[$view] = $pair;
            $action = 'open';
        }
        $this->performLinkAction($offer['tab'], $offer['url'], $action, $offer['new']);
    }

    public function saveWebKitPDF(array $site): void
    {
        if ($site === $this->webKitSiteDisplay() && $this->webKitShareURL() !== null && $this->isCurrentPagePdf()) {
            if (($this->tabs->active()['secureContent'] ?? false) !== true) {
                $this->report('The operation couldn’t be completed.');
                return;
            }
            $this->performLinkAction($site['tab'], $site['url'], 'pdf');
        }
    }

    /** Toolbar and long-press actions use the same live page and URL checks. */
    private function performLinkAction(string $id, string $target, string $action, bool $newWindow = false): void
    {
        $tab = $this->tabs->active();
        $view = $this->activeView();
        if (
            !$this->preview?->browsing()
            || $this->closed
            || $this->privateWorkspace !== null
            || $this->addressPanelVisible()
            || ($tab['id'] ?? null) !== $id
            || !$tab['showWeb']
            || $tab['loading']
            || $view === null
            || $view->isDestroyed()
            || $view->page()->isLoading()
            || $view->page()->url() !== $tab['url']
            || $this->libraryVisible
            || $this->historyVisible
        ) {
            return;
        }
        try {
            $url = WebKitPreview::destination($target);
        } catch (\InvalidArgumentException) {
            return;
        }
        if (!($this->linkOffer['download'] ?? false)) {
            $this->linkOffer = null;
        }
        if ($action === 'download' || $action === 'pdf') {
            if (
                $this->isPrivate()
                || ($tab['secureContent'] ?? false) !== true
                || isset($this->pendingExports[$id])
                || FaviconCache::origin($url) !== FaviconCache::origin($tab['url'])
            ) {
                return;
            }
            $this->linkOffer = null;
            $this->pendingExports[$id] = [
                'host' => strtolower(parse_url($url, PHP_URL_HOST)),
                'started' => (int) (microtime(true) * 1000),
                'profile' => self::downloadProfile($tab['profileId']),
            ];
            try {
                if ($action === 'pdf') {
                    $view->page()->downloadCurrentPDF($url);
                } else {
                    $view->page()->downloadURL($url);
                }
            } catch (\Throwable) {
                unset($this->pendingExports[$id]);
                $this->report('The operation couldn’t be completed.');
            }
        } elseif ($action === 'copy') {
            $this->copiedURL($url);
        } elseif ($action === 'open' && !$newWindow) {
            $this->loadInSelectedTab($url);
        } elseif (($action === 'new' || $action === 'background') && $this->canOpenTab()) {
            $this->openTab($url, background: $action === 'background');
        }
    }

    /** Null keeps the desktop presentation. A pending iPad address never gets a lock. */
    public function webKitSecuritySymbol(): ?string
    {
        $tab = $this->tabs->active();
        if ($this->preview === null || !$tab || $this->historyVisible || $this->tabs->displayAddress() === '') {
            return null;
        }
        if (!$tab['showWeb'] || $tab['pendingUrl'] !== null || $tab['loading'] || $tab['loadError'] !== null) {
            return 'globe';
        }
        return match ($tab['secureContent'] ?? null) {
            true => 'lock.fill',
            false => 'lock.open.fill',
            default => 'globe',
        };
    }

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
        $weak = new BrowserPageOwner($this->siblings, $id, $this->preview ? \WeakReference::create($view) : null);
        if ($this->preview?->browsing()) {
            $this->padOwners ??= new \WeakMap();
            $this->padOwners[$view] = $weak;
            $modes = $this->webKitContentModes[$this->tabs->items[$id]['profileId'] ?? ''] ?? [];
            if ($modes !== []) {
                $view->page()->setWebsiteContentModes($modes);
            }
            $view->page()->on('faviconChanged', static function (string $url, string $png) use ($weak, $id): void {
                $weak->get()?->faviconChanged($id, $url, $png);
            });
            $view->page()->on('securityChanged', static function (string $url, bool $secure) use ($weak, $id): void {
                $s = $weak->get();
                if ($s !== null && ($s->tabs->items[$id]['url'] ?? null) === $url) {
                    $s->tabs->update($id, ['secureContent' => $secure]);
                    if (!$secure && ($s->webKitMedia['tab'] ?? null) === $id) {
                        $s->webKitMediaVisible = false;
                        $s->webKitMedia = [];
                    }
                }
            });
            $view->page()->on('addressChanged', static function (string $url) use ($weak, $id): void {
                $weak->get()?->addressChanged($id, $url);
            });
            $view->page()->on('captureStateChanged', static function (
                \MyPHP\CaptureKind $kind,
                \MyPHP\CaptureState $capture,
            ) use ($weak, $id): void {
                $s = $weak->get();
                if ($s === null || $s->closed || !isset($s->views[$id])) {
                    return;
                }
                if ($capture === \MyPHP\CaptureState::None) {
                    unset($s->webKitCapture[$id][$kind->value]);
                    if (empty($s->webKitCapture[$id])) {
                        unset($s->webKitCapture[$id]);
                    }
                } else {
                    $s->webKitCapture[$id][$kind->value] = true;
                    if ($s->tabs->selection !== $id || !$s->canStartPrivateBrowsing()) {
                        $s->stopWebKitCapture($id);
                    }
                }
            });
            $view->page()->on('downloadLink', static function (string $url) use ($weak, $id): void {
                $weak->get()?->blockedLink($id, $url, false, true);
            });
            $view->page()->on('downloadProgress', static function (DownloadProgress $snapshot) use ($weak, $id): void {
                $s = $weak->get();
                if (!isset($s->pendingExports[$id]) || $s->closed || $s->isPrivate()) {
                    return;
                }
                if ($snapshot->status->active()) {
                    $s->webKitTransfers[$id] = $snapshot;
                } else {
                    unset($s->webKitTransfers[$id]);
                }
            });
            $view->page()->on('downloadExported', static function (
                string $result,
                ?string $name = null,
                int $size = 0,
            ) use ($weak, $id): void {
                $s = $weak->get();
                $export = $s?->pendingExports[$id] ?? null;
                if (!$export || $s->closed || $s->isPrivate()) {
                    return;
                }
                unset($s->pendingExports[$id], $s->webKitTransfers[$id]);
                if ($result === 'saved' && $name !== null && $size > 0) {
                    try {
                        $s->profiles->downloadHistory()->record(
                            $name,
                            '',
                            $size,
                            'completed',
                            false,
                            'https://' . $export['host'],
                            $export['started'],
                            $export['profile'],
                        );
                    } catch (\Throwable) {
                        $s->report('The operation couldn’t be completed.');
                    }
                }
                if ($s->tabs->selection !== $id || $s->privateWorkspace !== null) {
                    return;
                }
                $s->showToast(
                    'arrow.down.circle',
                    match ($result) {
                        'saved' => String(localized: 'Done'),
                        'cancel' => String(localized: 'Canceled'),
                        'deferred' => String(localized: 'Resume later'),
                        default => String(localized: 'The operation couldn’t be completed.'),
                    },
                    tabId: $id,
                );
            });
            $view->page()->on('linkAction', static function (string $url, string $action) use ($weak, $id): void {
                $weak->get()?->performLinkAction($id, $url, $action);
            });
            $view->page()->on('blockedLink', static function (string $url, bool $new) use ($weak, $id): void {
                $weak->get()?->blockedLink($id, $url, $new);
            });
        }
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
