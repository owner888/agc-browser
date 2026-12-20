<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Index;
use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

/** Arc-style per-Space Note or Easel canvas persisted in MyPHP Data (never in Private windows). */
#[Model, Unique(['noteId']), Index(['spaceId', 'updatedAt'])]
final class BrowserNoteRecord
{
    use PersistentModel;

    public const NOTE = 'note';
    public const EASEL = 'easel';

    public string $noteId = '';
    public string $spaceId = '';
    public string $kind = self::NOTE;
    public string $title = 'Untitled Note';
    public string $body = '';
    public int $updatedAt = 0;

    public function __construct(
        string $noteId = '',
        string $spaceId = '',
        string $kind = self::NOTE,
        string $title = 'Untitled Note',
        string $body = '',
        int $updatedAt = 0,
    ) {
        $this->noteId = $noteId;
        $this->spaceId = $spaceId;
        $this->kind = $kind;
        $this->title = $title;
        $this->body = $body;
        $this->updatedAt = $updatedAt;
    }

    /** Decodes Easel canvas document (backwards-compatible with v1 card-only arrays).
     * @return array{cards:list<array{id:string,title:string,text:string,url:string,x:float,y:float,imagePath:string}>,strokes:list<array{id:string,color:int,width:float,points:list<array{0:float,1:float}>}>,shapes:list<array{id:string,kind:string,color:int,x1:float,y1:float,x2:float,y2:float}>} */
    public function easelDoc(): array
    {
        $empty = ['cards' => [], 'strokes' => [], 'shapes' => []];
        if ($this->kind !== self::EASEL) {
            return $empty;
        }
        $raw = json_decode($this->body, true);
        if (!is_array($raw)) {
            return $empty;
        }
        $rawCards = isset($raw['cards']) && is_array($raw['cards']) ? $raw['cards'] : (array_is_list($raw) ? $raw : []);
        $cards = [];
        foreach ($rawCards as $i => $c) {
            if (!is_array($c) || !is_string($c['id'] ?? null)) {
                continue;
            }
            $cards[] = [
                'id' => $c['id'],
                'title' => (string) ($c['title'] ?? ''),
                'text' => (string) ($c['text'] ?? ''),
                'url' => (string) ($c['url'] ?? ''),
                'x' => (float) ($c['x'] ?? (24.0 + (($i % 3) * 240.0))),
                'y' => (float) ($c['y'] ?? (24.0 + (intdiv($i, 3) * 160.0))),
                'imagePath' => (string) ($c['imagePath'] ?? ''),
            ];
        }
        $strokes = [];
        foreach (is_array($raw['strokes'] ?? null) ? $raw['strokes'] : [] as $st) {
            if (
                !is_array($st)
                || !is_string($st['id'] ?? null)
                || !is_array($st['points'] ?? null)
                || count($st['points']) < 2
            ) {
                continue;
            }
            $pts = [];
            foreach ($st['points'] as $p) {
                if (is_array($p) && isset($p[0], $p[1])) {
                    $pts[] = [(float) $p[0], (float) $p[1]];
                }
            }
            if (count($pts) >= 2) {
                $strokes[] = [
                    'id' => $st['id'],
                    'color' => (int) ($st['color'] ?? 0x111111),
                    'width' => max(1.0, min(20.0, (float) ($st['width'] ?? 3.0))),
                    'points' => $pts,
                ];
            }
        }
        $shapes = [];
        foreach (is_array($raw['shapes'] ?? null) ? $raw['shapes'] : [] as $sh) {
            if (!is_array($sh) || !is_string($sh['id'] ?? null)) {
                continue;
            }
            $k = ($sh['kind'] ?? '') === 'arrow' ? 'arrow' : 'box';
            $shapes[] = [
                'id' => $sh['id'],
                'kind' => $k,
                'color' => (int) ($sh['color'] ?? 0x3b82f6),
                'x1' => (float) ($sh['x1'] ?? 0),
                'y1' => (float) ($sh['y1'] ?? 0),
                'x2' => (float) ($sh['x2'] ?? 100),
                'y2' => (float) ($sh['y2'] ?? 60),
            ];
        }
        return ['cards' => $cards, 'strokes' => $strokes, 'shapes' => $shapes];
    }

    /** @return list<array{id:string,title:string,text:string,url:string,x:float,y:float,imagePath:string}> */
    public function easelCards(): array
    {
        return $this->easelDoc()['cards'];
    }
}
