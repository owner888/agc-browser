<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\FetchDescriptor;
use MyPHP\Data\ModelContext;
use MyPHP\Data\SortDescriptor;
use MyPHP\Data\SortOrder;
use MyPHP\Plugins\Chromium\Profile;

/** Per-profile tab archive backed by MyPHP Data (ref: Nook ArchiveStore, 30-day retention). */
final class BrowserArchive
{
    public const RETENTION_SECONDS = 30 * 86400;
    public const MAX_ENTRIES = 500;

    /** @var array<string, BrowserArchiveRecord> */
    public array $items = [];

    public function __construct(
        private readonly ModelContext $context,
    ) {
        $this->reload();
    }

    public function reload(): void
    {
        $this->items = [];
        $rows = $this->context->fetch(new FetchDescriptor(BrowserArchiveRecord::class));
        usort($rows, static fn(BrowserArchiveRecord $a, BrowserArchiveRecord $b) => $b->archivedAt <=> $a->archivedAt);
        foreach ($rows as $row) {
            if ($row->archiveId !== '') {
                $this->items[$row->archiveId] = $row;
            }
        }
    }

    public function record(
        ?string $profileId,
        ?string $spaceId,
        string $url,
        string $title = '',
        ?int $now = null,
    ): ?string {
        $url = trim($url);
        if ($url === '' || $url === 'about:blank' || strlen($url) > 4096) {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $ts = $now ?? time();
        $id = Profile::newId();
        $cleanTitle = trim($title) !== '' ? mb_substr(trim($title), 0, 256) : (parse_url($url, PHP_URL_HOST) ?: $url);
        $row = new BrowserArchiveRecord($id, $profileId, $spaceId, $url, $cleanTitle, $ts);
        $this->context->insert($row);
        $this->items = [$id => $row] + $this->items;
        $this->prune($ts);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            $this->reload();
            throw $e;
        }
        return $id;
    }

    private function prune(int $now): void
    {
        $cutoff = $now - self::RETENTION_SECONDS;
        $ordered = array_values($this->items);
        usort(
            $ordered,
            static fn(BrowserArchiveRecord $a, BrowserArchiveRecord $b) => $b->archivedAt <=> $a->archivedAt,
        );
        $kept = 0;
        foreach ($ordered as $row) {
            if ($row->archivedAt < $cutoff || $kept >= self::MAX_ENTRIES) {
                $this->context->delete($row);
                unset($this->items[$row->archiveId]);
                continue;
            }
            ++$kept;
        }
    }

    /** @return list<BrowserArchiveRecord> newest first, pushed down to SQLite via FetchDescriptor + Index */
    public function entries(?string $profileId, string $query = '', int $limit = 200): array
    {
        $words = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(trim($query))) ?: [],
            static fn(string $w) => $w !== '',
        ));
        $cap = max(1, $limit);
        if ($words === []) {
            return $this->context->fetch(new FetchDescriptor(
                BrowserArchiveRecord::class,
                predicate: fn(BrowserArchiveRecord $r) => $r->profileId === $profileId,
                sortBy: [new SortDescriptor('archivedAt', SortOrder::reverse)],
                fetchLimit: $cap,
            ));
        }
        $w0 = $words[0];
        $w1 = $words[1] ?? null;
        $w2 = $words[2] ?? null;
        $predicate = match (true) {
            $w2 !== null => fn(BrowserArchiveRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
                && (str_contains(strtolower($r->title), $w1) || str_contains(strtolower($r->url), $w1))
                && (str_contains(strtolower($r->title), $w2) || str_contains(strtolower($r->url), $w2))
            ),
            $w1 !== null => fn(BrowserArchiveRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
                && (str_contains(strtolower($r->title), $w1) || str_contains(strtolower($r->url), $w1))
            ),
            default => fn(BrowserArchiveRecord $r) => (
                $r->profileId === $profileId
                && (str_contains(strtolower($r->title), $w0) || str_contains(strtolower($r->url), $w0))
            ),
        };
        $rows = $this->context->fetch(new FetchDescriptor(
            BrowserArchiveRecord::class,
            predicate: $predicate,
            sortBy: [new SortDescriptor('archivedAt', SortOrder::reverse)],
            fetchLimit: max(200, $cap * 2),
        ));
        if (count($words) === 1) {
            return array_slice($rows, 0, $cap);
        }
        $out = [];
        foreach ($rows as $row) {
            $hay = mb_strtolower($row->title . ' ' . $row->host() . ' ' . $row->url);
            $matched = true;
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    $matched = false;
                    break;
                }
            }
            if ($matched) {
                $out[] = $row;
                if (count($out) >= $cap) {
                    break;
                }
            }
        }
        return $out;
    }

    public function get(string $archiveId): ?BrowserArchiveRecord
    {
        return $this->items[$archiveId] ?? null;
    }

    public function remove(string $archiveId): void
    {
        $row = $this->items[$archiveId] ?? null;
        if ($row === null) {
            return;
        }
        $this->context->delete($row);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        unset($this->items[$archiveId]);
    }

    public function clearProfile(?string $profileId, int $sinceTs = 0): void
    {
        $changed = false;
        foreach ($this->items as $id => $row) {
            if ($row->profileId === $profileId && ($sinceTs <= 0 || $row->archivedAt >= $sinceTs)) {
                $this->context->delete($row);
                unset($this->items[$id]);
                $changed = true;
            }
        }
        if ($changed) {
            try {
                $this->context->save();
            } catch (\Throwable $e) {
                $this->context->rollback();
                $this->reload();
                throw $e;
            }
        }
    }
}
