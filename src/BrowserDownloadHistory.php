<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor, SortOrder};
use RuntimeException;

/** Bounded persistent download history for regular windows. */
final class BrowserDownloadHistory
{
    public const MAX_ENTRIES = 200;
    public const STATUSES = ['completed', 'canceled', 'interrupted'];

    /** @var array<string,BrowserDownloadRecord> keyed by recordId */
    public array $items = [];
    public int $revision = 0;

    public function __construct(
        private readonly ModelContext $context,
    ) {
        $this->reload();
    }

    public function reload(): void
    {
        $items = [];
        foreach ($this->context->fetch(
            new FetchDescriptor(
                BrowserDownloadRecord::class,
                sortBy: [new SortDescriptor(
                    'finishedAt',
                    SortOrder::reverse,
                )],
                fetchLimit: self::MAX_ENTRIES,
            ),
        ) as $row) {
            if (!BrowserId::valid($row->recordId) || !in_array($row->status, self::STATUSES, true) || $row->size < 0) {
                throw new RuntimeException('Invalid saved download history entry');
            }
            $items[$row->recordId] = $row;
        }
        $this->items = $items;
        ++$this->revision;
    }

    private function save(): void
    {
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** $url is where the file came from; $startedAt when the download started, in milliseconds since the epoch; $profile the profile it belongs to. */
    public function record(
        string $name,
        string $path,
        int $size,
        string $status,
        bool $quarantined,
        string $url,
        int $startedAt,
        string $profile,
    ): string {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid download status');
        }
        $row = new BrowserDownloadRecord(
            BrowserId::make(),
            trim($name) === '' ? 'Download' : mb_substr($name, 0, 256),
            mb_substr($path, 0, 2048),
            max(0, $size),
            $status,
            $quarantined,
            (int) (microtime(true) * 1000),
        );
        $row->url = mb_substr(self::strippingQuery($url), 0, 2048);
        $row->startedAt = max(0, $startedAt);
        $row->profileId = $profile;
        $this->context->insert($row);
        $next = [$row->recordId => $row] + $this->items;
        if (count($next) > self::MAX_ENTRIES) {
            $this->context->delete(array_pop($next));
        }
        $this->save();
        $this->items = $next;
        ++$this->revision;
        return $row->recordId;
    }

    /**
     * DownloadHistoryStore.strippingQuery. $url without its query, fragment, user and password, which can carry a
     * token of the download; a URL that does not parse is kept as it is.
     */
    public static function strippingQuery(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return $url;
        }
        return (
            $parts['scheme']
            . '://'
            . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '')
        );
    }

    /** @return list<BrowserDownloadRecord> */
    public function ordered(): array
    {
        $rows = array_values($this->items);
        usort(
            $rows,
            static fn(BrowserDownloadRecord $a, BrowserDownloadRecord $b) => (
                $b->finishedAt <=> $a->finishedAt ?: $a->recordId <=> $b->recordId
            ),
        );
        return $rows;
    }

    public function remove(string $recordId): void
    {
        $row = $this->items[$recordId] ?? null;
        if ($row === null) {
            return;
        }
        $this->context->delete($row);
        $this->save();
        unset($this->items[$recordId]);
        ++$this->revision;
    }

    public function clear(int $sinceTs = 0): void
    {
        if ($this->items === []) {
            return;
        }
        $next = $this->items;
        foreach ($this->items as $id => $row) {
            if ($sinceTs <= 0 || $row->finishedAt >= $sinceTs) {
                $this->context->delete($row);
                unset($next[$id]);
            }
        }
        if (count($next) !== count($this->items)) {
            $this->save();
            $this->items = $next;
            ++$this->revision;
        }
    }
}
