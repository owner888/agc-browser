<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\FetchDescriptor;
use MyPHP\Data\ModelContext;
use MyPHP\Data\SortDescriptor;
use MyPHP\Plugins\Chromium\Profile;
use RuntimeException;

/** Persisted ordinary tab session per Space; regular windows only. */
final class BrowserSessionTabs
{
    /** @var array<string,BrowserSessionRecord> keyed by tabKey */
    public array $items = [];

    public function __construct(
        private readonly ModelContext $context,
    ) {
        $this->reload();
    }

    public function reload(): void
    {
        $items = [];
        $spaces = array_column($this->context->fetch(new FetchDescriptor(BrowserSpaceRecord::class)), 'spaceId');
        foreach ($this->context->fetch(new FetchDescriptor(BrowserSessionRecord::class, sortBy: [new SortDescriptor(
            'position',
        )])) as $row) {
            if (!Profile::validId($row->tabKey) || !in_array($row->spaceId, $spaces, true) || $row->position < 0) {
                throw new RuntimeException('Invalid saved browser session tab');
            }
            if (NavigationInput::url($row->url) === 'about:blank') {
                continue;
            }
            $items[$row->tabKey] = $row;
        }
        $this->items = $items;
    }

    /** @return list<BrowserSessionRecord> */
    public function ordered(): array
    {
        $rows = array_values($this->items);
        usort(
            $rows,
            static fn(BrowserSessionRecord $a, BrowserSessionRecord $b) => (
                $a->position <=> $b->position ?: $a->tabKey <=> $b->tabKey
            ),
        );
        return $rows;
    }

    /** Replace persisted tabs with the current regular window's open ones, ordinary and Favorite or pinned; $history by tab id, a tab
     * without one keeping what it had (restored, not loaded since). @param array<string, string> $history */
    public function sync(
        array $tabs,
        array $selectedBySpace,
        string $activeSpace,
        string $activeTab,
        array $history = [],
        array $recent = [],
    ): void {
        $rank = array_flip(array_values($recent));
        $existing = $this->items;
        $bySpacePos = [];
        $next = [];
        foreach ($tabs as $tab) {
            if ($tab['spaceId'] === null) {
                continue;
            }
            $saved = $tab['savedId'] ?? '';
            $url = $tab['pendingUrl'] ?? $tab['url'];
            try {
                $url = NavigationInput::url($url);
            } catch (\Throwable) {
                continue;
            }
            if ($url === 'about:blank') {
                continue;
            }
            $spaceId = $tab['spaceId'];
            $pos = is_int($tab['ordPos'] ?? null) ? $tab['ordPos'] : $bySpacePos[$spaceId] ?? 0;
            $bySpacePos[$spaceId] = max($bySpacePos[$spaceId] ?? 0, $pos + 1);
            $title = trim($tab['title']) === '' ? $url : mb_substr($tab['title'], 0, 512);
            $selected = ($spaceId === $activeSpace ? $activeTab : $selectedBySpace[$spaceId] ?? '') === $tab['id'];
            $key = $tab['sessionKey'] ?? Profile::newId();
            if (isset($existing[$key])) {
                $row = $existing[$key];
                $row->spaceId = $spaceId;
                $row->url = $url;
                $row->title = $title;
                $row->position = $pos;
                $row->selected = $selected;
                $row->savedId = $saved;
                $row->recent = $rank[$tab['id']] ?? -1;
                if ($saved === '' && isset($history[$tab['id']])) {
                    $row->history = $history[$tab['id']];
                }
                unset($existing[$key]);
            } else {
                $row = new BrowserSessionRecord(
                    $key,
                    $spaceId,
                    $url,
                    $title,
                    $pos,
                    $selected,
                    $saved === '' ? $history[$tab['id']] ?? '' : '',
                    $saved,
                    $rank[$tab['id']] ?? -1,
                );
                $this->context->insert($row);
            }
            $next[$key] = $row;
        }
        foreach ($existing as $stale) {
            $this->context->delete($stale);
        }
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        $this->items = $next;
    }
}
