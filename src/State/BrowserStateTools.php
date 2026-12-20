<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\Clipboard;
use MyPHP\Dialog;
use MyPHP\FileFilter;
use MyPHP\OpenDialogOptions;
use MyPHP\PathName;
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\SaveDialogOptions;
use MyPHP\TitleEvent;
use MyPHP\WebEngine;
use MyPHP\WebView;
use MyPHP\WebViewOptions;
use Throwable;
use WeakReference;

/** Custom Shortcuts, PiP, Link Preview, Page Capture, Organize Preview+Undo, Translate & Privacy Cleanup methods for BrowserState. */
trait BrowserStateTools
{
    // --- M3.13: Custom Keyboard Shortcuts, PiP, Link Preview & Screenshot Capture ---
    public function shortcutFor(string $actionId): string
    {
        return $this->profiles->shortcutFor($actionId);
    }

    /** The profiles besides the default, which a new Space may use (the create menu's New Space). @return list<object> */
    public function namedProfiles(): array
    {
        return array_values($this->profiles->items);
    }

    public function startEditShortcut(string $actionId): void
    {
        if (!isset(BrowserShortcuts::ACTIONS[$actionId])) {
            return;
        }
        $this->shortcutEditId = $actionId;
        $this->shortcutDraft = $this->profiles->shortcutFor($actionId);
        $this->shortcutError = '';
    }

    public function saveShortcutDraft(): bool
    {
        if ($this->isPrivate() || $this->closed || $this->shortcutEditId === '') {
            return false;
        }
        $err = $this->profiles->setShortcut($this->shortcutEditId, $this->shortcutDraft);
        if ($err !== null) {
            $this->shortcutError = $err;
            return false;
        }
        $this->shortcutEditId = '';
        $this->shortcutDraft = '';
        $this->shortcutError = '';
        if ($this->onShortcutsChanged !== null) {
            ($this->onShortcutsChanged)();
        }
        $this->showToast('keyboard', String(localized: 'Shortcut updated'));
        return true;
    }

