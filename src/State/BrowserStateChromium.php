<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{
    App,
    AuthRequest,
    AuthResponse,
    DownloadEvent,
    DownloadProgress,
    FileSelectionRequest,
    Logger,
    PageOptions,
    PasswordPromptDecision,
    PasswordPromptRequest,
    PermissionDecision,
    PermissionRequest,
    Point,
    Power,
    Screen,
    WebEngine,
    WebView,
    WebViewOptions,
    WindowOpenRequest,
    WindowOptions
};
use MyPHP\Plugins\Chromium\Profile;
use Throwable;

/** CEF creation, callbacks, profile preparation and history restoration. */
trait BrowserStateChromium
{
    private function createChromiumView(string $id): WebView
    {
        $window = $this->window ?? throw new \LogicException('Browser window is not ready');
        // CEF creates its own blank page. Attach listeners before requesting
        // the first real URL; there is no extra about:blank navigation.
        $view = $window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true, pictureInPicture: true),
            engine: WebEngine::Chromium,
            chromiumProfile: $this->tabs->items[$id]['profileId'],
            chromiumPrivate: $this->private,
        ));
        $this->views[$id] = $view;
        $this->touchTab($id);
        $weak = $this->observePage($view, $id);
        $view->page()->on('addressChanged', static function (string $url) use ($weak, $id): void {
            $weak->get()?->addressChanged($id, $url);
        });
        $view->page()->on('faviconChanged', static function (string $url, string $png) use ($weak, $id): void {
            $weak->get()?->faviconChanged($id, $url, $png);
        });
        $view->page()->on('newTabRequested', static function (
            string $url,
            bool $background,
            bool $plainClick = false,
        ) use ($weak, $id): void {
            $origin = null;
            $state = $weak->get();
            if ($plainClick && !$background && $state?->window !== null && !$state->window->isDestroyed()) {
                $pointer = Screen::cursorScreenPoint();
                $bounds = $state->window->contentBounds();
                $right = $bounds->x + $bounds->width - $pointer->x;
                $top = $pointer->y - $bounds->y;
                if ($right >= 0 && $right <= $bounds->width && $top >= 0 && $top <= $bounds->height) {
                    // The desktop detail is trailing-aligned even when its sidebar is hidden.
                    $origin = new Point($right, $top);
                }
            }
            App::later(static fn() => $weak->get()?->newTabRequested($id, $url, $background, $plainClick, $origin));
        });
        $view->page()->setWindowOpenHandler(
            static fn(WindowOpenRequest $r): ?WindowOptions => $weak->get()?->windowOpenRequested($id, $r),
        );
        if (in_array('statusMessage', \MyPHP\Page::EVENTS, true)) {
            $view->page()->on('statusMessage', static function (string $url) use ($weak, $id): void {
                $s = $weak->get();
                if ($s !== null && !$s->closed && $s->tabs->selection === $id) {
                    $s->hoverStatusUrl = $url;
                }
            });
        }
        // Whether the tab plays sound, as Nook's hasPlayingAudio: the speaker in its row, the media controls and automatic picture in picture.
        $view->page()->on('audibleChanged', static function (bool $audible) use ($weak, $id): void {
            $weak->get()?->setTabAudible($id, $audible);
        });
        $view->page()->on('pictureInPictureChanged', static function (bool $active, bool $playing) use (
            $weak,
            $id,
        ): void {
            App::later(static fn() => $weak->get()?->pictureInPictureChanged($id, $active, $playing));
        });
        if (!self::$watchingWake) {
            self::$watchingWake = true;
            Power::onResume(static function (): void {
                self::$wokeAt = hrtime(true) / 1e9;
            });
        }
        $view->page()->setPermissionHandler(
            static fn(PermissionRequest $request) => (
                $weak->get()?->permissionRequested($id, $request) ?? PermissionDecision::Dismiss
            ),
        );
        $view->page()->setAuthHandler(
            static fn(AuthRequest $request) => $weak->get()?->authRequested($id, $request) ?? new AuthResponse(),
        );
        $view->page()->setFileSelectionHandler(
            static fn(FileSelectionRequest $request) => $weak->get()?->fileSelectionRequested($id, $request) ?? [],
        );
        $view->page()->setPasswordPromptHandler(
            static function (PasswordPromptRequest $request, \Closure $decide) use ($weak, $id): void {
                $state = $weak->get();
                if ($state === null) {
                    $decide(PasswordPromptDecision::dismiss());
                    return;
                }
                $state->handlePasswordPrompt($id, $request, $decide);
            },
        );
        $view->page()->setManagePasswordsHandler(
            static function (string $url) use ($weak, $id): void {
                $weak->get()?->handleManagePasswordsRequest($id, $url);
            },
        );
        $view->page()->on('willDownload', static function (DownloadEvent $e) use ($weak, $id): void {
            $state = $weak->get();
            if ($state === null) {
                $e->preventDefault();
                return;
            }
            $state->chooseDownload($id, $e);
        });
        $view->page()->on('downloadProgress', static function (DownloadProgress $e) use ($weak, $id): void {
            $weak->get()?->downloadProgressed($id, $e);
        });
        Logger::debug("Browser $id Chromium page created on first navigation", 'browser');
        $this->syncTopColor(); // a pane of the split, loaded now
        return $view;
    }

    private function navigateChromiumTab(string $id, string $url): ?WebView
    {
        if (!isset($this->tabs->items[$id])) {
            return null;
        }
        unset($this->autoReloads[$id]);
        if ($url !== 'about:blank') {
            $url = BrowserContentBlocker::sanitizeUrl($url, $this->stripTrackingParams);
            if (BrowserContentBlocker::shouldBlockNavigation(
                $url,
                $this->adBlockerEnabled(),
                $this->adBlockerAllowlist(),
                array_keys($this->sessionBlockedBypass),
            )) {
                $this->tabs->update($id, ['blockedUrl' => $url, 'loading' => false]);
                return null;
            }
        }
        if ($url !== 'about:blank' && $this->window === null) {
            throw new \LogicException('Browser window is not ready');
        }
        $token = $this->navigationRequests[$id] = ($this->navigationRequests[$id] ?? 0) + 1;
        $view = $this->views[$id] ?? null;
        if ($url === 'about:blank' && $this->find->visible && $this->find->tab === $id) {
            $this->closeFind(false);
        }
        if ($view === null && $url === 'about:blank') {
            $this->tabs->cancelNavigation($id);
            $this->syncFavicon($id);
            return null;
        }
        // Record the destination/title before entering any native creation or
        // load call. A URL-only new tab must never render a New Tab caption.
        $before = $this->tabs->items[$id];
        $this->tabs->beginNavigation($id, $url);
        $this->syncFavicon($id);
        try {
            if ($view === null && $before['profileId'] !== null) {
                Profile::prepare($before['profileId']);
            }
            if (!$this->isPrivate() && $url !== 'about:blank') {
                $this->bundledBlocker?->beforeNavigation($before['profileId']);
            }
            if (
                $this->closed
                || $this->window === null
                || $this->window->isDestroyed()
                || !isset($this->tabs->items[$id])
                || ($this->navigationRequests[$id] ?? null) !== $token
            ) {
                return null;
            }
            $view ??= $this->createChromiumView($id);
            $restore = $this->pendingHistory[$id] ?? null;
            unset($this->pendingHistory[$id]);
            // A restored tab's back list goes back into Chromium's history before its page loads (Page::restoreNavigationHistory).
            if (
                $restore !== null
                && $restore['index'] > 0
                && $view->engine() === \MyPHP\WebEngine::Chromium
                && $url === BrowserContentBlocker::sanitizeUrl(
                    $restore['entries'][$restore['index']]['url'],
                    $this->stripTrackingParams,
                )
            ) {
                $restore['entries'][$restore['index']]['url'] = $url;
                $view->page()->restoreNavigationHistory($restore['entries'], $restore['index']);
                Logger::debug("Browser $id back list restored: {$restore['index']} entries before the page", 'browser');
            } else {
                if ($restore !== null) {
                    Logger::debug(
                        "Browser $id back list not restored: "
                        . (
                            $restore['index'] === 0
                                ? 'none before the page'
                                : (
                                    $view->engine() !== \MyPHP\WebEngine::Chromium
                                        ? 'not Chromium'
                                        : 'the page is another'
                                )
                        ),
                        'browser',
                    );
                }
                $view->page()->loadURL($url);
            }
        } catch (Throwable $e) {
            if (($this->navigationRequests[$id] ?? null) !== $token || !isset($this->tabs->items[$id])) {
                return null;
            }
            $this->tabs->update($id, $before);
            throw $e;
        }
        Logger::debug(
            "Browser $id navigation requested; WebView "
            . ($url === 'about:blank' ? 'placeholder requested' : 'surface requested for loading'),
            'browser',
        );
        return $view;
    }
}
