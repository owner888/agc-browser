<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor, SortOrder};
use MyPHP\Plugins\Chromium\Profile;
use RuntimeException;

/** Per-profile local browsing history; bounded and strictly isolated across profiles. */
final class BrowserHistory
{
    public const MAX_PER_PROFILE = 2000;
    /** @var array<string,BrowserHistoryRecord> keyed by entryId */
    public array $items = [];

    public function __construct(private readonly ModelContext $context) { $this->reload(); }

    public function reload(): void
    {
        $items = [];
        foreach ($this->context->fetch(new FetchDescriptor(BrowserHistoryRecord::class, sortBy: [new SortDescriptor('lastVisited', SortOrder::reverse)])) as $row) {
            if (!Profile::validId($row->entryId) || ($row->profileId !== null && !Profile::validId($row->profileId)) || $row->visitCount < 1) {
                throw new RuntimeException('Invalid saved browser history entry');
            }
            try { if (NavigationInput::url($row->url) === 'about:blank') { continue; } } catch (\Throwable) { continue; }
            $items[$row->entryId] = $row;
        }
        $this->items = $items;
    }

    private function save(): void { try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; } }

    public function recordVisit(?string $profileId, string $url, string $title = '', ?int $nowMs = null): ?string
    {
        try { $url = NavigationInput::url($url); } catch (\Throwable) { return null; }
        if ($url === 'about:blank') { return null; }
        $cleanTitle = trim($title);
        $now = $nowMs ?? (int)(microtime(true) * 1000);
        foreach ($this->items as $row) {
            if ($row->profileId === $profileId && $row->url === $url) {
                $row->visitCount++;
                $row->lastVisited = $now;
                if ($cleanTitle !== '' && $cleanTitle !== $url) { $row->title = mb_substr($cleanTitle, 0, 512); }
                $this->save();
                return $row->entryId;
            }
        }
        $row = new BrowserHistoryRecord(Profile::newId(), $profileId, $url, $cleanTitle !== '' ? mb_substr($cleanTitle, 0, 512) : $url, 1, $now);
        $this->context->insert($row);
        $this->items[$row->entryId] = $row;
        $this->prune($profileId);
        $this->save();
        return $row->entryId;
    }

    public function updateTitle(?string $profileId, string $url, string $title): void
    {
        $title = trim($title);
        if ($title === '' || $title === 'about:blank') { return; }
        foreach ($this->items as $row) {
            if ($row->profileId === $profileId && $row->url === $url) {
                $short = mb_substr($title, 0, 512);
                if ($row->title !== $short) { $row->title = $short; $this->save(); }
                return;
            }
        }
    }

    /** @return list<BrowserHistoryRecord> */
    public function search(?string $profileId, string $query = '', int $limit = 50): array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($query)) ?: [], static fn(string $w) => $w !== ''));
        $matches = [];
        foreach ($this->items as $row) {
            if ($row->profileId !== $profileId) { continue; }
            if ($words !== []) {
                $haystack = $row->title . ' ' . $row->url;
                foreach ($words as $w) {
                    if (mb_stripos($haystack, $w) === false) { continue 2; }
                }
            }
            $matches[] = $row;
        }
        usort($matches, static function (BrowserHistoryRecord $a, BrowserHistoryRecord $b) use ($words): int {
            if ($words !== []) {
                $aTitle = array_all($words, static fn(string $w) => mb_stripos($a->title, $w) !== false);
                $bTitle = array_all($words, static fn(string $w) => mb_stripos($b->title, $w) !== false);
                if ($aTitle !== $bTitle) { return $aTitle ? -1 : 1; }
                if ($a->visitCount !== $b->visitCount) { return $b->visitCount <=> $a->visitCount; }
            }
            return $b->lastVisited <=> $a->lastVisited ?: ($a->entryId <=> $b->entryId);
        });
        return array_slice($matches, 0, max(1, $limit));
    }

    public function delete(string $entryId): void
    {
        $row = $this->items[$entryId] ?? null;
        if ($row === null) { return; }
        $this->context->delete($row);
        $this->save();
        unset($this->items[$entryId]);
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
        if ($changed) { $this->save(); }
    }

    private function prune(?string $profileId): void
    {
        $forProfile = array_values(array_filter($this->items, static fn(BrowserHistoryRecord $r) => $r->profileId === $profileId));
        if (count($forProfile) <= self::MAX_PER_PROFILE) { return; }
        usort($forProfile, static fn(BrowserHistoryRecord $a, BrowserHistoryRecord $b) => $b->lastVisited <=> $a->lastVisited);
        foreach (array_slice($forProfile, self::MAX_PER_PROFILE) as $old) {
            $this->context->delete($old);
            unset($this->items[$old->entryId]);
        }
    }
}
