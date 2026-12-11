<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor, SortOrder};
use MyPHP\Plugins\Chromium\Profile;
use RuntimeException;

/** Bounded persistent download history for regular windows. */
final class BrowserDownloadHistory
{
    public const MAX_ENTRIES = 200;
    public const STATUSES = ['completed', 'canceled', 'interrupted'];
    /** @var array<string,BrowserDownloadRecord> keyed by recordId */
    public array $items = [];

    public function __construct(private readonly ModelContext $context) { $this->reload(); }

    public function reload(): void
    {
        $items = [];
        foreach ($this->context->fetch(new FetchDescriptor(BrowserDownloadRecord::class, sortBy: [new SortDescriptor('finishedAt', SortOrder::reverse)])) as $row) {
            if (!Profile::validId($row->recordId) || !in_array($row->status, self::STATUSES, true) || $row->size < 0) {
                throw new RuntimeException('Invalid saved download history entry');
            }
            $items[$row->recordId] = $row;
        }
        $this->items = $items;
    }

    private function save(): void { try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; } }

    public function record(string $name, string $path, int $size, string $status, bool $quarantined): string
    {
        if (!in_array($status, self::STATUSES, true)) { throw new \InvalidArgumentException('Invalid download status'); }
        $row = new BrowserDownloadRecord(
            Profile::newId(),
            trim($name) === '' ? 'Download' : mb_substr($name, 0, 256),
            mb_substr($path, 0, 2048),
            max(0, $size),
            $status,
            $quarantined,
            (int)(microtime(true) * 1000),
        );
        $this->context->insert($row);
        $this->items = [$row->recordId => $row] + $this->items;
        if (count($this->items) > self::MAX_ENTRIES) {
            foreach (array_slice($this->items, self::MAX_ENTRIES, preserve_keys: true) as $id => $old) {
                $this->context->delete($old);
                unset($this->items[$id]);
            }
        }
        $this->save();
        return $row->recordId;
    }

    /** @return list<BrowserDownloadRecord> */
    public function ordered(): array
    {
        $rows = array_values($this->items);
        usort($rows, static fn(BrowserDownloadRecord $a, BrowserDownloadRecord $b) => $b->finishedAt <=> $a->finishedAt ?: ($a->recordId <=> $b->recordId));
        return $rows;
    }

    public function remove(string $recordId): void
    {
        $row = $this->items[$recordId] ?? null;
        if ($row === null) { return; }
        $this->context->delete($row);
        $this->save();
        unset($this->items[$recordId]);
    }

    public function clear(int $sinceTs = 0): void
    {
        if ($this->items === []) { return; }
        $changed = false;
        foreach ($this->items as $id => $row) {
            if ($sinceTs <= 0 || $row->finishedAt >= $sinceTs) {
                $this->context->delete($row);
                unset($this->items[$id]);
                $changed = true;
            }
        }
        if ($changed) { $this->save(); }
    }
}
