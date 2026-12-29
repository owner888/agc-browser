<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{
    App,
    AuthRequest,
    AuthResponse,
    Clipboard,
    CrashReporter,
    Dialog,
    DownloadEvent,
    DownloadProgress,
    DownloadStatus,
    FileFilter,
    FileSelectionRequest,
    Logger,
    MenuItem,
    MessageOptions,
    OpenDialogOptions,
    PathName,
    PermissionDecision,
    PermissionRequest,
    SaveDialogOptions,
    Shell,
    Window
};
use MyPHP\UI\Image;
use Throwable;
use WeakReference;

/** Favorites, Pinned Destinations, Nested Folders & Pointer Drag-and-Drop methods for BrowserState. */
trait BrowserStateDragDrop
{
    public const SIDEBAR_ROW_HEIGHT = 36.0;
    private const ROW_PITCH = self::SIDEBAR_ROW_HEIGHT + 2.0;

    private float $favoriteOffset = 0.0;

    public const FAVORITE_TILE = 48.0;
    public const FAVORITE_GAP = 8.0;
    public const FAVORITE_PITCH = self::FAVORITE_TILE + self::FAVORITE_GAP;

    /** @return array{int, float} Column count and horizontal pitch for the visible grid or insertion preview. */
    public static function favoriteGridMetrics(int $count, float $width): array
    {
        $available = max(1.0, $width) + self::FAVORITE_GAP;
        $columns = max(1, min(4, $count, (int) floor($available / self::FAVORITE_PITCH)));
        return [$columns, $available / $columns];
    }

    /** @return list<string> Space IDs belonging to the active profile (shared Favorites scope). */
    public function profileSpaceIds(): array
    {
        if ($this->isPrivate()) {
            return [];
        }
        $profile = $this->activeProfile();
        $ids = [];
        foreach ($this->spaces->items as $sp) {
            if ($sp->profileId === $profile) {
                $ids[] = $sp->spaceId;
            }
        }
        return $ids;
    }

    /** @return list<BrowserSavedRecord> Favorites shared across all spaces of the active profile. */
    public function profileFavorites(): array
    {
        return $this->isPrivate() ? [] : $this->saved->favoritesInSpaces($this->profileSpaceIds());
    }

    private function isAccessibleSaved(BrowserSavedRecord $row): bool
    {
        if ($row->spaceId === $this->spaces->selection) {
            return true;
        }
        return $row->kind === BrowserSavedItems::FAVORITE && in_array($row->spaceId, $this->profileSpaceIds(), true);
    }

    private function resequenceFavorites(string $movingId, string|bool|null $afterId): void
    {
        $favs = $this->profileFavorites();
        $others = array_values(array_filter($favs, static fn(BrowserSavedRecord $r) => $r->savedId !== $movingId));
        if (!isset($this->saved->items[$movingId])) {
            return;
        }
        $target = $this->saved->items[$movingId];
        if ($afterId === true) {
            $others[] = $target;
        } elseif ($afterId === null) {
            array_unshift($others, $target);
        } else {
            $idx = array_find_key($others, static fn(BrowserSavedRecord $r) => $r->savedId === $afterId);
            if ($idx === null) {
                $others[] = $target;
            } else {
                array_splice($others, $idx + 1, 0, [$target]);
            }
        }
        $pos = [];
        foreach ($others as $i => $r) {
            $pos[$r->savedId] = $i;
        }
        $this->saved->setPositions($pos);
    }

    public function savedIcon(string $id): ?Image
    {
        return $this->savedImages[$id] ?? null;
    }

    public function savedTab(string $id): ?string
    {
        foreach ($this->tabs->items as $tab) {
            if ($tab['savedId'] === $id) {
                return $tab['id'];
            }
        }
        return null;
    }

    /** The tab of saved item $id, opened in the background (at the page it last showed) when it has none yet. */
    private function savedTabOpened(string $id): ?string
    {
        if (($live = $this->savedTab($id)) !== null) {
            return $live;
        }
        $row = $this->saved->items[$id] ?? null;
        if ($row === null || BrowserSavedItems::isFolder($row->kind) || !$this->isAccessibleSaved($row)) {
            return null;
        }
        if ($this->preview !== null) {
            return $this->openWebKitSaved($row, true);
        }
        $h = self::sessionHistory($row->history);
        $this->addTab(
            $h === null ? $row->url : $h['entries'][$h['index']]['url'],
            true,
            $this->spaces->selection,
            $id,
            $h,
        );
        return $this->savedTab($id);
    }

    /** A new open tab copying Favorite $id's: at the page its tab shows, with its back list (or the Favorite's own when it has no tab). */
    private function favoriteCopy(string $id): ?string
    {
        $row = $this->saved->items[$id] ?? null;
        if ($row === null || !$this->isAccessibleSaved($row)) {
            return null;
        }
        if ($this->preview !== null) {
            return $this->openWebKitSaved($row, true, copy: true);
        }
        $live = $this->savedTab($id);
        $h = self::sessionHistory($live !== null ? $this->tabHistory[$live] ?? '' : $row->history);
        $url = $h !== null
            ? $h['entries'][$h['index']]['url']
            : ($live !== null ? $this->tabs->items[$live]['url'] : $row->url);
        return $this->addTab($url, true, $this->spaces->selection, null, $h);
    }

    public function savedLoaded(string $id): bool
    {
        $live = $this->savedTab($id);
        return $live !== null && (isset($this->views[$live]) || ($this->tabs->items[$live]['showWeb'] ?? false));
    }

    public function savedTag(string $id): string
    {
        return $this->savedTab($id) ?? 'saved:' . $id;
    }

    public function savedActive(string $id): bool
    {
        return ($this->tabs->active()['savedId'] ?? null) === $id;
    }

    public function savedDisplayTitle(string $id): string
    {
        $live = $this->savedTab($id);
        if ($live !== null) {
            return $this->tabs->items[$live]['customTitle'] ?? $this->tabs->items[$live]['title'];
        }
        return $this->saved->get($id)->title;
    }

    public function savedDisplayIcon(string $id): ?Image
    {
        $live = $this->savedTab($id);
        return ($live !== null ? $this->tabs->items[$live]['favicon'] : null) ?? $this->savedIcon($id);
    }

    /** The unread dot's color for favorite $id, from its open tab's page (BrowserTidy::unreadBadge). */
    public function savedUnreadBadge(string $id): ?string
    {
        $live = $this->savedTab($id);
        if ($live === null) {
            return null;
        }
        $tab = $this->tabs->items[$live];
        return BrowserTidy::unreadBadge($tab['pendingUrl'] ?? $tab['url'], $tab['title']);
    }

    /** Nook ignores query/fragment and trailing slash for the reset affordance.
     * Keep origin identity stricter: a different scheme or port is not home. */
    public function savedHasLeftHome(string $id): bool
    {
        $live = $this->savedTab($id);
        $saved = $this->saved->items[$id] ?? null;
        if ($live === null || $saved === null) {
            return false;
        }
        $tab = $this->tabs->items[$live];
        $current = $tab['pendingUrl'] ?? $tab['url'];
        return $current !== 'about:blank' && !self::isSavedHome($saved->url, $current);
    }

    public function resetSavedHome(string $id): void
    {
        $saved = $this->saved->items[$id] ?? null;
        $live = $this->savedTab($id);
        if (
            $this->isPrivate()
            || $this->closed
            || $saved === null
            || $live === null
            || !$this->isAccessibleSaved($saved)
        ) {
            return;
        }
        App::go(function () use ($live, $saved): void {
            if (($this->tabs->items[$live]['savedId'] ?? null) !== $saved->savedId) {
                return;
            }
            try {
                $this->navigateTab($live, $saved->url);
            } catch (Throwable $e) {
                $this->report($e->getMessage());
            }
        });
    }

    /** Loaded saved rows unload; an already unloaded row can be removed. */
    public function closeSavedRow(string $id): void
    {
        $saved = $this->saved->items[$id] ?? null;
        if ($this->isPrivate() || $this->closed || $saved === null || !$this->isAccessibleSaved($saved)) {
            return;
        }
        $live = $this->savedTab($id);
        if ($live !== null && $this->savedLoaded($id)) {
            $this->closeTab($live);
        } else {
            if ($live !== null) {
                $this->closeTab($live);
            }
            $this->removeSaved($id);
        }
    }

    public function updateSavedMenu(bool $force = false): void
    {
        if (!$force && $this->window !== null && Window::focused() !== $this->window) {
            return;
        }
        $row = $this->tabs->active();
        $item = App::menu()?->itemById('browser-pin-tab');
        if ($item === null) {
            return;
        }
        $label = ($row['savedId'] ?? null) !== null ? String(localized: 'Unpin Tab') : String(localized: 'Pin Tab');
        $enabled = !$this->isPrivate() && $row !== null && $row['url'] !== 'about:blank';
        if ($item->label !== $label) {
            $item->setLabel($label);
        }
        if ($item->isEnabled() !== $enabled) {
            $item->setEnabled($enabled);
        }
    }

