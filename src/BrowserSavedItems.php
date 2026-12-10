<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor};
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\Plugins\Sqlite\Blob;
use RuntimeException;

/** Favorites and pinned destinations belong to a space, not a renderer. */
final class BrowserSavedItems
{
    public const FAVORITE = 'favorite', PINNED = 'pinned';
    /** @var array<string,BrowserSavedRecord> */
    public array $items = [];

    public function __construct(private readonly ModelContext $context) { $this->reload(); }
    public function reload(): void
    {
        $items = [];
        $spaces = array_column($this->context->fetch(new FetchDescriptor(BrowserSpaceRecord::class)), 'spaceId');
        foreach ($this->context->fetch(new FetchDescriptor(BrowserSavedRecord::class, sortBy: [new SortDescriptor('position')])) as $row) {
            if (!Profile::validId($row->savedId) || !in_array($row->spaceId, $spaces, true) || !in_array($row->kind, [self::FAVORITE, self::PINNED], true)
                || $row->position < 0 || NavigationInput::url($row->url) === 'about:blank') { throw new RuntimeException('Invalid saved browser destination'); }
            $items[$row->savedId] = $row;
        }
        $this->items = $items;
    }
    public function get(string $id): BrowserSavedRecord { return $this->items[$id] ?? throw new RuntimeException('Unknown saved destination'); }
    /** @return list<BrowserSavedRecord> */
    public function inSpace(string $space, string $kind): array
    {
        $items = array_values(array_filter($this->items, static fn(BrowserSavedRecord $r) => $r->spaceId === $space && $r->kind === $kind));
        usort($items, static fn(BrowserSavedRecord $a, BrowserSavedRecord $b) => $a->position <=> $b->position);
        return $items;
    }
    private function save(): void { try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; } }
    private function nextPosition(string $space, string $kind): int
    {
        $rows = $this->inSpace($space, $kind); return $rows === [] ? 0 : array_last($rows)->position + 1;
    }
    private static function png(?string $bytes): ?Blob
    {
        return $bytes !== null && strlen($bytes) <= 131072 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? new Blob($bytes) : null;
    }
    public function create(string $space, string $kind, string $url, string $title, ?string $png = null): string
    {
        if (!in_array($kind, [self::FAVORITE, self::PINNED], true) || $this->context->fetchCount(new FetchDescriptor(BrowserSpaceRecord::class,
                predicate: fn(BrowserSpaceRecord $row) => $row->spaceId === $space)) !== 1) { throw new RuntimeException('Invalid saved destination owner'); }
        $url = NavigationInput::url($url);
        if ($url === 'about:blank') { throw new RuntimeException('Open a website before pinning it.'); }
        $title = trim($title) === '' ? $url : mb_substr($title, 0, 512);
        $row = new BrowserSavedRecord(Profile::newId(), $space, $kind, $url, $title, $this->nextPosition($space, $kind));
        $row->favicon = self::png($png);
        $this->context->insert($row); $this->save(); $this->items[$row->savedId] = $row;
        return $row->savedId;
    }
    public function move(string $id, string $kind): void
    {
        if (!in_array($kind, [self::FAVORITE, self::PINNED], true)) { throw new RuntimeException('Invalid saved destination kind'); }
        $row = $this->get($id); if ($row->kind === $kind) { return; }
        $row->position = $this->nextPosition($row->spaceId, $kind); $row->kind = $kind; $this->save();
    }
    public function setFavicon(string $id, string $png): void
    {
        $row = $this->get($id); $blob = self::png($png);
        if ($blob === null || $row->favicon?->bytes === $png) { return; }
        $row->favicon = $blob; $this->save();
    }
    public function remove(string $id): void
    {
        $row = $this->get($id); $this->context->delete($row); $this->save(); unset($this->items[$id]);
    }
}