    public function resetAllShortcuts(): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        $this->profiles->resetShortcuts();
        $this->shortcutEditId = '';
        $this->shortcutDraft = '';
        $this->shortcutError = '';
        if ($this->onShortcutsChanged !== null) {
            ($this->onShortcutsChanged)();
        }
        $this->showToast('keyboard', String(localized: 'Shortcuts reset to defaults'));
    }

    /** ⇧⌘V: the tab's video into Chromium's picture in picture window, or back (Nook's PiPManager.requestPiP). The user's
     * own, so coming back to the tab leaves it there. */
    public function togglePiP(?string $tabId = null): void
    {
        $id = $tabId ?? $this->tabs->selection;
        $view = $id === '' ? null : $this->views[$id] ?? null;
        if ($view === null || $view->isDestroyed()) {
            return;
        }
        unset($this->automaticPiP[$id]);
        $view->page()->togglePictureInPicture();
    }

    public function showLinkPreview(string $url, ?string $title = null, ?string $summary = null): void
    {
        if ($this->closed) {
            return;
        }
        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return;
        }
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? $url));
        if ($title !== null || $summary !== null) {
            $this->linkPreview = [
                'url' => $url,
                'host' => $host,
                'title' => $title ?? $host,
                'summary' => $summary ?? '',
                'loading' => false,
            ];
            return;
        }
        $this->linkPreview = [
            'url' => $url,
            'host' => $host,
            'title' => $host,
            'summary' => String(localized: 'Loading preview…'),
            'loading' => true,
        ];
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $url): void {
            $meta = BrowserLinkPreview::fetch($url);
            $s = $weak->get();
            if ($s !== null && !$s->closed && ($s->linkPreview['url'] ?? null) === $url) {
                $s->linkPreview = [...$meta, 'loading' => false];
            }
        });
    }

    public function dismissLinkPreview(): void
    {
        $this->linkPreview = null;
    }

    public function openLinkPreviewInPeek(): void
    {
        if ($this->linkPreview === null) {
            return;
        }
        $url = $this->linkPreview['url'];
        $title = $this->linkPreview['title'];
        $this->dismissLinkPreview();
        $this->openPeek($url, $title);
    }

    public function openLinkPreviewInTab(): void
    {
        if ($this->linkPreview === null) {
            return;
        }
        $url = $this->linkPreview['url'];
        $this->dismissLinkPreview();
        $this->openTab($url, true);
    }

    /** Captures the active page's rendered viewport to a PNG file (ref: Nook Portrait Capture). */
    public function captureCurrentPage(?string $destPath = null): ?string
    {
        $view = $this->activeView();
        if ($view === null || $view->isDestroyed()) {
            return null;
        }
        $path = $destPath;
        if ($path === null) {
            $name = 'AGC-Capture-' . date('Ymd-His') . '.png';
            $path = Dialog::save(new SaveDialogOptions(
                parent: $this->window,
                title: String(localized: 'Save Page Screenshot'),
                defaultName: $name,
                filters: [new FileFilter(String(localized: 'PNG Image'), ['png'])],
            ));
            if ($path === null || $path === '') {
                return null;
            }
        }
        try {
            $ok = method_exists($view->page(), 'captureToFile') && $view->page()->captureToFile($path);
            if ($ok) {
                $this->showToast('camera.viewfinder', String(localized: 'Screenshot saved'));
                return $path;
            }
            $this->report('Could not capture page screenshot.');
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
        return null;
    }

    /** Builds a dry-run preview of Organize Tabs without mutating state (for confirmation UI).
     * @return ?array{duplicates:list<array{id:string,title:string,url:string}>,groups:list<array{domain:string,name:string,tabs:list<array{id:string,title:string}>}>} */
    public function previewOrganizeTabs(): ?array
    {
        if ($this->closed) {
            return null;
        }
        $spaceId = $this->spaces->selection;
        $ordinary = array_values(array_filter(
            $this->tabs->items,
            static fn(array $r) => $r['spaceId'] === $spaceId && $r['savedId'] === null,
        ));
        if (count($ordinary) < 2) {
            $this->organizePreview = null;
            return null;
        }
        $activeId = $this->tabs->selection;
        usort(
            $ordinary,
            static fn(array $a, array $b) => ($b['id'] === $activeId ? 1 : 0) <=> ($a['id'] === $activeId ? 1 : 0),
        );
        $seen = [];
        $dups = [];
        $survivors = [];
        foreach ($ordinary as $row) {
            $url = rtrim(strtolower((string) ($row['pendingUrl'] ?? $row['url'])), '/');
            if ($url !== '' && $url !== 'about:blank' && isset($seen[$url])) {
                $dups[] = [
                    'id' => $row['id'],
                    'title' => $this->tabLabel($row),
                    'url' => $row['pendingUrl'] ?? $row['url'],
                ];
                continue;
            }
            if ($url !== '' && $url !== 'about:blank') {
                $seen[$url] = true;
            }
            $survivors[] = $row;
        }
        $groups = [];
        if (!$this->isPrivate()) {
            $byDomain = [];
            foreach ($survivors as $row) {
                $dom = BrowserRouting::normalizeDomain((string) ($row['pendingUrl'] ?? $row['url']));
                if ($dom !== '') {
                    $byDomain[$dom][] = $row;
                }
            }
            foreach ($byDomain as $dom => $rows) {
                if (count($rows) < 2) {
                    continue;
                }
                $groups[] = [
                    'domain' => $dom,
                    'name' => ucfirst(explode('.', $dom)[0]),
                    'tabs' => array_map(fn(array $r) => ['id' => $r['id'], 'title' => $this->tabLabel($r)], $rows),
                ];
            }
        }
        if ($dups === [] && $groups === []) {
            $this->organizePreview = null;
            $this->showToast('sparkles', String(localized: 'Tabs are already tidy'));
            return null;
        }
        return $this->organizePreview = ['duplicates' => $dups, 'groups' => $groups];
    }

    public function cancelOrganizePreview(): void
    {
        $this->organizePreview = null;
    }

    /** @return array{deduped:int,grouped:int,folders:int} */
    public function applyOrganizePreview(): array
    {
        $this->organizePreview = null;
        return $this->organizeCurrentSpaceTabs();
    }

    /** Smart offline Tab Organizer: deduplicates identical URLs and groups 2+ same-domain ordinary tabs into folders, recording Undo state.
     * @return array{deduped:int,grouped:int,folders:int} */
    public function organizeCurrentSpaceTabs(): array
    {
        $res = ['deduped' => 0, 'grouped' => 0, 'folders' => 0];
        if ($this->closed) {
            return $res;
        }
        $spaceId = $this->spaces->selection;
        $ordinary = array_values(array_filter(
            $this->tabs->items,
            static fn(array $r) => $r['spaceId'] === $spaceId && $r['savedId'] === null,
        ));
        if (count($ordinary) < 2) {
            $this->showToast('sparkles', String(localized: 'Tabs are already tidy'));
            return $res;
        }
        $undo = ['spaceId' => $spaceId, 'closedUrls' => [], 'createdFolders' => [], 'pinnedSavedIds' => []];
        // 1. Deduplicate identical normalized URLs (prefer keeping active tab).
        $seen = [];
        $activeId = $this->tabs->selection;
        usort(
            $ordinary,
            static fn(array $a, array $b) => ($b['id'] === $activeId ? 1 : 0) <=> ($a['id'] === $activeId ? 1 : 0),
        );
        $survivors = [];
        foreach ($ordinary as $row) {
            $url = rtrim(strtolower((string) ($row['pendingUrl'] ?? $row['url'])), '/');
            if ($url !== '' && $url !== 'about:blank' && isset($seen[$url])) {
                $undo['closedUrls'][] = ['url' => $row['pendingUrl'] ?? $row['url'], 'title' => $row['title']];
                $this->closeTab($row['id']);
                ++$res['deduped'];
                continue;
            }
            if ($url !== '' && $url !== 'about:blank') {
                $seen[$url] = true;
            }
            $survivors[] = $row;
        }
        // 2. Group 2+ same-domain tabs into a Space folder (regular windows only).
        if (!$this->isPrivate()) {
            $byDomain = [];
            foreach ($survivors as $row) {
                $dom = BrowserRouting::normalizeDomain((string) ($row['pendingUrl'] ?? $row['url']));
                if ($dom !== '') {
                    $byDomain[$dom][] = $row;
                }
            }
            foreach ($byDomain as $dom => $rows) {
                if (count($rows) < 2) {
                    continue;
                }
                $label = ucfirst(explode('.', $dom)[0]);
                $folderId = null;
                foreach ($this->saved->foldersInSpace($spaceId) as $f) {
                    if (strcasecmp($f['row']->title, $label) === 0) {
                        $folderId = $f['row']->savedId;
                        break;
                    }
                }
                if ($folderId === null) {
                    $folderId = $this->createFolder(null, true, $label);
                    if ($folderId !== null) {
                        ++$res['folders'];
                        $undo['createdFolders'][] = $folderId;
                    }
                }
                if ($folderId === null) {
                    continue;
                }
                foreach ($rows as $r) {
                    if (isset($this->tabs->items[$r['id']]) && $this->tabs->items[$r['id']]['url'] !== 'about:blank') {
                        $this->pinTab($r['id'], BrowserSavedItems::PINNED, $folderId);
                        if (($sid = $this->tabs->items[$r['id']]['savedId'] ?? null) !== null) {
                            $undo['pinnedSavedIds'][] = $sid;
                        }
                        ++$res['grouped'];
                    }
                }
            }
        }
        if ($res['deduped'] > 0 || $res['grouped'] > 0) {
            $this->lastOrganizeUndo = $undo;
        }
        $parts = [];
        if ($res['deduped'] > 0) {
            $parts[] = "removed {$res['deduped']} duplicate" . ($res['deduped'] === 1 ? '' : 's');
        }
        if ($res['grouped'] > 0) {
            $parts[] = "grouped {$res['grouped']} tabs";
        }
        $this->showToast('sparkles', $parts === [] ? 'Tabs are already tidy' : 'Organized: ' . implode(', ', $parts));
        return $res;
    }

    /** Reverts the last Organize Tabs action (unpins grouped tabs, removes created folders, reopens deduplicated tabs). */
    public function undoLastOrganize(): bool
    {
        if ($this->closed || $this->lastOrganizeUndo === null) {
            return false;
        }
        $u = $this->lastOrganizeUndo;
        $this->lastOrganizeUndo = null;
        foreach ($u['pinnedSavedIds'] as $sid) {
            if (isset($this->saved->items[$sid])) {
                $this->removeSaved($sid);
            }
        }
        foreach ($u['createdFolders'] as $fid) {
            if (isset($this->saved->items[$fid])) {
                $this->removeSaved($fid);
            }
        }
        foreach ($u['closedUrls'] as $item) {
            $id = $this->tabs->add(
                $item['url'],
                false,
                $this->activeProfile(),
                $u['spaceId'],
                null,
                null,
                true,
                $item['title'],
            );
            if ($item['title'] !== '') {
                $this->tabs->titleChanged($id, $item['title']);
            }
        }
        $this->persistSession();
        $this->showToast('arrow.uturn.backward', String(localized: 'Undid tab organization'));
        return true;
    }

    /** Translates current http(s) page or restores the original URL when already translated. */
    public function toggleTranslatePage(?string $targetLang = 'zh-CN'): void
    {
        if ($this->closed || ($tab = $this->tabs->active()) === null) {
            return;
        }
        $id = $tab['id'];
        if (isset($this->translatedOriginals[$id])) {
            $orig = $this->translatedOriginals[$id];
            unset($this->translatedOriginals[$id]);
            if ($this->window !== null && !$this->window->isDestroyed()) {
                try {
                    $this->navigateTab($id, $orig);
                } catch (Throwable $e) {
                    $this->report($e->getMessage());
                }
            } else {
                $this->tabs->commit($id, $orig);
            }
            $this->showToast('translate', String(localized: 'Showing original page'));
            return;
        }
        $url = $this->tabs->displayAddress();
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return;
        }
        $this->translatedOriginals[$id] = $url;
        $translated =
            'https://translate.google.com/translate?sl=auto&tl='
            . rawurlencode($targetLang ?? 'zh-CN')
            . '&u='
            . rawurlencode($url);
        if ($this->window !== null && !$this->window->isDestroyed()) {
            try {
                $this->navigateTab($id, $translated);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        } else {
            $this->tabs->commit($id, $translated);
        }
        $this->showToast('translate', String(localized: 'Translating page…'));
    }

    public function isCurrentTabTranslated(): bool
    {
        return isset($this->translatedOriginals[$this->tabs->selection]);
    }

    /** Pauses ad blocker for current host and reloads immediately (Chromium equivalent of Nook's reload without protection). */
    public function reloadWithoutAdBlocker(): void
    {
        $host = $this->currentHost();
        if ($host === '') {
            return;
        }
        if (!$this->isPrivate()) {
            $this->setHostBlockingAds($host, false);
        }
        if ($this->tabs->selection !== '') {
            $this->applyCosmeticBlockerToTab($this->tabs->selection);
        }
        $this->reloadIgnoringCache();
    }

    /** Fine-grained Cookie clearing without restarting the browser (per-site or whole active Profile context). */
    public function clearCookies(bool $currentSiteOnly = true): bool
    {
        $view = $this->activeView();
        $target = '';
        if ($currentSiteOnly) {
            $origin = FaviconCache::origin($this->tabs->displayAddress());
            if ($origin === null) {
                return false;
            }
            $target = $origin;
        }
        $ok = true;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'clearCookies')) {
            $ok = $view->page()->clearCookies($target);
        }
        $this->showToast(
            'trash',
            $currentSiteOnly
                ? (
                    $this->currentHost() !== ''
                        ? String(localized: 'Cleared cookies for {host}', host: $this->currentHost())
                        : String(localized: 'Cleared cookies for site')
                )
                : String(localized: 'Cleared all cookies in profile'),
        );
        return $ok;
    }

    public function clearFaviconCache(): void
    {
        $this->favicons->clear();
        foreach ($this->tabs->items as $id => $_) {
            $this->tabs->update($id, ['favicon' => null, 'faviconOrigin' => null]);
        }
        $this->showToast('globe', String(localized: 'Favicon cache cleared'));
    }

    public function openCookieInspector(): void
    {
        if ($this->closed || $this->currentHost() === '') {
            return;
        }
        $this->closeSiteSettings();
        $this->deleteCookieNameDraft = '';
        $this->inspectedCookies = [];
        $this->cookieInspectorVisible = true;
        $this->refreshSiteCookies();
    }

    public function refreshSiteCookies(): void
    {
        $view = $this->activeView();
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if (
            $view === null
            || $view->isDestroyed()
            || $origin === null
            || !method_exists($view->page(), 'fetchCookies')
        ) {
            return;
        }
        $view->page()->fetchCookies($origin);
        $weak = WeakReference::create($this);
        App::after(0.15, static function () use ($weak, $view): void {
            $s = $weak->get();
            if (
                $s !== null
                && !$s->closed
                && $s->cookieInspectorVisible
                && !$view->isDestroyed()
                && method_exists($view->page(), 'cookiesSnapshot')
            ) {
                $s->inspectedCookies = $view->page()->cookiesSnapshot();
            }
        });
    }

    public function closeCookieInspector(): void
    {
        $this->cookieInspectorVisible = false;
        $this->inspectedCookies = [];
    }

    public function deleteNamedSiteCookie(string $name): bool
    {
        $name = trim($name);
        $origin = FaviconCache::origin($this->tabs->displayAddress());
        if ($name === '' || $origin === null) {
            return false;
        }
        $view = $this->activeView();
        $ok = true;
        if ($view !== null && !$view->isDestroyed() && method_exists($view->page(), 'deleteCookie')) {
            $ok = $view->page()->deleteCookie($origin, $name);
        }
        $this->inspectedCookies = array_values(array_filter(
            $this->inspectedCookies,
            static fn(array $c) => ($c['name'] ?? '') !== $name,
        ));
        $this->deleteCookieNameDraft = '';
        $this->showToast('trash', String(localized: 'Deleted cookie "{name}"', name: $name));
        return $ok;
    }

    public function openPrivacyCleanup(): void
    {
        if ($this->closed) {
            return;
        }
        $this->dismissAddress();
        $this->privacyCleanupVisible = true;
    }

    public function cleanupSinceTimestamp(?int $now = null): int
    {
        $ts = $now ?? time();
        return match ($this->cleanupRange) {
            '1h' => $ts - 3600,
            '24h' => $ts - 86400,
            '7d' => $ts - (7 * 86400),
            default => 0,
        };
    }

    public function runPrivacyCleanup(?int $now = null): array
    {
        $since = $this->cleanupSinceTimestamp($now);
        $done = [];
        if ($this->cleanupHistory && !$this->isPrivate()) {
            $this->history->clearProfile($this->activeProfile(), $since);
            $done[] = 'history';
        }
        if ($this->cleanupArchive && !$this->isPrivate()) {
            $this->archive->clearProfile($this->activeProfile(), $since);
            $done[] = 'archive';
        }
        if ($this->cleanupDownloads && !$this->isPrivate()) {
            $this->downloadHistory->clear($since);
            $done[] = 'downloads';
        }
        if ($this->cleanupFavicons) {
            $this->clearFaviconCache();
            $done[] = 'favicons';
        }
        if ($this->cleanupCookies) {
            $this->clearCookies(false);
            $done[] = 'cookies';
        }
        $this->privacyCleanupVisible = false;
        if ($done !== []) {
            $this->showToast('checkmark.shield', String(localized: 'Privacy cleanup complete'), implode(', ', $done));
        }
        return $done;
    }

    public function makeDefaultBrowser(): bool
    {
        $ok =
            method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'setAsDefaultBrowser')
            && \MyPHP\Plugins\Chromium\Runtime::setAsDefaultBrowser();
        $this->showToast(
            'safari',
            $ok
                ? String(localized: 'Requested macOS default browser change')
                : String(localized: 'Open macOS System Settings > Desktop & Dock to set Default Browser'),
        );
        return $ok;
    }
}