    /** @return array{string,string}|null Exact document for the empty Favorites button. */
    private function firstFavoriteCandidate(?string $id = null): ?array
    {
        $tab = $id === null ? $this->tabs->active() : $this->tabs->items[$id] ?? null;
        if (
            $this->closed
            || $this->isPrivate()
            || $tab === null
            || $tab['spaceId'] !== $this->spaces->selection
            || $tab['savedId'] !== null
            || !$tab['loadCommitted']
            || $tab['pendingUrl'] !== null
            || $tab['loadError'] !== null
            || $tab['blockedUrl'] !== null
            || !$tab['showWeb']
            || !str_starts_with($tab['url'], 'https://')
        ) {
            return null;
        }
        return [$tab['id'], $tab['url']];
    }

    public function togglePinCurrentTab(): void
    {
        if ($this->isPrivate() || ($row = $this->tabs->active()) === null) {
            return;
        }
        if ($row['savedId'] !== null) {
            $this->removeSaved($row['savedId']);
            $this->showToast('pin.slash', String(localized: 'Unpinned tab'));
        } else {
            $this->pinTab($row['id'], BrowserSavedItems::PINNED);
            if (($this->tabs->items[$row['id']]['savedId'] ?? null) !== null) {
                $this->showToast('pin', String(localized: 'Pinned tab'));
            }
        }
    }

