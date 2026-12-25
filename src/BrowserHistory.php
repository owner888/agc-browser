<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor, SortOrder};
use RuntimeException;

/** Per-profile local browsing history; bounded and strictly isolated across profiles. */
final class BrowserHistory
{
    public const MAX_PER_PROFILE = 50000;

    /** @var array<string,BrowserHistoryRecord> keyed by entryId */
    public array $items = [];
    /** Monotonic counter incremented on every mutation so views can cache derived groupings safely. */
    public int $revision = 0;

    public function __construct(
        private readonly ModelContext $context,
        private readonly int $capacity = self::MAX_PER_PROFILE,
    ) {
        $this->reload();
    }

    public function reload(): void
    {
        $items = [];
        foreach ($this->context->fetch(new FetchDescriptor(BrowserHistoryRecord::class, sortBy: [new SortDescriptor(
            'lastVisited',
            SortOrder::reverse,
        )])) as $row) {
            if (
                !BrowserId::valid($row->entryId)
                || $row->profileId !== null && !BrowserId::valid($row->profileId)
                || $row->visitCount < 1
            ) {
                throw new RuntimeException('Invalid saved browser history entry');
            }
            try {
                if (NavigationInput::url($row->url) === 'about:blank') {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $items[$row->entryId] = $row;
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

    public function recordVisit(?string $profileId, string $url, string $title = '', ?int $nowMs = null): ?string
    {
        try {
            $url = NavigationInput::url($url);
        } catch (\Throwable) {
            return null;
        }
        if ($url === 'about:blank') {
            return null;
        }
        $cleanTitle = trim($title);
        $now = $nowMs ?? (int) (microtime(true) * 1000);
        $row = $this->byURL($profileId, $url);
        if ($row !== null) {
            $row->visitCount++;
            $row->lastVisited = $now;
            if ($cleanTitle !== '' && $cleanTitle !== $url) {
                $row->title = mb_substr($cleanTitle, 0, 512);
            }
            $this->save();
            ++$this->revision;
            return $row->entryId;
        }
        $row = new BrowserHistoryRecord(
            BrowserId::make(),
            $profileId,
            $url,
            $cleanTitle !== '' ? mb_substr($cleanTitle, 0, 512) : $url,
            1,
            $now,
        );
        $this->context->insert($row);
        $this->items[$row->entryId] = $row;
        $this->prune($profileId);
        $this->save();
        ++$this->revision;
        return $row->entryId;
    }

    /** Merge imported summaries without manufacturing new visits or making older entries look recent.
     * @param list<array{url:string,title:string,visits:int,visitedAt:int}> $entries */
    public function importSummaries(?string $profileId, array $entries): int
    {
        $changed = [];
        foreach ($entries as $entry) {
            $url = $entry['url']; // BrowserImporter has already validated and deduplicated these URLs.
            $row =
                $this->context->fetch(new FetchDescriptor(
                    BrowserHistoryRecord::class,
                    predicate: fn(BrowserHistoryRecord $r) => $r->profileId === $profileId && $r->url === $url,
                    fetchLimit: 1,
                    includePendingChanges: false,
                ))[0] ?? null;
            $title = $entry['title'];
            if ($row === null) {
                $row = new BrowserHistoryRecord(
                    BrowserId::make(),
                    $profileId,
                    $url,
                    $title !== '' ? $title : $url,
                    $entry['visits'],
                    $entry['visitedAt'],
                );
                $this->context->insert($row);
            } else {
                if ($row->lastVisited >= $entry['visitedAt']) {
                    continue;
                }
                $row->lastVisited = $entry['visitedAt'];
                $row->visitCount = max($row->visitCount, $entry['visits']);
                if ($title !== '') {
                    $row->title = $title;
                }
            }
            $changed[$row->entryId] = $row;
        }
        if ($changed === []) {
            return 0;
        }
        $this->save();
        $this->items = $changed + $this->items;
        $overflow = $this->context->fetch(new FetchDescriptor(
            BrowserHistoryRecord::class,
            predicate: fn(BrowserHistoryRecord $r) => $r->profileId === $profileId,
            sortBy: [new SortDescriptor('lastVisited', SortOrder::reverse), new SortDescriptor('entryId')],
            fetchOffset: $this->capacity,
        ));
        foreach ($overflow as $row) {
            $this->context->delete($row);
            unset($changed[$row->entryId]);
        }
        if ($overflow !== []) {
            $this->save();
            foreach ($overflow as $row) {
                unset($this->items[$row->entryId]);
            }
        }
        return count($changed);
    }

    public function updateTitle(?string $profileId, string $url, string $title): void
    {
        $title = trim($title);
        if ($title === '' || $title === 'about:blank') {
            return;
        }
        $row = $this->byURL($profileId, $url);
        $short = mb_substr($title, 0, 512);
        if ($row !== null && $row->title !== $short) {
            $row->title = $short;
            $this->save();
            ++$this->revision;
        }
    }

    private function byURL(?string $profileId, string $url): ?BrowserHistoryRecord
    {
        return (
            $this->context->fetch(new FetchDescriptor(
                BrowserHistoryRecord::class,
                predicate: fn(BrowserHistoryRecord $r) => $r->profileId === $profileId && $r->url === $url,
                fetchLimit: 1,
                includePendingChanges: false,
            ))[0] ?? null
        );
    }

    /**
     * @return list<BrowserHistoryRecord> newest-first, pushed down to SQLite via FetchDescriptor + Index. $sinceMs
     * limits an empty query to visits at or after that time (the Library's Today / This week / This month filters);
     * a query with words ignores it.
     */
    public function search(?string $profileId, string $query = '', int $limit = 50, int $sinceMs = 0): array
    {
        $words = array_values(array_filter(
            preg_split('/\s+/u', trim($query)) ?: [],
            static fn(string $w) => $w !== '',
        ));
        $cap = max(1, $limit);
        if ($words === []) {
            return $this->context->fetch(new FetchDescriptor(
                BrowserHistoryRecord::class,
                predicate: fn(BrowserHistoryRecord $r) => $r->profileId === $profileId && $r->lastVisited >= $sinceMs,
                sortBy: [new SortDescriptor('lastVisited', SortOrder::reverse), new SortDescriptor('entryId')],
                fetchLimit: $cap,
            ));
        }
        $w0 = mb_strtolower($words[0]);
        $w1 = isset($words[1]) ? mb_strtolower($words[1]) : null;
        $w2 = isset($words[2]) ? mb_strtolower($words[2]) : null;
        $predicate = match (true) {
            $w2 !== null => fn(BrowserHistoryRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
                && (str_contains(strtolower($r->title), $w1) || str_contains(strtolower($r->url), $w1))
                && (str_contains(strtolower($r->title), $w2) || str_contains(strtolower($r->url), $w2))
            ),
            $w1 !== null => fn(BrowserHistoryRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
                && (str_contains(strtolower($r->title), $w1) || str_contains(strtolower($r->url), $w1))
            ),
            default => fn(BrowserHistoryRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
            ),
        };
        $candidates = $this->context->fetch(new FetchDescriptor(
            BrowserHistoryRecord::class,
            predicate: $predicate,
            sortBy: [new SortDescriptor('lastVisited', SortOrder::reverse), new SortDescriptor('entryId')],
            fetchLimit: max(200, $cap * 4),
        ));
        $matches = [];
        foreach ($candidates as $row) {
            if (count($words) > 1) {
                $haystack = $row->title . ' ' . $row->url;
                foreach ($words as $w) {
                    if (mb_stripos($haystack, $w) === false) {
                        continue 2;
                    }
                }
            }
            $matches[] = $row;
        }
        usort($matches, static function (BrowserHistoryRecord $a, BrowserHistoryRecord $b) use ($words): int {
            $aTitle = array_all($words, static fn(string $w) => mb_stripos($a->title, $w) !== false);
            $bTitle = array_all($words, static fn(string $w) => mb_stripos($b->title, $w) !== false);
            if ($aTitle !== $bTitle) {
                return $aTitle ? -1 : 1;
            }
            if ($a->visitCount !== $b->visitCount) {
                return $b->visitCount <=> $a->visitCount;
            }
            return $b->lastVisited <=> $a->lastVisited ?: $a->entryId <=> $b->entryId;
        });
        return array_slice($matches, 0, $cap);
    }

    public function delete(string $entryId): void
    {
        $row = $this->items[$entryId] ?? null;
        if ($row === null) {
            return;
        }
        $this->context->delete($row);
        $this->save();
        unset($this->items[$entryId]);
        ++$this->revision;
    }

    /** Removes multiple history entries belonging to $profileId in a single save transaction. @param list<string> $entryIds */
    public function deleteMany(?string $profileId, array $entryIds): int
    {
        $removed = [];
        foreach ($entryIds as $entryId) {
            $row = $this->items[$entryId] ?? null;
            if ($row === null || $row->profileId !== $profileId || isset($removed[$entryId])) {
                continue;
            }
            $this->context->delete($row);
            $removed[$entryId] = true;
        }
        if ($removed === []) {
            return 0;
        }
        $this->save();
        foreach (array_keys($removed) as $entryId) {
            unset($this->items[$entryId]);
        }
        ++$this->revision;
        return count($removed);
    }

    public function clearProfile(?string $profileId, int $sinceTs = 0): void
    {
        $sinceMs = $sinceTs > 0 ? $sinceTs * 1000 : 0;
        $changed = false;
        foreach ($this->items as $id => $row) {
            if ($row->profileId === $profileId && ($sinceMs <= 0 || $row->lastVisited >= $sinceMs)) {
                $this->context->delete($row);
                unset($this->items[$id]);
                $changed = true;
            }
        }
        if ($changed) {
            $this->save();
            ++$this->revision;
        }
    }

    private function prune(?string $profileId): void
    {
        if (count($this->items) <= $this->capacity) {
            return;
        }
        $overflow = $this->context->fetch(new FetchDescriptor(
            BrowserHistoryRecord::class,
            predicate: fn(BrowserHistoryRecord $r) => $r->profileId === $profileId,
            sortBy: [new SortDescriptor('lastVisited', SortOrder::reverse), new SortDescriptor('entryId')],
            fetchOffset: $this->capacity,
        ));
        foreach ($overflow as $old) {
            $this->context->delete($old);
            unset($this->items[$old->entryId]);
        }
    }
}
