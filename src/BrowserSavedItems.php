<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor};
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\Plugins\Sqlite\Blob;
use RuntimeException;

/** Favorites, pinned destinations and nested folders belong to a space, not a renderer. */
final class BrowserSavedItems
{
    public const FAVORITE = 'favorite', PINNED = 'pinned', FOLDER = 'folder';
    public const MAX_FOLDER_DEPTH = 5;
    /** @var array<string,BrowserSavedRecord> */
    public array $items = [];

    public function __construct(private readonly ModelContext $context) { $this->reload(); }
    public function reload(): void
    {
        $items = [];
        $spaces = array_column($this->context->fetch(new FetchDescriptor(BrowserSpaceRecord::class)), 'spaceId');
        foreach ($this->context->fetch(new FetchDescriptor(BrowserSavedRecord::class, sortBy: [new SortDescriptor('position')])) as $row) {
            if (!Profile::validId($row->savedId) || !in_array($row->spaceId, $spaces, true) || !in_array($row->kind, [self::FAVORITE, self::PINNED, self::FOLDER], true)
                || $row->position < 0 || ($row->kind !== self::FOLDER && NavigationInput::url($row->url) === 'about:blank')
                || ($row->kind === self::FAVORITE && $row->parentId !== null)) { throw new RuntimeException('Invalid saved browser destination'); }
            $items[$row->savedId] = $row;
        }
        $this->items = $items;
        foreach ($this->items as $row) {
            if ($row->parentId !== null && $this->folderChain($row->savedId) === null) { throw new RuntimeException('Invalid saved folder parent or cycle'); }
            if ($this->folderDepth($row->savedId) + ($row->kind === self::FOLDER ? 1 : 0) > self::MAX_FOLDER_DEPTH) { throw new RuntimeException('Saved folder nesting exceeds maximum depth'); }
        }
    }
    public function get(string $id): BrowserSavedRecord { return $this->items[$id] ?? throw new RuntimeException('Unknown saved destination'); }
    /** @return list<BrowserSavedRecord> */
    public function inSpace(string $space, string $kind): array
    {
        if ($kind === self::FAVORITE) { return $this->children($space, null, [self::FAVORITE]); }
        if ($kind === self::PINNED) { return $this->children($space, null, [self::PINNED, self::FOLDER]); }
        return $this->children($space, null, [$kind]);
    }
    /** @param list<string> $kinds @return list<BrowserSavedRecord> */
    public function children(string $space, ?string $parentId = null, array $kinds = [self::PINNED, self::FOLDER]): array
    {
        $items = array_values(array_filter($this->items, static fn(BrowserSavedRecord $r) => $r->spaceId === $space && $r->parentId === $parentId && in_array($r->kind, $kinds, true)));
        usort($items, static fn(BrowserSavedRecord $a, BrowserSavedRecord $b) => $a->position <=> $b->position ?: ($a->savedId <=> $b->savedId));
        return $items;
    }
    /** @return ?list<string> ancestor folder IDs from nearest parent up to root, or null on invalid parent/cycle */
    public function folderChain(string $id): ?array
    {
        if (!isset($this->items[$id])) { return null; }
        $chain = []; $seen = [$id => true]; $cur = $this->items[$id]->parentId;
        while ($cur !== null) {
            $parent = $this->items[$cur] ?? null;
            if ($parent === null || $parent->kind !== self::FOLDER || $parent->spaceId !== $this->items[$id]->spaceId || isset($seen[$cur])) { return null; }
            $seen[$cur] = true; $chain[] = $cur; $cur = $parent->parentId;
        }
        return $chain;
    }
    public function folderDepth(string $id): int { return count($this->folderChain($id) ?? []); }
    public function folderHeight(string $id): int
    {
        $row = $this->items[$id] ?? null;
        if ($row === null || $row->kind !== self::FOLDER) { return 0; }
        $max = 0;
        foreach ($this->children($row->spaceId, $id) as $child) {
            if ($child->kind === self::FOLDER) { $max = max($max, $this->folderHeight($child->savedId)); }
        }
        return 1 + $max;
    }
    /** @return list<string> $id and all descendant IDs, parents before children */
    public function subtree(string $id): array
    {
        $row = $this->items[$id] ?? null;
        if ($row === null) { return []; }
        $out = [$id];
        if ($row->kind === self::FOLDER) {
            foreach ($this->children($row->spaceId, $id) as $child) {
                array_push($out, ...$this->subtree($child->savedId));
            }
        }
        return $out;
    }
    /** @return list<array{row:BrowserSavedRecord,depth:int,open:bool,count:int}> Flattened pinned outline rows in display order */
    public function pinnedOutline(string $space): array
    {
        $out = [];
        $walk = function (?string $parentId, int $depth) use (&$walk, &$out, $space): void {
            foreach ($this->children($space, $parentId) as $row) {
                if ($row->kind === self::FOLDER) {
                    $kids = $this->children($space, $row->savedId);
                    $out[] = ['row' => $row, 'depth' => $depth, 'open' => $row->open, 'count' => count($kids)];
                    if ($row->open) { $walk($row->savedId, $depth + 1); }
                } else {
                    $out[] = ['row' => $row, 'depth' => $depth, 'open' => false, 'count' => 0];
                }
            }
        };
        $walk(null, 0);
        return $out;
    }
    /** @return list<array{row:BrowserSavedRecord,depth:int}> All folders in $space in tree order */
    public function foldersInSpace(string $space): array
    {
        $out = [];
        $walk = function (?string $parentId, int $depth) use (&$walk, &$out, $space): void {
            foreach ($this->children($space, $parentId) as $row) {
                if ($row->kind === self::FOLDER) {
                    $out[] = ['row' => $row, 'depth' => $depth];
                    $walk($row->savedId, $depth + 1);
                }
            }
        };
        $walk(null, 0);
        return $out;
    }
    public function validateParent(string $space, ?string $parentId, bool $isFolder, ?string $movingId = null): void
    {
        if ($this->context->fetchCount(new FetchDescriptor(BrowserSpaceRecord::class,
                predicate: fn(BrowserSpaceRecord $row) => $row->spaceId === $space)) !== 1) { throw new RuntimeException('Invalid saved destination owner'); }
        if ($parentId === null) { return; }
        $host = $this->items[$parentId] ?? null;
        if ($host === null || $host->kind !== self::FOLDER || $host->spaceId !== $space) { throw new RuntimeException('Invalid parent folder.'); }
        $chain = $this->folderChain($parentId) ?? throw new RuntimeException('Invalid folder hierarchy.');
        if ($movingId !== null && ($movingId === $parentId || in_array($movingId, $chain, true))) { throw new RuntimeException('Cannot move a folder inside itself.'); }
        $depth = count($chain) + 1;
        $height = $movingId !== null ? $this->folderHeight($movingId) : ($isFolder ? 1 : 0);
        if ($depth + $height > self::MAX_FOLDER_DEPTH) { throw new RuntimeException('Folder nesting cannot exceed ' . self::MAX_FOLDER_DEPTH . ' levels.'); }
    }
    private function save(): void { try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; } }
    private function nextPosition(string $space, string $kind, ?string $parentId = null): int
    {
        $rows = $kind === self::FAVORITE ? $this->children($space, null, [self::FAVORITE]) : $this->children($space, $parentId, [self::PINNED, self::FOLDER]);
        return $rows === [] ? 0 : array_last($rows)->position + 1;
    }
    /** Places $target into ($space, $parentId, $kinds) directly after $afterId (null = first, true = append). */
    private function resequence(string $space, ?string $parentId, array $kinds, BrowserSavedRecord $target, string|bool|null $afterId): void
    {
        $siblings = array_values(array_filter($this->children($space, $parentId, $kinds), static fn(BrowserSavedRecord $r) => $r->savedId !== $target->savedId));
        if ($afterId === true) {
            $siblings[] = $target;
        } elseif ($afterId === null) {
            array_unshift($siblings, $target);
        } else {
            $idx = array_find_key($siblings, static fn(BrowserSavedRecord $r) => $r->savedId === $afterId);
            if ($idx === null) { $siblings[] = $target; }
            else { array_splice($siblings, $idx + 1, 0, [$target]); }
        }
        foreach ($siblings as $pos => $row) { $row->position = $pos; }
    }
    private static function png(?string $bytes): ?Blob
    {
        return $bytes !== null && strlen($bytes) <= 131072 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? new Blob($bytes) : null;
    }
    public function create(string $space, string $kind, string $url, string $title, ?string $png = null, ?string $parentId = null, string|bool|null $afterId = true): string
    {
        if (!in_array($kind, [self::FAVORITE, self::PINNED], true)) { throw new RuntimeException('Invalid saved destination owner'); }
        if ($kind === self::FAVORITE && $parentId !== null) { throw new RuntimeException('Favorites cannot be placed inside folders.'); }
        $this->validateParent($space, $parentId, false);
        $url = NavigationInput::url($url);
        if ($url === 'about:blank') { throw new RuntimeException('Open a website before pinning it.'); }
        $title = trim($title) === '' ? $url : mb_substr($title, 0, 512);
        $row = new BrowserSavedRecord(Profile::newId(), $space, $kind, $url, $title, $this->nextPosition($space, $kind, $parentId), $parentId);
        $row->favicon = self::png($png);
        $this->context->insert($row);
        $this->items[$row->savedId] = $row;
        if ($afterId !== true) {
            $this->resequence($space, $parentId, $kind === self::FAVORITE ? [self::FAVORITE] : [self::PINNED, self::FOLDER], $row, $afterId);
        }
        $this->save();
        return $row->savedId;
    }
    public function createFolder(string $space, string $title = 'New Folder', ?string $parentId = null, string|bool|null $afterId = true): string
    {
        $this->validateParent($space, $parentId, true);
        $title = self::validatedFolderTitle($title);
        $row = new BrowserSavedRecord(Profile::newId(), $space, self::FOLDER, '', $title, $this->nextPosition($space, self::FOLDER, $parentId), $parentId, true);
        $this->context->insert($row);
        $this->items[$row->savedId] = $row;
        if ($afterId !== true) { $this->resequence($space, $parentId, [self::PINNED, self::FOLDER], $row, $afterId); }
        if ($parentId !== null && isset($this->items[$parentId])) { $this->items[$parentId]->open = true; }
        $this->save();
        return $row->savedId;
    }
    public static function validatedFolderTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '' || preg_match('//u', $title) !== 1 || mb_strlen($title) > 64 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new \InvalidArgumentException('Enter a folder name of 1–64 characters.');
        }
        return $title;
    }
    public function renameFolder(string $id, string $title): void
    {
        $row = $this->get($id);
        if ($row->kind !== self::FOLDER) { throw new RuntimeException('Not a folder.'); }
        $row->title = self::validatedFolderTitle($title);
        $this->save();
    }
    public function rename(string $id, string $title): void
    {
        $row = $this->get($id);
        $row->title = $row->kind === self::FOLDER ? self::validatedFolderTitle($title) : (trim($title) === '' ? $row->url : mb_substr(trim($title), 0, 512));
        $this->save();
    }
    public function toggleFolder(string $id, ?bool $open = null): bool
    {
        $row = $this->get($id);
        if ($row->kind !== self::FOLDER) { throw new RuntimeException('Not a folder.'); }
        $row->open = $open ?? !$row->open;
        $this->save();
        return $row->open;
    }
    public function setAllFoldersOpen(string $space, bool $open): void
    {
        $changed = false;
        foreach ($this->items as $row) {
            if ($row->spaceId === $space && $row->kind === self::FOLDER && $row->open !== $open) {
                $row->open = $open; $changed = true;
            }
        }
        if ($changed) { $this->save(); }
    }
    public function alphabetizeFolder(string $folderId): void
    {
        $folder = $this->get($folderId);
        if ($folder->kind !== self::FOLDER) { throw new RuntimeException('Not a folder.'); }
        $kids = $this->children($folder->spaceId, $folderId);
        usort($kids, static function (BrowserSavedRecord $a, BrowserSavedRecord $b): int {
            if (($a->kind === self::FOLDER) !== ($b->kind === self::FOLDER)) {
                return $a->kind === self::FOLDER ? -1 : 1;
            }
            return strcasecmp($a->title, $b->title) ?: ($a->position <=> $b->position);
        });
        foreach ($kids as $pos => $row) { $row->position = $pos; }
        $this->save();
    }
    public function move(string $id, string $kind, ?string $parentId = null, string|bool|null $afterId = true): void
    {
        if (!in_array($kind, [self::FAVORITE, self::PINNED, self::FOLDER], true)) { throw new RuntimeException('Invalid saved destination kind'); }
        $row = $this->get($id);
        if ($row->kind === self::FOLDER && $kind !== self::FOLDER) { throw new RuntimeException('Folders cannot be converted to tabs or favorites.'); }
        if ($row->kind !== self::FOLDER && $kind === self::FOLDER) { throw new RuntimeException('Tabs cannot be converted to folders.'); }
        if ($kind === self::FAVORITE) { $parentId = null; }
        $this->validateParent($row->spaceId, $parentId, $row->kind === self::FOLDER, $id);
        $oldParent = $row->parentId; $oldKind = $row->kind;
        $row->parentId = $parentId; $row->kind = $kind;
        $kinds = $kind === self::FAVORITE ? [self::FAVORITE] : [self::PINNED, self::FOLDER];
        $this->resequence($row->spaceId, $parentId, $kinds, $row, $afterId);
        if ($oldParent !== $parentId || ($oldKind === self::FAVORITE) !== ($kind === self::FAVORITE)) {
            $oldKinds = $oldKind === self::FAVORITE ? [self::FAVORITE] : [self::PINNED, self::FOLDER];
            foreach ($this->children($row->spaceId, $oldParent, $oldKinds) as $pos => $sib) { $sib->position = $pos; }
        }
        $this->save();
    }
    public function setFavicon(string $id, string $png): void
    {
        $row = $this->get($id); $blob = self::png($png);
        if ($row->kind === self::FOLDER || $blob === null || $row->favicon?->bytes === $png) { return; }
        $row->favicon = $blob; $this->save();
    }
    /** @return list<string> removed saved IDs (including subtree if folder) */
    public function remove(string $id): array
    {
        $this->get($id);
        $ids = array_reverse($this->subtree($id));
        foreach ($ids as $rid) {
            if (isset($this->items[$rid])) {
                $this->context->delete($this->items[$rid]);
                unset($this->items[$rid]);
            }
        }
        $this->save();
        return $ids;
    }
}
