<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor, SortOrder};
use MyPHP\Plugins\Chromium\Profile;

/** Per-Space Notes & Easels store backed by MyPHP Data with SQLite FetchDescriptor pushdown. */
final class BrowserNotes
{
    public function __construct(private readonly ModelContext $context) {}

    /** @return list<BrowserNoteRecord> */
    public function forSpace(string $spaceId, int $limit = 100): array
    {
        return $this->context->fetch(new FetchDescriptor(
            BrowserNoteRecord::class,
            predicate: fn(BrowserNoteRecord $r) => $r->spaceId === $spaceId,
            sortBy: [new SortDescriptor('updatedAt', SortOrder::reverse)],
            fetchLimit: max(1, $limit),
        ));
    }

    public function get(string $noteId): ?BrowserNoteRecord
    {
        $rows = $this->context->fetch(new FetchDescriptor(
            BrowserNoteRecord::class,
            predicate: fn(BrowserNoteRecord $r) => $r->noteId === $noteId,
            fetchLimit: 1,
        ));
        return $rows[0] ?? null;
    }

    public function create(string $spaceId, string $kind, string $title = ''): BrowserNoteRecord
    {
        $k = $kind === BrowserNoteRecord::EASEL ? BrowserNoteRecord::EASEL : BrowserNoteRecord::NOTE;
        $cleanTitle = trim($title) !== '' ? trim($title) : ($k === BrowserNoteRecord::EASEL ? 'Untitled Easel' : 'Untitled Note');
        $body = $k === BrowserNoteRecord::EASEL ? '[]' : '';
        $row = new BrowserNoteRecord(Profile::newId(), $spaceId, $k, $cleanTitle, $body, time());
        $this->context->insert($row);
        try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; }
        return $row;
    }

    public function update(string $noteId, string $title, string $body): ?BrowserNoteRecord
    {
        $row = $this->get($noteId);
        if ($row === null) { return null; }
        $row->title = trim($title) !== '' ? mb_substr(trim($title), 0, 120) : $row->title;
        $row->body = substr($body, 0, 262144);
        $row->updatedAt = time();
        try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; }
        return $row;
    }

    public function addEaselCard(string $noteId, string $title, string $text, string $url = ''): ?string
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) { return null; }
        $cards = $row->easelCards();
        $cid = Profile::newId();
        $cards[] = ['id' => $cid, 'title' => trim($title) ?: 'Card', 'text' => trim($text), 'url' => trim($url)];
        $row->body = json_encode($cards, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        $row->updatedAt = time();
        try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; }
        return $cid;
    }

    public function removeEaselCard(string $noteId, string $cardId): void
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) { return; }
        $cards = array_values(array_filter($row->easelCards(), static fn(array $c) => $c['id'] !== $cardId));
        $row->body = json_encode($cards, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        $row->updatedAt = time();
        try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; }
    }

    public function remove(string $noteId): void
    {
        $row = $this->get($noteId);
        if ($row === null) { return; }
        $this->context->delete($row);
        try { $this->context->save(); } catch (\Throwable $e) { $this->context->rollback(); throw $e; }
    }
}
