<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{DownloadProgress, DownloadStatus};

/** Session-only download rows, separate from tab navigation state. */
final class DownloadStore
{
    /** @var array<int,array{id:int,tab:string,name:string,path:string,url:string,started:int,status:DownloadStatus,received:int,total:int,reason:int,quarantined:bool}> 'url' is where the file comes from, 'started' when the download was first heard of, in milliseconds */
    public array $items = [];

    /** $now is the time of the event, in milliseconds since the epoch. */
    public function update(string $tab, DownloadProgress $event, int $now): void
    {
        $old = $this->items[$event->id] ?? null;
        if ($old !== null && (!$old['status']->active() || $old['tab'] !== $tab)) { return; }
        if ($old === null && $event->status !== DownloadStatus::AwaitingDestination) { return; }
        $this->items[$event->id] = ['id' => $event->id, 'tab' => $tab,
            'name' => $event->path !== '' ? basename($event->path) : ($old['name'] ?? $event->suggestedName),
            'path' => $event->path !== '' ? $event->path : ($old['path'] ?? ''), 'url' => $event->url !== '' ? $event->url : ($old['url'] ?? ''), 'started' => $old['started'] ?? $now, 'status' => $event->status,
            'received' => max(0, $event->received), 'total' => $event->total, 'reason' => $event->interruptReason, 'quarantined' => $event->quarantined];
    }

    public function active(?string $tab = null): int
    {
        $count = 0;
        foreach ($this->items as $row) { if ($row['status']->active() && ($tab === null || $row['tab'] === $tab)) { $count++; } }
        return $count;
    }

    public static function bytes(int $bytes): string
    {
        if ($bytes < 0) { return 'Unknown'; }
        if ($bytes < 1024) { return $bytes . ' B'; }
        if ($bytes < 1048576) { return number_format($bytes / 1024, 1) . ' KiB'; }
        return number_format($bytes / 1048576, 1) . ' MiB';
    }
}
