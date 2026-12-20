<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\FetchDescriptor;
use MyPHP\Data\ModelContext;
use MyPHP\Data\SortDescriptor;
use MyPHP\Data\SortOrder;
use MyPHP\Plugins\Chromium\Profile;

/** Per-Space Notes & Easels store backed by MyPHP Data with SQLite FetchDescriptor pushdown. */
final class BrowserNotes
{
    public function __construct(
        private readonly ModelContext $context,
    ) {}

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
        $cleanTitle = trim($title) !== ''
            ? trim($title)
            : ($k === BrowserNoteRecord::EASEL ? 'Untitled Easel' : 'Untitled Note');
        $body = $k === BrowserNoteRecord::EASEL ? '[]' : '';
        $row = new BrowserNoteRecord(Profile::newId(), $spaceId, $k, $cleanTitle, $body, time());
        $this->context->insert($row);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        return $row;
    }

    public function update(string $noteId, string $title, string $body): ?BrowserNoteRecord
    {
        $row = $this->get($noteId);
        if ($row === null) {
            return null;
        }
        $row->title = trim($title) !== '' ? mb_substr(trim($title), 0, 120) : $row->title;
        $row->body = substr($body, 0, 262144);
        $row->updatedAt = time();
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        return $row;
    }

    public function addEaselCard(
        string $noteId,
        string $title,
        string $text,
        string $url = '',
        string $imagePath = '',
        ?float $x = null,
        ?float $y = null,
    ): ?string {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return null;
        }
        $doc = $row->easelDoc();
        $cid = Profile::newId();
        $idx = count($doc['cards']);
        $doc['cards'][] = [
            'id' => $cid,
            'title' => trim($title) ?: 'Card',
            'text' => trim($text),
            'url' => trim($url),
            'x' => $x ?? (24.0 + (($idx % 3) * 240.0)),
            'y' => $y ?? (24.0 + (intdiv($idx, 3) * 160.0)),
            'imagePath' => $imagePath,
        ];
        $this->saveEaselDoc($row, $doc);
        return $cid;
    }

    public function moveEaselCard(string $noteId, string $cardId, float $x, float $y): void
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return;
        }
        $doc = $row->easelDoc();
        foreach ($doc['cards'] as &$c) {
            if ($c['id'] === $cardId) {
                $c['x'] = max(0.0, $x);
                $c['y'] = max(0.0, $y);
                break;
            }
        }
        unset($c);
        $this->saveEaselDoc($row, $doc);
    }

    /** @param list<array{0:float,1:float}> $points */
    public function addEaselStroke(string $noteId, array $points, int $color = 0x111111, float $width = 3.0): ?string
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL || count($points) < 2) {
            return null;
        }
        $doc = $row->easelDoc();
        $sid = Profile::newId();
        $doc['strokes'][] = [
            'id' => $sid,
            'color' => $color,
            'width' => max(1.0, min(20.0, $width)),
            'points' => array_slice($points, 0, 500),
        ];
        $this->saveEaselDoc($row, $doc);
        return $sid;
    }

    public function addEaselShape(
        string $noteId,
        string $kind,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        int $color = 0x3b82f6,
    ): ?string {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return null;
        }
        $doc = $row->easelDoc();
        $sid = Profile::newId();
        $doc['shapes'][] = [
            'id' => $sid,
            'kind' => $kind === 'arrow' ? 'arrow' : 'box',
            'color' => $color,
            'x1' => $x1,
            'y1' => $y1,
            'x2' => $x2,
            'y2' => $y2,
        ];
        $this->saveEaselDoc($row, $doc);
        return $sid;
    }

    public function undoEaselDrawing(string $noteId): bool
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return false;
        }
        $doc = $row->easelDoc();
        if ($doc['strokes'] !== []) {
            array_pop($doc['strokes']);
        } elseif ($doc['shapes'] !== []) {
            array_pop($doc['shapes']);
        } else {
            return false;
        }
        $this->saveEaselDoc($row, $doc);
        return true;
    }

    public function clearEaselDrawings(string $noteId): void
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return;
        }
        $doc = $row->easelDoc();
        $doc['strokes'] = [];
        $doc['shapes'] = [];
        $this->saveEaselDoc($row, $doc);
    }

    public function removeEaselCard(string $noteId, string $cardId): void
    {
        $row = $this->get($noteId);
        if ($row === null || $row->kind !== BrowserNoteRecord::EASEL) {
            return;
        }
        $doc = $row->easelDoc();
        $doc['cards'] = array_values(array_filter($doc['cards'], static fn(array $c) => $c['id'] !== $cardId));
        $this->saveEaselDoc($row, $doc);
    }

    /** @param array<string,mixed> $doc */
    private function saveEaselDoc(BrowserNoteRecord $row, array $doc): void
    {
        $row->body = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        ?: '{"cards":[],"strokes":[],"shapes":[]}';
        $row->updatedAt = time();
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function remove(string $noteId): void
    {
        $row = $this->get($noteId);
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
    }
}
