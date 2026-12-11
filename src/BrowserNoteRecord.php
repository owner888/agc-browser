<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Index, Model, PersistentModel, Unique};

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

    public function __construct(string $noteId = '', string $spaceId = '', string $kind = self::NOTE, string $title = 'Untitled Note', string $body = '', int $updatedAt = 0)
    {
        $this->noteId = $noteId;
        $this->spaceId = $spaceId;
        $this->kind = $kind;
        $this->title = $title;
        $this->body = $body;
        $this->updatedAt = $updatedAt;
    }

    /** @return list<array{id:string,title:string,text:string,url:string}> */
    public function easelCards(): array
    {
        if ($this->kind !== self::EASEL) { return []; }
        $raw = json_decode($this->body, true);
        if (!is_array($raw)) { return []; }
        $out = [];
        foreach ($raw as $c) {
            if (!is_array($c) || !is_string($c['id'] ?? null)) { continue; }
            $out[] = [
                'id' => $c['id'],
                'title' => (string)($c['title'] ?? ''),
                'text' => (string)($c['text'] ?? ''),
                'url' => (string)($c['url'] ?? ''),
            ];
        }
        return $out;
    }
}