    public function pinTab(string $tab, string $kind, ?string $parentId = null, string|bool|null $afterId = true): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $row = $this->tabs->items[$tab] ?? throw new \RuntimeException('Tab is closed');
            if ($row['spaceId'] !== $this->spaces->selection || $row['url'] === 'about:blank') {
                throw new \RuntimeException('Open a website before pinning it.');
            }
            if ($row['savedId'] !== null) {
                $this->saved->move($row['savedId'], $kind, $parentId, $afterId, $this->spaces->selection);
                if ($kind === BrowserSavedItems::FAVORITE) {
                    $this->resequenceFavorites($row['savedId'], $afterId);
                }
                if ($parentId !== null) {
                    $this->saved->toggleFolder($parentId, true);
                }
                return;
            }
            $png = $this->preview === null ? $row['faviconPng'] : $this->webKitSavedPNG($row);
            $id = $this->saved->create(
                $row['spaceId'],
                $kind,
                $row['url'],
                $row['title'],
                $png,
                $parentId,
                $afterId,
            );
            if ($kind === BrowserSavedItems::FAVORITE) {
                $this->resequenceFavorites($id, $afterId);
            }
            if ($parentId !== null) {
                $this->saved->toggleFolder($parentId, true);
            }
            $this->tabs->update($tab, ['savedId' => $id]);
            unset($this->tabPreviews[$tab]);
            if ($row['favicon'] !== null && ($this->preview === null || $png !== null)) {
                $this->savedImages[$id] = $row['favicon'];
            }
            $this->updateSavedMenu();
            $this->persistSession();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function openSaved(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $row = $this->saved->get($id);
            if (!$this->isAccessibleSaved($row)) {
                throw new \RuntimeException('Saved destination belongs to another space');
            }
            if (BrowserSavedItems::isFolder($row->kind)) {
                $this->saved->toggleFolder($id);
                return;
            }
            $this->dismissAddress();
            $live = $this->savedTab($id);
            if ($live !== null) {
                $this->tabs->selection = $live;
                $this->selectionChanged();
                return;
            }
            if ($this->preview !== null) {
                $this->openWebKitSaved($row, false);
                return;
            }
            // Nook's openPages: it opens at the page it last showed, its back list put back; else at its own URL.
            $h = self::sessionHistory($row->history);
            $this->addTab(
                $h === null ? $row->url : $h['entries'][$h['index']]['url'],
                false,
                $this->spaces->selection,
                $id,
                $h,
            );
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** $space: where a pinned one goes (Arc's Move to), the shown Space by default. */
    public function moveSaved(
        string $id,
        string $kind,
        ?string $parentId = null,
        string|bool|null $afterId = true,
        ?string $space = null,
    ): void {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $row = $this->saved->get($id);
            if ($this->isAccessibleSaved($row)) {
                $destSpace = $kind === BrowserSavedItems::FAVORITE
                    ? $row->spaceId
                    : (
                        $space !== null && in_array($space, $this->profileSpaceIds(), true)
                            ? $space
                            : $this->spaces->selection
                    );
                $this->saved->move($id, $kind, $parentId, $afterId, $destSpace);
                if ($kind === BrowserSavedItems::FAVORITE) {
                    $this->resequenceFavorites($id, $afterId);
                } else {
                    $live = $this->savedTab($id);
                    if ($live !== null) {
                        $this->tabs->update($live, ['spaceId' => $destSpace]);
                    }
                }
                if ($parentId !== null) {
                    $this->saved->toggleFolder($parentId, true);
                }
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Arc's Move to › New Space…: creates a Space in the item's profile and moves the saved item there as a pinned page. */
    public function moveSavedToNewSpace(string $id): void
    {
        $row = $this->saved->items[$id] ?? null;
        if (
            $this->isPrivate()
            || $this->closed
            || $row === null
            || !$this->isAccessibleSaved($row)
            || $this->window === null
            || $this->window->isDestroyed()
            || $this->profileResetPending()
        ) {
            return;
        }
        $profileId = $this->activeProfile();
        $name = Dialog::prompt(
            $this->window,
            String(localized: 'New Space'),
            '',
            String(
                localized: 'Website sign-ins are shared with profile {name}.',
                name: $this->profiles->name($profileId),
            ),
        );
        if (
            $name === null
            || $this->closed
            || $this->window === null
            || $this->window->isDestroyed()
            || $this->profileResetPending()
        ) {
            return;
        }
        try {
            $spaceId = $this->spaces->create($name, $profileId);
            $this->moveSaved($id, BrowserSavedItems::PINNED, null, true, $spaceId);
            $this->switchSpace($spaceId);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Arc's Favorite menu, Copy Link: the page its tab shows, or the Favorite's own address when it has none. */
    public function copySavedLink(string $id): void
    {
        $row = $this->saved->items[$id] ?? null;
        if ($row === null || !$this->isAccessibleSaved($row)) {
            return;
        }
        $live = $this->savedTab($id);
        if ($live !== null) {
            $this->copyCurrentURL($live);
            return;
        }
        $this->copiedURL($row->url);
    }

    /** Arc's Rename…: a dialog, the tile showing no title to edit in place. */
    public function promptRenameSaved(string $id): void
    {
        $row = $this->saved->items[$id] ?? null;
        if (
            $this->isPrivate()
            || $this->closed
            || $row === null
            || !$this->isAccessibleSaved($row)
            || $this->window === null
            || $this->window->isDestroyed()
        ) {
            return;
        }
        $name = Dialog::prompt($this->window, String(localized: 'Rename'), $this->savedDisplayTitle($id));
        if ($name === null || $this->closed) {
            return;
        }
        $this->renamingId = $id;
        $this->renameDraft = $name;
        $this->commitRename();
    }

    /** Arc's Customize Page…: the Boost editor of the Favorite's page, which it shows first. */
    public function customizeSavedPage(string $id): void
    {
        $this->openSaved($id);
        if (($this->tabs->active()['savedId'] ?? null) === $id) {
            $this->openBoostEditor();
        }
    }

    private function changeSavedAddress(string $id, string $url): void
    {
        $this->saved->setUrl($id, $url, clearIcon: $this->preview !== null);
        if ($this->preview !== null && $this->saved->items[$id]->favicon === null) {
            unset($this->savedImages[$id]);
        }
    }

    /** Arc's Edit Pinned Page › Edit Pinned URL…: the page it opens first. */
    public function promptEditSavedURL(string $id): void
    {
        $row = $this->saved->items[$id] ?? null;
        if (
            $this->isPrivate()
            || $this->closed
            || $row === null
            || !$this->isAccessibleSaved($row)
            || $this->window === null
            || $this->window->isDestroyed()
        ) {
            return;
        }
        $url = Dialog::prompt(
            $this->window,
            String(localized: 'Edit Pinned URL'),
            $row->url,
            String(localized: 'This is what opens first when you click this tab or its favicon.'),
            static fn(string $text): string => NavigationInput::isAddress($text)
                ? ''
                : String(localized: 'Enter a website address.'),
        );
        if ($url === null || $this->closed) {
            return;
        }
        try {
            $this->changeSavedAddress($id, $url);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Arc's Edit Pinned Page › Replace Pinned URL with Current: the page its tab shows becomes the one it opens first. */
    public function replaceSavedURLWithCurrent(string $id): void
    {
        $live = $this->savedTab($id);
        if ($this->isPrivate() || $this->closed || $live === null || !$this->savedHasLeftHome($id)) {
            return;
        }
        $tab = $this->tabs->items[$live];
        try {
            $this->changeSavedAddress($id, (string) ($tab['pendingUrl'] ?? $tab['url']));
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** Arc's Add Split View: a copy of the Favorite's tab beside the page shown, the Favorite staying as it is (as a drop on a split side). */
    public function splitWithSaved(string $id): void
    {
        if ($this->closed || $this->tabs->selection === '' || $this->savedActive($id)) {
            return;
        }
        $copy = $this->favoriteCopy($id);
        if ($copy !== null) {
            $this->enterSplit($copy, 'right');
        }
    }

    /** Arc's Duplicate: a copy of the Favorite's tab, at the page it shows with its back list, shown. */
    public function duplicateSaved(string $id): void
    {
        $copy = $this->closed ? null : $this->favoriteCopy($id);
        if ($copy === null) {
            return;
        }
        $this->tabs->selection = $copy;
        $this->selectionChanged();
    }

    /** Recheck after the native dialog: the branch may no longer be the one shown. */
    private function folderRemovalSnapshot(string $id): ?array
    {
        $row = $this->saved->items[$id] ?? null;
        if (
            $this->closed
            || $this->isPrivate()
            || $this->privateWorkspace !== null
            || $row === null
            || !BrowserSavedItems::isFolder($row->kind)
            || $row->spaceId !== $this->spaces->selection
        ) {
            return null;
        }
        $branch = [];
        foreach ($this->saved->subtree($id) as $key) {
            $item = $this->saved->get($key);
            $branch[$key] = [$item->spaceId, $item->parentId, $item->title, $item->url];
        }
        return $branch;
    }

    public function requestFolderRemoval(string $id): void
    {
        $branch = $this->folderRemovalSnapshot($id);
        if ($branch === null) {
            return;
        }
        if (count($branch) > 1) {
            $window = $this->window;
            if ($window === null || $window->isDestroyed()) {
                return;
            }
            $choice = Dialog::message(new MessageOptions(
                parent: $window,
                type: 'warning',
                title: String(localized: 'Delete {name}?', name: $this->saved->get($id)->title),
                detail: String(localized: 'All items in this folder will be deleted. Its open tabs will close.'),
                buttons: [String(localized: 'Delete Folder'), String(localized: 'Cancel')],
                defaultButton: 1,
                cancelButton: 1,
                destructiveButtons: [0],
            ));
            if (
                $choice->button !== 0
                || $this->window !== $window
                || $window->isDestroyed()
                || $this->folderRemovalSnapshot($id) !== $branch
            ) {
                return;
            }
        }
        $this->removeSaved($id);
    }

    public function removeSaved(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $target = $this->saved->get($id);
            if (!$this->isAccessibleSaved($target)) {
                return;
            }
            $isFolder = BrowserSavedItems::isFolder($target->kind);
            $removed = $this->saved->remove($id);
            foreach ($removed as $rid) {
                unset($this->savedImages[$rid]);
                $live = $this->savedTab($rid);
                if ($live !== null) {
                    if ($isFolder) {
                        $this->closeTab($live);
                    } else {
                        $this->tabs->update($live, ['savedId' => null]);
                    }
                }
            }
            $this->updateSavedMenu();
            $this->persistSession();
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function createFolder(
        ?string $parentId = null,
        string|bool|null $afterId = true,
        ?string $title = null,
    ): ?string {
        if ($this->isPrivate() || $this->closed) {
            return null;
        }
        try {
            $title ??= $this->preview === null ? 'New Folder' : String(localized: 'New Folder');
            return $this->saved->createFolder($this->spaces->selection, $title, $parentId, $afterId);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
            return null;
        }
    }

    public function toggleFolder(string $id, ?bool $open = null): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            if (($this->saved->items[$id]->spaceId ?? null) === $this->spaces->selection) {
                $this->saved->toggleFolder($id, $open);
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function setAllFoldersOpen(bool $open): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            $this->saved->setAllFoldersOpen($this->spaces->selection, $open);
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    public function alphabetizeFolder(string $id): void
    {
        if ($this->isPrivate() || $this->closed) {
            return;
        }
        try {
            if (($this->saved->items[$id]->spaceId ?? null) === $this->spaces->selection) {
                $this->saved->alphabetizeFolder($id);
            }
        } catch (Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    /** A drag may end outside the window. Recheck after event dispatch before cancelling. */
    private function reconcileDrag(): void
    {
        if ($this->draggingRowId === null || $this->window?->runtime?->input->mouseDown !== false) {
            return;
        }
        App::later(function (): void {
            if ($this->draggingRowId !== null && $this->window?->runtime?->input->mouseDown === false) {
                $this->cancelDrag();
                $this->window->runtime->invalidate();
            }
        });
    }

    public function cancelDrag(): void
    {
        $this->clearDragIndicators();
    }

    private function clearDragIndicators(): void
    {
        $this->grip = null;
        $this->draggingRowId = $this->dropTargetFolderId = $this->dropTargetSection = $this->dropIndicatorId = null;
        $this->dropLineY = null;
        $this->dropIndex = null;
        $this->dropDepth = 0;
        $this->dropIndicatorSide = $this->dropPlacement = $this->dragCardTitle = $this->lastHapticKey = '';
        $this->dragCardIcon = null;
        $this->splitOver(null, 0.0);
    }

    /**
     * A tab dragged over the page at ($px, $py), or away from it ($px null): Nook's SplitViewManager preview, the two
     * cards shown, the side the pointer is on (its card's or its magnet's) and the side a drop takes.
     */
    private function splitOver(?float $px, float $py): void
    {
        $area = $this->dropRects['page'] ?? null;
        if (
            $px === null
            || $area === null
            || $px < $area[0]
            || $px > ($area[0] + $area[2])
            || $py < $area[1]
            || $py > ($area[1] + $area[3])
        ) {
            $this->splitPreview = false;
            $this->splitPreviewSide = $this->splitDropSide = null;
            $this->splitMagnet = ['left' => [0.0, 0.0], 'right' => [0.0, 0.0]];
            return;
        }
        $at = BrowserSplitPreviewOverlay::locate($area, $px, $py);
        $this->splitPreview = true;
        $this->splitDropSide = $at['drop'];
        $this->splitPreviewSide = $at['drop'] ?? $at['magnet'];
        $this->splitMagnet = $at['pull'];
    }

    /** Plays a trackpad haptic tick once whenever the canonical drop destination changes (Nook NookDragSessionManager). */
    private function tickDropHaptic(): void
    {
        $key = match ($this->dropTargetSection) {
            'favorite' => 'fav:' . (int) $this->dropIndex,
            'space-title' => 'space-title',
            'folder' => 'folder:' . (string) $this->dropTargetFolderId,
            'pinned' => 'pinned:'
                . ((int) $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0))
                . ':'
                . $this->dropDepth,
            'tab-folder' => 'tab-folder:'
                . ((int) $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0))
                . ':'
                . $this->dropDepth,
            'ordinary' => 'ord:' . ((int) $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0)),
            'split' => 'split:' . ($this->splitPreviewSide ?? ''), // Nook's MagneticCardView: a tick as a card takes or lets go of the tab
            default => 'none',
        };
        if ($key === $this->lastHapticKey) {
            return;
        }
        $prev = $this->lastHapticKey;
        $this->lastHapticKey = $key;
        if ($this->window === null || $key === 'none' && $prev === '') {
            return;
        }
        \MyPHP\Haptics::selection();
    }

    private function updateDragPointer(
        string $title,
        ?Image $icon,
        string $symbol,
        ?float $grabX = null,
        ?float $grabY = null,
    ): void {
        $this->dragCardTitle = $title;
        $this->dragCardIcon = $icon;
        $this->dragCardSymbol = $symbol;
        if ($grabX !== null && is_finite($grabX)) {
            $this->dragGrabX = max(12.0, min(180.0, $grabX));
        }
        if ($grabY !== null && is_finite($grabY)) {
            $this->dragGrabY = max(8.0, min(32.0, $grabY));
        }
        if ($this->window?->runtime !== null) {
            $this->dragX = $this->window->runtime->input->mouseX;
            $this->dragY = $this->window->runtime->input->mouseY;
        }
    }

    /** Resolves Nook-style drop zone, placement (.before/.after/.into), depth and line Y from live pointer coordinates. */
    private function resolvePointerDrop(string $id, string $sourceKind, float $px, float $py): bool
    {
        $ntR = $this->dropRects['new-tab'] ?? null;
        $favR = $this->dropRects['favorites'] ?? null;
        $stR = $this->dropRects['space-title'] ?? null;
        if ($ntR === null && $favR === null && $stR === null) {
            return false;
        }
        $this->dropTargetSection = $this->dropTargetFolderId = $this->dropIndicatorId = null;
        $this->dropLineY = null;
        $this->dropIndex = null;
        $this->dropDepth = 0;
        $this->dropPlacement = $this->dropIndicatorSide = '';
        $sideR = $this->dropRects['sidebar'] ?? null;
        $this->splitOver(
            !BrowserSavedItems::isFolder($sourceKind) && $sideR !== null && $px > ($sideR[0] + $sideR[2] + 24.0)
                ? $px
                : null,
            $py,
        );
        if ($this->splitPreview) {
            $this->dropTargetSection = 'split';
            return true;
        }
        if ($sideR !== null && ($px < ($sideR[0] - 16.0) || $px > ($sideR[0] + $sideR[2] + 24.0))) {
            return true;
        }
        $isFolder = BrowserSavedItems::isFolder($sourceKind);
        $canPin =
            !$this->isPrivate()
            && ($sourceKind !== 'ordinary' || ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank');
        // 1. Favorites drop zone (Nook PinnedGrid): grid column/row index, never accepts folders.
        if ($canPin && !$isFolder && $favR !== null && $py >= ($favR[1] - 12.0) && $py <= ($favR[1] + $favR[3] + 8.0)) {
            $favs = $this->profileFavorites();
            $this->dropTargetSection = 'favorite';
            $this->dropPlacement = 'before';
            if ($favs === []) {
                $this->dropIndex = 0;
                return true;
            }
            $count = count($favs) + ($sourceKind === BrowserSavedItems::FAVORITE ? 0 : 1);
            [$cols, $colW] = self::favoriteGridMetrics($count, $favR[2]);
            $col = min(max(0, (int) round(($px - $favR[0]) / $colW)), $cols);
            $row = max(0, (int) floor(($py - $favR[1] + $this->favoriteOffset) / self::FAVORITE_PITCH));
            $idx = min(max(0, ($row * $cols) + $col), count($favs));
            $this->dropIndex = $idx;
            $hit = $favs[min($idx, count($favs) - 1)]->savedId;
            $this->dropIndicatorId = $hit === $id ? null : $hit;
            return true;
        }
        // 2. Space title header (Nook SpaceSwitcherTitle): drops into the space's Pinned root.
        if ($canPin && $stR !== null && $py >= $stR[1] && $py <= ($stR[1] + $stR[3])) {
            $this->dropTargetSection = 'space-title';
            $this->dropIndex = 0;
            $this->dropPlacement = 'before';
            return true;
        }
        $stride = self::ROW_PITCH;
        // 3. Pinned section (above New Tab button).
        if ($canPin && $ntR !== null && $py < $ntR[1]) {
            $outline = $this->shownPinnedOutline(); // the rows drawn: a folded section's one, the split pair as one
            $fullPinned = $this->saved->pinnedOutline($this->spaces->selection);
            if ($outline === []) {
                $this->dropTargetSection = 'pinned';
                $this->dropIndex = 0;
                $this->dropPlacement = 'before';
                $this->dropIndexInOutline($outline, $fullPinned);
                return true;
            }
            $pinnedTopY = $ntR[1] - 27.5 - (count($outline) * $stride);
            $relY = max(0.0, $py - $pinnedTopY);
            if ($relY >= (count($outline) * $stride)) {
                $this->dropTargetSection = 'pinned';
                $this->dropIndex = count($outline);
                $this->dropPlacement = 'before';
                $this->dropLineY = $pinnedTopY + (count($outline) * $stride);
                $this->dropIndexInOutline($outline, $fullPinned);
                return true;
            }
            $idx = max(0, min(count($outline) - 1, (int) floor($relY / $stride)));
            $frac = ($relY - ($idx * $stride)) / $stride;
            $entry = $outline[$idx];
            $row = $entry['row'];
            $depth = $entry['depth'];
            if (
                $isFolder
                && ($row->savedId === $id || in_array($id, $this->saved->folderChain($row->savedId) ?? [], true))
            ) {
                return true;
            }
            if (BrowserSavedItems::isFolder($row->kind)) {
                if ($frac < (1.0 / 3.0)) {
                    $this->dropTargetSection = 'pinned';
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'before';
                    $this->dropDepth = $depth;
                    $this->dropLineY = $pinnedTopY + ($idx * $stride);
                } elseif ($frac > (2.0 / 3.0)) {
                    $next = $outline[$idx + 1] ?? null;
                    $this->dropTargetSection = 'pinned';
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'after';
                    $this->dropDepth = $next !== null && $next['depth'] > $depth ? $next['depth'] : $depth;
                    $this->dropLineY = $pinnedTopY + (($idx + 1) * $stride);
                } elseif ($row->savedId !== $id) {
                    $this->dropTargetSection = 'folder';
                    $this->dropTargetFolderId = $row->savedId;
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'into';
                }
            } else {
                $before = $frac < 0.5;
                $this->dropTargetSection = 'pinned';
                $this->dropIndex = $idx;
                $this->dropPlacement = $before ? 'before' : 'after';
                $this->dropDepth = $depth;
                $this->dropLineY = $pinnedTopY + (($before ? $idx : $idx + 1) * $stride);
            }
            // Hide no-op drop line immediately adjacent to the dragged row itself.
            if ($this->dropTargetSection === 'pinned' && $sourceKind !== 'ordinary') {
                $srcIdx = array_find_key(
                    $outline,
                    fn(array $r) => (
                        $r['row']->savedId === $id
                        || $this->isInSplit((string) $this->savedTab($id))
                        && $this->rowTab($r) === $this->splitAnchorId()
                    ),
                );
                $gap = $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0);
                if ($srcIdx !== null && ($gap === $srcIdx || $gap === ($srcIdx + 1))) {
                    $this->dropLineY = null;
                }
            }
            $this->dropIndexInOutline($outline, $fullPinned);
            return true;
        }
        // 4. Unified ordinary section below "+ New Tab" (Nook TabTree .tabs: folders and loose tabs interleaved), measured
        // over the rows drawn: the split pair is one row.
        $ordOutline = $this->shownOrdinaryOutline();
        $ordTopY = $ntR !== null ? $ntR[1] + 30.5 : $py;
        if ($ordOutline === []) {
            if ($isFolder && $this->isPrivate()) {
                return true;
            }
            $this->dropTargetSection = 'ordinary';
            $this->dropIndex = 0;
            $this->dropPlacement = 'before';
            $this->dropDepth = 0;
            $this->dropLineY = $ordTopY;
            return true;
        }
        $relY = max(0.0, $py - $ordTopY);
        if ($relY >= (count($ordOutline) * $stride)) {
            if ($isFolder && $this->isPrivate()) {
                return true;
            }
            $this->dropTargetSection = 'ordinary';
            $this->dropIndex = count($ordOutline);
            $this->dropPlacement = 'before';
            $this->dropDepth = 0;
            $this->dropLineY = $ordTopY + (count($ordOutline) * $stride);
            $this->dropIndexInOutline($ordOutline, $this->ordinaryOutline());
            return true;
        }
        $idx = max(0, min(count($ordOutline) - 1, (int) floor($relY / $stride)));
        $frac = ($relY - ($idx * $stride)) / $stride;
        $item = $ordOutline[$idx];
        $depth = $item['depth'];
        if ($item['type'] === 'saved') {
            /** @var BrowserSavedRecord $row */
            $row = $item['entry']['row'];
            if (
                $isFolder
                && ($row->savedId === $id || in_array($id, $this->saved->folderChain($row->savedId) ?? [], true))
            ) {
                return true;
            }
            if (BrowserSavedItems::isFolder($row->kind)) {
                if ($frac < (1.0 / 3.0)) {
                    $this->dropTargetSection = 'ordinary';
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'before';
                    $this->dropDepth = $depth;
                    $this->dropLineY = $ordTopY + ($idx * $stride);
                } elseif ($frac > (2.0 / 3.0)) {
                    $next = $ordOutline[$idx + 1] ?? null;
                    $this->dropTargetSection = 'ordinary';
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'after';
                    $this->dropDepth = $next !== null && $next['depth'] > $depth ? $next['depth'] : $depth;
                    $this->dropLineY = $ordTopY + (($idx + 1) * $stride);
                } elseif ($row->savedId !== $id) {
                    $this->dropTargetSection = 'folder';
                    $this->dropTargetFolderId = $row->savedId;
                    $this->dropIndex = $idx;
                    $this->dropPlacement = 'into';
                }
            } else {
                $before = $frac < 0.5;
                $this->dropTargetSection = 'ordinary';
                $this->dropIndex = $idx;
                $this->dropPlacement = $before ? 'before' : 'after';
                $this->dropDepth = $depth;
                $this->dropLineY = $ordTopY + (($before ? $idx : $idx + 1) * $stride);
            }
        } else {
            if ($isFolder && $this->isPrivate()) {
                return true;
            }
            $before = $frac < 0.5;
            $this->dropTargetSection = 'ordinary';
            $this->dropIndex = $idx;
            $this->dropPlacement = $before ? 'before' : 'after';
            $this->dropDepth = 0;
            $this->dropLineY = $ordTopY + (($before ? $idx : $idx + 1) * $stride);
        }
        // Hide no-op drop line immediately adjacent to the dragged row itself.
        if ($this->dropTargetSection === 'ordinary') {
            $srcKey = $sourceKind === 'ordinary' ? 'tab:' . $id : 'saved:' . $id;
            $srcTab = $sourceKind === 'ordinary' ? $id : $this->savedTab($id);
            $anchor = $srcTab !== null && $this->isInSplit($srcTab) ? $this->splitAnchorId() : null;
            $srcIdx = array_find_key(
                $ordOutline,
                fn(array $r) => $r['key'] === $srcKey || $anchor !== null && $this->rowTab($r) === $anchor,
            );
            $gap = $this->dropIndex + ($this->dropPlacement === 'after' ? 1 : 0);
            if ($srcIdx !== null && ($gap === $srcIdx || $gap === ($srcIdx + 1))) {
                $this->dropLineY = null;
            }
        }
        $this->dropIndexInOutline($ordOutline, $this->ordinaryOutline());
        return true;
    }

    /**
     * The drop's index, found among the rows drawn ($shown), made an index into the whole outline the drop commits to ($full);
     * past the split pair's row is before the next row drawn, so a drop below the pair lands below both of its tabs.
     * @param list<array<string,mixed>> $shown @param list<array<string,mixed>> $full
     */
    private function dropIndexInOutline(array $shown, array $full): void
    {
        if ($this->dropIndex === null || !in_array($this->dropTargetSection, ['ordinary', 'folder', 'pinned'], true)) {
            return;
        }
        $key = static fn(array $e): string => $e['key'] ?? 'saved:' . $e['row']->savedId;
        $keys = array_map($key, $full);
        $at = $this->dropIndex;
        $anchor = $this->splitAnchorId();
        if (
            $at < count($shown)
            && $this->dropPlacement === 'after'
            && $anchor !== null
            && $this->rowTab($shown[$at]) === $anchor
        ) {
            ++$at;
            $this->dropPlacement = 'before';
        }
        $this->dropIndex = $at < count($shown) ? (int) array_search($key($shown[$at]), $keys, true) : count($keys);
    }

    /** The tab a sidebar row shows: an open tab's own, a saved row's live one; null for a folder or a saved row with none. @param array<string,mixed> $e */
    private function rowTab(array $e): ?string
    {
        if (($e['type'] ?? null) === 'tab') {
            return $e['tab']['id'];
        }
        $row = $e['row'] ?? $e['entry']['row'];
        return BrowserSavedItems::isFolder($row->kind) ? null : $this->savedTab($row->savedId);
    }

    /** Commits a resolved pointer drop using Nook TabsController+Sidebar semantics. */
    private function commitPointerDrop(string $id, string $sourceKind): void
    {
        $sec = $this->dropTargetSection;
        $idx = $this->dropIndex;
        $place = $this->dropPlacement;
        $folder = $this->dropTargetFolderId;
        $splitSide = $this->splitDropSide;
        $this->clearDragIndicators();
        if ($sec === null || $this->closed) {
            return;
        }
        if ($sec === 'split') { // Nook's SplitDropCaptureView.performDragOperation: on a card, the tab takes that side; elsewhere over the page, nothing
            if ($splitSide === null) {
                return;
            }
            if ($sourceKind === BrowserSavedItems::FAVORITE) { // Arc's: a Favorite stays as it is; a copy of its tab, at the page it shows with its back list, takes the side
                $id = $this->favoriteCopy($id);
                if ($id === null) {
                    return;
                }
            } elseif ($sourceKind !== 'ordinary') { // a pinned tab, as Nook's tab of it: its page, opened in the background if it has none yet
                $id = $this->savedTabOpened($id);
                if ($id === null) {
                    return;
                }
            }
            if (
                $this->isSplit()
                && (
                    $splitSide === 'left'
                    && $this->splitLeftId === $id
                    || $splitSide === 'right'
                    && $this->splitRightId === $id
                )
            ) {
                return;
            }
            $this->enterSplit($id, $splitSide);
            return;
        }
        if ($sec === 'favorite') {
            if ($this->isPrivate() || BrowserSavedItems::isFolder($sourceKind)) {
                return;
            }
            $favs = $this->profileFavorites();
            $before = array_slice($favs, 0, max(0, (int) $idx));
            $afterId = null;
            foreach ($before as $r) {
                if ($r->savedId !== $id) {
                    $afterId = $r->savedId;
                }
            }
            if ($sourceKind === 'ordinary') {
                $this->pinTab($id, BrowserSavedItems::FAVORITE, null, $afterId);
            } else {
                $this->moveSaved($id, BrowserSavedItems::FAVORITE, null, $afterId);
            }
            return;
        }
        if ($sec === 'space-title') {
            if ($this->isPrivate()) {
                return;
            }
            if ($sourceKind === 'ordinary') {
                $this->pinTab($id, BrowserSavedItems::PINNED, null, null);
            } else {
                $this->moveSaved(
                    $id,
                    BrowserSavedItems::isFolder($sourceKind) ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED,
                    null,
                    null,
                );
            }
            return;
        }
        if ($sec === 'folder' && $folder !== null && $folder !== $id && isset($this->saved->items[$folder])) {
            if ($this->isPrivate()) {
                return;
            }
            if ($sourceKind === 'ordinary') {
                $this->pinTab($id, BrowserSavedItems::PINNED, $folder, true);
            } else {
                $this->moveSaved(
                    $id,
                    BrowserSavedItems::isFolder($sourceKind) ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED,
                    $folder,
                    true,
                );
            }
            return;
        }
        if ($sec === 'pinned' || $sec === 'tab-folder') {
            if ($this->isPrivate()) {
                return;
            }
            $inTabFolders = $sec === 'tab-folder';
            $outline = $inTabFolders
                ? $this->saved->ordinaryFolderOutline($this->spaces->selection)
                : $this->saved->pinnedOutline($this->spaces->selection);
            $destKind = BrowserSavedItems::isFolder($sourceKind)
                ? ($inTabFolders ? BrowserSavedItems::TAB_FOLDER : BrowserSavedItems::FOLDER)
                : BrowserSavedItems::PINNED;
            $destParent = null;
            $afterId = true;
            if ($idx !== null && $idx < count($outline)) {
                $row = $outline[$idx]['row'];
                if ($row->savedId === $id) {
                    return;
                }
                if (
                    $place === 'after'
                    && ($idx + 1) < count($outline)
                    && $outline[$idx + 1]['depth'] > $outline[$idx]['depth']
                ) {
                    // Open folder: right below its header is its first child.
                    $destParent = $row->savedId;
                    $afterId = null;
                } elseif ($place === 'after') {
                    $destParent = $row->parentId;
                    $afterId = $row->savedId;
                } else {
                    $destParent = $row->parentId;
                    $sibKinds = $destParent === null && $inTabFolders ? [BrowserSavedItems::TAB_FOLDER] : null;
                    $siblings = array_values(array_filter(
                        $this->saved->children($this->spaces->selection, $destParent, $sibKinds),
                        static fn(BrowserSavedRecord $r) => $r->savedId !== $id,
                    ));
                    $sibIdx = array_find_key(
                        $siblings,
                        static fn(BrowserSavedRecord $r) => $r->savedId === $row->savedId,
                    );
                    $afterId = $sibIdx === null || $sibIdx === 0 ? null : $siblings[$sibIdx - 1]->savedId;
                }
            }
            if ($destParent !== null && BrowserSavedItems::isFolder($sourceKind)) {
                $destKind = BrowserSavedItems::FOLDER;
            }
            if ($sourceKind === 'ordinary') {
                $this->pinTab($id, BrowserSavedItems::PINNED, $destParent, $afterId);
            } else {
                $this->moveSaved($id, $destKind, $destParent, $afterId);
            }
            return;
        }
        if ($sec === 'ordinary') {
            $ordOutline = $this->ordinaryOutline();
            $isFolder = BrowserSavedItems::isFolder($sourceKind);
            if ($isFolder && $this->isPrivate()) {
                return;
            }
            // Check if dropping inside a nested TAB_FOLDER (after an open folder header, or beside a depth>0 child).
            if ($idx !== null && $idx < count($ordOutline) && $ordOutline[$idx]['type'] === 'saved') {
                /** @var BrowserSavedRecord $targetRow */
                $targetRow = $ordOutline[$idx]['entry']['row'];
                if (
                    $place === 'after'
                    && ($idx + 1) < count($ordOutline)
                    && $ordOutline[$idx + 1]['depth'] > $ordOutline[$idx]['depth']
                ) {
                    if ($sourceKind === 'ordinary') {
                        $this->pinTab($id, BrowserSavedItems::PINNED, $targetRow->savedId, null);
                    } else {
                        $this->moveSaved(
                            $id,
                            $isFolder ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED,
                            $targetRow->savedId,
                            null,
                        );
                    }
                    return;
                }
                if ($ordOutline[$idx]['depth'] > 0) {
                    $destParent = $targetRow->parentId;
                    if ($place === 'after') {
                        $afterId = $targetRow->savedId;
                    } else {
                        $siblings = array_values(array_filter(
                            $this->saved->children($this->spaces->selection, $destParent),
                            static fn(BrowserSavedRecord $r) => $r->savedId !== $id,
                        ));
                        $sibIdx = array_find_key(
                            $siblings,
                            static fn(BrowserSavedRecord $r) => $r->savedId === $targetRow->savedId,
                        );
                        $afterId = $sibIdx === null || $sibIdx === 0 ? null : $siblings[$sibIdx - 1]->savedId;
                    }
                    if ($sourceKind === 'ordinary') {
                        $this->pinTab($id, BrowserSavedItems::PINNED, $destParent, $afterId);
                    } else {
                        $this->moveSaved(
                            $id,
                            $isFolder ? BrowserSavedItems::FOLDER : BrowserSavedItems::PINNED,
                            $destParent,
                            $afterId,
                        );
                    }
                    return;
                }
            }
            // Root-level placement in the unified ordinary section (mixing TAB_FOLDERs and loose ordinary tabs).
            $movingKind = $isFolder ? 'saved' : 'tab';
            $movingId = $id;
            if ($isFolder) {
                $this->moveSaved($id, BrowserSavedItems::TAB_FOLDER, null, true);
            } elseif ($sourceKind !== 'ordinary') {
                $live = $this->savedTab($id);
                $saved = $this->saved->items[$id] ?? null;
                if ($live === null && $saved !== null) {
                    $this->openSaved($id);
                    $live = $this->savedTab($id);
                }
                $this->removeSaved($id);
                if ($live === null) {
                    return;
                }
                $movingId = $live;
            }
            // Collect current depth-0 roots in display order, excluding the moving item, and compute exact root slot.
            $roots = [];
            $insertAt = 0;
            $seenMoving = false;
            $targetSlot =
                $idx === null || $idx >= count($ordOutline) ? count($ordOutline) : $idx + ($place === 'after' ? 1 : 0);
            foreach ($ordOutline as $i => $item) {
                if ($item['depth'] !== 0) {
                    continue;
                }
                $rKind = $item['type'] === 'saved' ? 'saved' : 'tab';
                $rId = $item['type'] === 'saved' ? $item['entry']['row']->savedId : $item['tab']['id'];
                if ($rKind === $movingKind && $rId === $movingId) {
                    $seenMoving = true;
                    continue;
                }
                if ($i < $targetSlot) {
                    $insertAt = count($roots) + 1;
                }
                $roots[] = ['kind' => $rKind, 'id' => $rId];
            }
            if (!$seenMoving && $targetSlot >= count($ordOutline)) {
                $insertAt = count($roots);
            }
            array_splice($roots, max(0, min(count($roots), $insertAt)), 0, [[
                'kind' => $movingKind,
                'id' => $movingId,
            ]]);
            $this->resequenceOrdinaryRoots($roots);
        }
    }

    /** Move the source tile to a final cell, not a desktop insertion
     * boundary. A touch outside this grid must never unpin a site. */
    public function dragFavoriteTile(string $id, int $columns, float $pitch, float $dx, float $dy, bool $ended): void
    {
        if (
            $this->closed
            || $this->isPrivate()
            || $columns < 1
            || !is_finite($pitch)
            || $pitch <= 0
            || !is_finite($dx)
            || !is_finite($dy)
        ) {
            $this->cancelDrag();
            return;
        }
        if ($this->grip === null && !$ended) {
            $keys = array_column($this->profileFavorites(), 'savedId');
            $index = array_search($id, $keys, true);
            if ($index === false) {
                return;
            }
            $this->grip = ['keys' => $keys, 'index' => $index, 'grid' => [$columns, $pitch]];
            $this->draggingRowId = $id;
            $this->updateDragPointer(
                $this->savedDisplayTitle($id),
                $this->savedDisplayIcon($id),
                'globe',
                self::FAVORITE_TILE / 2,
                self::FAVORITE_TILE / 2,
            );
        }
        if ($this->grip === null || $this->draggingRowId !== $id) {
            return;
        }
        if (($this->grip['grid'] ?? null) !== [$columns, $pitch]) {
            // Keep the invalid grip until lift: later changes are still
            // part of this gesture, even if the original width returns.
            if ($ended) {
                $this->cancelDrag();
            } else {
                unset($this->grip['grid']);
                $this->dropTargetSection = $this->dropIndex = null;
            }
            return;
        }
        ['keys' => $keys, 'index' => $index] = $this->grip;
        $col = ($index % $columns) + (int) round($dx / $pitch);
        $row = intdiv($index, $columns) + (int) round($dy / self::FAVORITE_PITCH);
        $target = ($row * $columns) + $col;
        $valid = $col >= 0 && $col < $columns && isset($keys[$target]);
        if (!$ended) {
            if (($input = $this->window?->runtime?->input) !== null && $input->mouseDown) {
                $this->dragX = $input->mouseX;
                $this->dragY = $input->mouseY;
            }
            $this->dropTargetSection = 'favorite';
            $this->dropIndex = $valid ? $target : $index;
            return;
        }
        $this->cancelDrag();
        if ($valid) {
            $this->commitFavoriteMove($keys, $index, $target);
        }
    }

    /** @param array<mixed> $payload Window-local tile data; never accept an external URL. */
    public function dropFavoriteTile(array $payload, string $destination): void
    {
        $keys = $payload['order'] ?? null;
        if ($this->closed || $this->isPrivate() || !is_array($keys) || !is_string($payload['source'] ?? null)) {
            return;
        }
        $index = array_search($payload['source'], $keys, true);
        $target = array_search($destination, $keys, true);
        if (is_int($index) && is_int($target)) {
            $this->commitFavoriteMove($keys, $index, $target);
            $this->window?->invalidate(); // deferred drop, after the last scrolling frame
        }
    }

    /** @param list<string> $keys */
    private function commitFavoriteMove(array $keys, int $index, int $target): void
    {
        if ($index === $target || array_column($this->profileFavorites(), 'savedId') !== $keys) {
            return;
        }
        $id = $keys[$index];
        array_splice($keys, $index, 1);
        array_splice($keys, $target, 0, [$id]);
        try {
            $this->saved->setPositions(array_flip($keys));
        } catch (Throwable $error) {
            $this->report($error->getMessage());
        }
    }

    public function dragFavorite(string $id, float $dx, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if (
            $this->isPrivate()
            || $this->closed
            || !is_finite($dx)
            || !is_finite($dy)
            || !isset($this->saved->items[$id])
        ) {
            return;
        }
        $this->draggingRowId = $id;
        $this->updateDragPointer($this->savedDisplayTitle($id), $this->savedDisplayIcon($id), 'globe', $grabX, $grabY);
        if (
            $this->window?->runtime !== null
            && $this->resolvePointerDrop($id, BrowserSavedItems::FAVORITE, $this->dragX, $this->dragY)
        ) {
            $this->tickDropHaptic();
            return;
        }
        $this->dropTargetFolderId = null;
        if ($dy >= 44.0 && abs($dy) > abs($dx)) {
            $this->dropTargetSection = 'pinned';
            $this->dropIndicatorId = null;
            $this->dropIndicatorSide = '';
            return;
        }
        $favs = $this->profileFavorites();
        $idx = array_find_key($favs, static fn(BrowserSavedRecord $r) => $r->savedId === $id);
        $steps = (int) round($dx / self::FAVORITE_PITCH);
        if ($idx === null || $steps === 0 || count($favs) <= 1) {
            $this->dropTargetSection = 'favorite';
            $this->dropIndicatorId = null;
            $this->dropIndicatorSide = '';
            return;
        }
        $target = max(0, min(count($favs) - 1, $idx + $steps));
        $this->dropTargetSection = 'favorite';
        $this->dropIndicatorId = $target === $idx ? null : $favs[$target]->savedId;
        $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
    }

    public function reorderFavorite(string $id, float $dx, float $dy = 0.0): void
    {
        if ($this->window?->runtime !== null && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, BrowserSavedItems::FAVORITE);
            return;
        }
        $this->clearDragIndicators();
        if ($this->isPrivate() || $this->closed || !is_finite($dx) || !is_finite($dy)) {
            return;
        }
        // Cross-section drag: dragging a favorite tile downward moves it into Pinned.
        if ($dy >= 44.0 && abs($dy) > abs($dx)) {
            $this->moveSaved($id, BrowserSavedItems::PINNED, null, null);
            return;
        }
        $favs = $this->profileFavorites();
        $idx = array_find_key($favs, static fn(BrowserSavedRecord $r) => $r->savedId === $id);
        if ($idx === null || count($favs) <= 1) {
            return;
        }
        $steps = (int) round($dx / self::FAVORITE_PITCH);
        if ($steps === 0) {
            return;
        }
        $target = max(0, min(count($favs) - 1, $idx + $steps));
        if ($target === $idx) {
            return;
        }
        $others = array_values(array_filter($favs, static fn(BrowserSavedRecord $r) => $r->savedId !== $id));
        $afterId = $target === 0 ? null : $others[$target - 1]->savedId;
        $this->moveSaved($id, BrowserSavedItems::FAVORITE, null, $afterId);
    }

    public function dragPinnedRow(string $id, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if ($this->isPrivate() || $this->closed || !is_finite($dy) || !isset($this->saved->items[$id])) {
            return;
        }
        $this->draggingRowId = $id;
        $moving = $this->saved->items[$id];
        $this->updateDragPointer(
            BrowserSavedItems::isFolder($moving->kind) ? $moving->title : $this->savedDisplayTitle($id),
            BrowserSavedItems::isFolder($moving->kind) ? null : $this->savedDisplayIcon($id),
            BrowserSavedItems::isFolder($moving->kind) ? 'folder.fill' : 'globe',
            $grabX,
            $grabY,
        );
        if (
            $this->window?->runtime !== null
            && $this->resolvePointerDrop($id, $moving->kind, $this->dragX, $this->dragY)
        ) {
            $this->tickDropHaptic();
            return;
        }
        $this->dropTargetFolderId = $this->dropIndicatorId = null;
        $this->dropIndicatorSide = '';
        $outline = $this->saved->pinnedOutline($this->spaces->selection);
        $idx = array_find_key($outline, static fn(array $r) => $r['row']->savedId === $id);
        if ($idx === null) {
            $this->dropTargetSection = null;
            return;
        }
        $steps = (int) round($dy / self::ROW_PITCH);
        if ($moving->kind === BrowserSavedItems::PINNED) {
            if (($idx + $steps) < 0 && $dy <= -48.0) {
                $this->dropTargetSection = 'favorite';
                return;
            }
            if (($idx + $steps) >= count($outline) && $dy >= 48.0) {
                $this->dropTargetSection = 'ordinary';
                return;
            }
        }
        $targetIdx = max(0, min(count($outline) - 1, $idx + $steps));
        $targetRow = $outline[$targetIdx]['row'];
        $offset = $dy - (($targetIdx - $idx) * self::ROW_PITCH);
        if (
            $targetRow->savedId !== $id
            && $targetRow->kind === BrowserSavedItems::FOLDER
            && abs($offset) <= 12.0
            && !in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true)
        ) {
            $this->dropTargetSection = 'folder';
            $this->dropTargetFolderId = $targetRow->savedId;
            return;
        }
        $this->dropTargetSection = 'pinned';
        if (
            $targetIdx !== $idx
            && $targetRow->savedId !== $id
            && !in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true)
        ) {
            $this->dropIndicatorId = $targetRow->savedId;
            $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
        }
    }

    public function endDragPinnedRow(string $id, float $dy): void
    {
        if ($this->window?->runtime !== null && isset($this->saved->items[$id]) && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, $this->saved->items[$id]->kind);
            return;
        }
        $dropFolder = $this->dropTargetFolderId;
        $this->clearDragIndicators();
        if ($this->isPrivate() || $this->closed || !is_finite($dy) || !isset($this->saved->items[$id])) {
            return;
        }
        $moving = $this->saved->items[$id];
        if ($dropFolder !== null && $dropFolder !== $id && isset($this->saved->items[$dropFolder])) {
            $this->moveSaved($id, $moving->kind, $dropFolder, true);
            return;
        }
        $outline = $this->saved->pinnedOutline($this->spaces->selection);
        $idx = array_find_key($outline, static fn(array $r) => $r['row']->savedId === $id);
        if ($idx === null) {
            return;
        }
        $steps = (int) round($dy / self::ROW_PITCH);
        if ($moving->kind === BrowserSavedItems::PINNED) {
            if (($idx + $steps) < 0 && $dy <= -48.0) {
                $this->moveSaved($id, BrowserSavedItems::FAVORITE);
                return;
            }
            if (($idx + $steps) >= count($outline) && $dy >= 48.0) {
                $this->removeSaved($id);
                return;
            }
        }
        if (count($outline) <= 1 || $steps === 0) {
            return;
        }
        $targetIdx = max(0, min(count($outline) - 1, $idx + $steps));
        if ($targetIdx === $idx) {
            return;
        }
        $targetRow = $outline[$targetIdx]['row'];
        if (in_array($id, $this->saved->folderChain($targetRow->savedId) ?? [], true) || $targetRow->savedId === $id) {
            return;
        }
        $destParent = $targetRow->parentId;
        $siblings = array_values(array_filter(
            $this->saved->children($this->spaces->selection, $destParent),
            static fn(BrowserSavedRecord $r) => $r->savedId !== $id,
        ));
        if ($steps > 0) {
            $afterId = $targetRow->savedId;
        } else {
            $sibIdx = array_find_key(
                $siblings,
                static fn(BrowserSavedRecord $r) => $r->savedId === $targetRow->savedId,
            );
            $afterId = $sibIdx === null || $sibIdx === 0 ? null : $siblings[$sibIdx - 1]->savedId;
        }
        $this->moveSaved($id, $moving->kind, $destParent, $afterId);
    }

    /** @var array{keys:list<string>,index:int,grid?:array{int,float},start?:array{float,float}|null,favorite?:array{string,string}|null,originY?:float,depths?:list<int>,height?:int}|null Stable slots from press until lift. */
    private ?array $grip = null;

    /** UIKit clears hover on lift. Resolve from translation in the source
     * section, with the same row pitch as pointer-driven reordering. */
    public function dragTabGrip(
        string $id,
        bool $pinned,
        float $dx,
        float $dy,
        bool $ended,
        float $originY = self::SIDEBAR_ROW_HEIGHT / 2,
    ): void {
        if (
            $this->closed
            || !is_finite($dx)
            || !is_finite($dy)
            || !is_finite($originY)
            || $pinned && $this->isPrivate()
        ) {
            $this->cancelDrag();
            return;
        }
        if ($this->grip === null || $ended) {
            $rows = $pinned ? $this->shownPinnedOutline() : $this->shownOrdinaryOutline();
            $keys = $pinned ? array_map(static fn(array $r) => $r['row']->savedId, $rows) : array_column($rows, 'key');
            $index = array_search($pinned ? $id : 'tab:' . $id, $keys, true);
            $depths = $pinned ? array_column($rows, 'depth') : [];
            if (
                $index === false
                || $ended && (($this->grip['keys'] ?? null) !== $keys || ($this->grip['depths'] ?? null) !== $depths)
            ) {
                $this->cancelDrag();
                return;
            }
            if (!$ended) {
                $pointer = $this->window?->runtime?->input;
                $this->grip = [
                    'start' => $pointer?->mouseDown ? [$pointer->mouseX - $dx, $pointer->mouseY - $dy] : null,
                    'keys' => $keys,
                    'index' => $index,
                    'originY' => $originY,
                    'favorite' => $pinned ? null : $this->firstFavoriteCandidate($id),
                    'depths' => $depths,
                    // Includes collapsed children. Never walk a subtree on each move.
                    'height' => $pinned ? $this->saved->folderHeight($id) : 0,
                ];
                $this->draggingRowId = $id;
                $this->updateDragPointer(
                    $pinned ? $this->savedDisplayTitle($id) : $this->tabLabel($rows[$index]['tab']),
                    $pinned ? $this->savedDisplayIcon($id) : $rows[$index]['tab']['favicon'],
                    !$pinned
                        ? 'globe'
                        : ($rows[$index]['row']->kind === BrowserSavedItems::FOLDER ? 'folder.fill' : 'pin.fill'),
                    null,
                    $originY,
                );
                $this->dragGrabX = max(0.0, $this->sidebarWidth - 42.0);
            }
        }
        if ($this->draggingRowId !== $id || $this->grip === null) {
            $this->cancelDrag();
            return;
        }
        // Resolve an actual drop on the shared Favorites target before translating
        // a grip into row steps. Never turn a stale document into a bookmark.
        // UIKit clears the hover coordinates before delivering the release.
        $start = $this->grip['start'] ?? null;
        $fav = $this->dropRects['favorites'] ?? null;
        if (
            $start
            && $fav
            && $this->grip['favorite'] !== null
            && ($x = $start[0] + $dx) >= $fav[0]
            && $x <= ($fav[0] + $fav[2])
            && ($y = $start[1] + $dy) >= $fav[1]
            && $y <= ($fav[1] + $fav[3])
        ) {
            if ($this->grip['favorite'] !== $this->firstFavoriteCandidate($id)) {
                $this->cancelDrag();
                return;
            }
            $this->dragX = $x;
            $this->dragY = $y;
            $this->resolvePointerDrop($id, 'ordinary', $x, $y);
            if ($ended) {
                $this->commitPointerDrop($id, 'ordinary');
            }
            return;
        }
        if ($this->dropTargetSection === 'favorite') {
            $this->dropTargetSection = $this->dropIndex = $this->dropIndicatorId = null;
        }
        // Translation is in window coordinates. The original press in the
        // source's current coordinates also tracks movement under a still finger.
        $dy += $originY - $this->grip['originY'];
        if ($pinned) {
            $dy += $this->grip['originY'] - (self::SIDEBAR_ROW_HEIGHT / 2); // measure the landing from the source row's center
        }
        $stride = self::ROW_PITCH;
        $steps = (int) round($dy / $stride);
        $target = $this->grip['index'] + $steps;
        $key = $this->grip['keys'][$target] ?? null;
        $valid = $steps !== 0 && $key !== null && $dx <= 34 && $dx >= (34 - $this->sidebarWidth);
        $source = $pinned ? $this->saved->items[$id]->kind ?? null : 'ordinary';
        if (
            $source === null
            || $valid
            && $source === BrowserSavedItems::FOLDER
            && in_array($id, $this->saved->folderChain($key) ?? [], true)
        ) {
            $valid = false; // a folder cannot enter its own subtree
        }
        // The middle half accepts a pin or an entire folder. The line
        // below an expanded header belongs to its first child level.
        $into =
            $valid
            && $pinned
            && ($this->saved->items[$key]->kind ?? null) === BrowserSavedItems::FOLDER
            && abs($dy - ($steps * $stride)) <= 11;
        $depths = $this->grip['depths'];
        $depth = $depths[$target] ?? 0;
        if ($into || $steps > 0 && ($depths[$target + 1] ?? 0) > $depth) {
            ++$depth;
        }
        if (($depth + $this->grip['height']) > BrowserSavedItems::MAX_FOLDER_DEPTH) {
            $valid = $into = false;
        }
        $this->dropDepth = $valid ? $depth : 0;
        $this->dropTargetFolderId = $into ? $key : null;
        if (!$ended) {
            if (($input = $this->window?->runtime?->input) !== null && $input->mouseDown) {
                $this->dragX = $input->mouseX;
                $this->dragY = $input->mouseY;
            }
            $this->dropLineY = $valid && !$into
                ? $this->dragY - $dy + (($steps + ($steps > 0 ? 0.5 : -0.5)) * $stride)
                : null;
            return;
        }
        if (!$valid) {
            $this->cancelDrag();
            return;
        }
        if ($into) {
            $this->dropTargetSection = 'folder';
            $this->commitPointerDrop($id, $source);
            return;
        }
        $this->dropTargetSection = $pinned ? 'pinned' : 'ordinary';
        $this->dropIndex = $target;
        $this->dropPlacement = $steps > 0 ? 'after' : 'before';
        $this->dropIndexInOutline(
            $rows,
            $pinned
                ? $this->saved->pinnedOutline($this->spaces->selection)
                : $this->ordinaryOutline(),
        );
        $this->commitPointerDrop($id, $source);
    }

    public function dragOrdinaryTab(string $id, float $dy, ?float $grabX = null, ?float $grabY = null): void
    {
        if ($this->closed || !is_finite($dy) || !isset($this->tabs->items[$id])) {
            return;
        }
        $this->draggingRowId = $id;
        $tabRow = $this->tabs->items[$id];
        $this->updateDragPointer($this->tabLabel($tabRow), $tabRow['favicon'], 'globe', $grabX, $grabY);
        if (
            $this->window?->runtime !== null
            && $this->resolvePointerDrop($id, 'ordinary', $this->dragX, $this->dragY)
        ) {
            $this->tickDropHaptic();
            return;
        }
        $this->dropTargetFolderId = $this->dropIndicatorId = null;
        $this->dropIndicatorSide = '';
        $tabs = $this->visibleTabs();
        $idx = array_find_key($tabs, static fn(array $r) => $r['id'] === $id);
        if ($idx === null) {
            $this->dropTargetSection = null;
            return;
        }
        $steps = (int) round($dy / self::ROW_PITCH);
        if (
            !$this->isPrivate()
            && ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank'
            && ($idx + $steps) < -1
            && $dy <= -56.0
        ) {
            $outline = $this->saved->pinnedOutline($this->spaces->selection);
            $above = abs($idx + $steps) - 2;
            if ($above >= (count($outline) + 1)) {
                $this->dropTargetSection = 'favorite';
                return;
            }
            $pinIdx = count($outline) - 1 - $above;
            if (
                $pinIdx >= 0
                && $pinIdx < count($outline)
                && $outline[$pinIdx]['row']->kind === BrowserSavedItems::FOLDER
            ) {
                $this->dropTargetSection = 'folder';
                $this->dropTargetFolderId = $outline[$pinIdx]['row']->savedId;
            } else {
                $this->dropTargetSection = 'pinned';
            }
            return;
        }
        $this->dropTargetSection = 'ordinary';
        if (count($tabs) > 1 && $steps !== 0) {
            $target = max(0, min(count($tabs) - 1, $idx + $steps));
            if ($target !== $idx) {
                $this->dropIndicatorId = $tabs[$target]['id'];
                $this->dropIndicatorSide = $steps > 0 ? 'after' : 'before';
            }
        }
    }

    public function reorderOrdinaryTab(string $id, float $dy): void
    {
        if ($this->window?->runtime !== null && $this->dropTargetSection !== null) {
            $this->commitPointerDrop($id, 'ordinary');
            return;
        }
        $targetSec = $this->dropTargetSection;
        $this->clearDragIndicators();
        if ($this->closed || !is_finite($dy) || !isset($this->tabs->items[$id])) {
            return;
        }
        $tabs = $this->visibleTabs();
        $idx = array_find_key($tabs, static fn(array $r) => $r['id'] === $id);
        if ($idx === null) {
            return;
        }
        $steps = (int) round($dy / self::ROW_PITCH);
        // Cross-section drag: upward into Favorites, Folder, or Pinned section.
        if (
            !$this->isPrivate()
            && ($idx + $steps) < -1
            && $dy <= -56.0
            && ($this->tabs->items[$id]['url'] ?? 'about:blank') !== 'about:blank'
        ) {
            $outline = $this->saved->pinnedOutline($this->spaces->selection);
            $above = abs($idx + $steps) - 2;
            if ($targetSec === 'favorite' || $above >= (count($outline) + 1)) {
                $this->pinTab($id, BrowserSavedItems::FAVORITE);
                return;
            }
            $pinIdx = count($outline) - 1 - $above;
            if (
                $pinIdx >= 0
                && $pinIdx < count($outline)
                && $outline[$pinIdx]['row']->kind === BrowserSavedItems::FOLDER
            ) {
                $this->pinTab($id, BrowserSavedItems::PINNED, $outline[$pinIdx]['row']->savedId);
            } else {
                $this->pinTab($id, BrowserSavedItems::PINNED);
            }
            return;
        }
        if (count($tabs) <= 1 || $steps === 0) {
            return;
        }
        $target = max(0, min(count($tabs) - 1, $idx + $steps));
        if ($target === $idx) {
            return;
        }
        $others = array_values(array_filter($tabs, static fn(array $r) => $r['id'] !== $id));
        $afterId = $target === 0 ? null : $others[$target - 1]['id'];
        $this->tabs->reorder($id, $afterId);
        $this->persistSession();
    }
}
