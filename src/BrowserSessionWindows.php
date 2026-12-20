<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\FetchDescriptor;
use MyPHP\Data\ModelContext;
use MyPHP\Data\SortDescriptor;
use MyPHP\Plugins\Chromium\Profile;
use RuntimeException;

/** The regular windows saved, Nook's DeviceState.windows: each open window mirrors its record; a window closing while
 * others stay drops its own, the last one's stays, so the windows open again as they were. */
final class BrowserSessionWindows
{
    /** @var array<string,BrowserWindowRecord> keyed by windowKey, in their order */
    public array $items = [];

    public function __construct(
        private readonly ModelContext $context,
    ) {
        $this->reload();
    }

    public function reload(): void
    {
        $items = [];
        foreach ($this->context->fetch(new FetchDescriptor(BrowserWindowRecord::class, sortBy: [new SortDescriptor(
            'position',
        )])) as $row) {
            if (!Profile::validId($row->windowKey) || !is_array(json_decode($row->selections, true))) {
                throw new RuntimeException('Invalid saved browser window');
            }
            $items[$row->windowKey] = $row;
        }
        $this->items = $items;
    }

    /** Nook's TabsController.attach(window:): the record a window opening takes, its own or the first no open window has; null for none. @param list<string> $claimed */
    public function claim(array $claimed): ?BrowserWindowRecord
    {
        foreach ($this->items as $key => $row) {
            if (!in_array($key, $claimed, true)) {
                return $row;
            }
        }
        return null;
    }

    /** Nook's TabsController.mirror: window $key as it is now; $frame '' keeps the frame it had. @param array<string,string> $selections */
    public function mirror(
        string $key,
        string $spaceId,
        array $selections,
        string $splitLeft,
        string $splitRight,
        float $splitFraction,
        string $frame,
    ): void {
        $row = $this->items[$key] ?? null;
        $json = json_encode((object) $selections, JSON_THROW_ON_ERROR);
        if (
            $row !== null
            && $row->spaceId === $spaceId
            && $row->selections === $json
            && $row->splitLeft === $splitLeft
            && $row->splitRight === $splitRight
            && $row->splitFraction === $splitFraction
            && ($frame === '' || $row->frame === $frame)
        ) {
            return;
        }
        if ($row === null) {
            $row = new BrowserWindowRecord(
                $key,
                $this->items === []
                    ? 0
                    : max(array_map(static fn(BrowserWindowRecord $r) => $r->position, $this->items)) + 1,
            );
            $this->context->insert($row);
            $this->items[$key] = $row;
        }
        $row->spaceId = $spaceId;
        $row->selections = $json;
        $row->splitLeft = $splitLeft;
        $row->splitRight = $splitRight;
        $row->splitFraction = $splitFraction;
        if ($frame !== '') {
            $row->frame = $frame;
        }
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** Nook's TabsController.detach(window:): a window closing while others stay leaves no record. */
    public function remove(string $key): void
    {
        $row = $this->items[$key] ?? null;
        if ($row === null) {
            return;
        }
        $this->context->delete($row);
        unset($this->items[$key]);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }
}
