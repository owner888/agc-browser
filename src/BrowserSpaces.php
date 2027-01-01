<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelContext, SortDescriptor};
use RuntimeException;

/** Persistent workspace metadata. Live tabs and renderers are not saved yet. */
final class BrowserSpaces
{
    /** @var array<string,BrowserSpaceRecord> ordered by position */
    public array $items = [];
    public string $selection = '';

    public const SATURN_ICON = 'ringed-planet';

    /** Native symbols and one product-drawn Space mark. */
    public const ICONS = [
        'circle.fill' => 'Dot',
        self::SATURN_ICON => 'Saturn',
        'house' => 'Home',
        'briefcase' => 'Work',
        'hammer' => 'Tools',
        'book' => 'Reading',
        'star' => 'Star',
        'folder' => 'Folder',
        'laptopcomputer' => 'Computer',
    ];

    public function __construct(
        private readonly ModelContext $context,
    ) {
        foreach ($context->fetch(new FetchDescriptor(BrowserSpaceRecord::class, sortBy: [new SortDescriptor(
            'position',
        )])) as $row) {
            if (
                !BrowserId::valid($row->spaceId)
                || $row->name !== $this->validatedName($row->name)
                || $row->position < 0
                || !isset(self::ICONS[$row->icon])
            ) {
                throw new RuntimeException('Invalid saved browser space metadata');
            }
            $this->requireProfile($row->profileId);
            $row->theme(); // reject corrupt custom theme metadata on load
            if ($row->selected) {
                if ($this->selection !== '') {
                    throw new RuntimeException('Multiple saved active spaces');
                }
                $this->selection = $row->spaceId;
            }
            $this->items[$row->spaceId] = $row;
        }
        if ($this->items === []) {
            $row = new BrowserSpaceRecord(BrowserId::make(), 'Personal', null, 0);
            $row->selected = true;
            $this->context->insert($row);
            $this->save();
            $this->items[$row->spaceId] = $row;
            $this->selection = $row->spaceId;
        } elseif ($this->selection === '') {
            throw new RuntimeException('No saved active space');
        }
    }

    private function requireProfile(?string $id): void
    {
        if ($id === null) {
            return;
        }
        if (
            !BrowserId::valid($id)
            || $this->context->fetchCount(
                new FetchDescriptor(
                    BrowserProfileRecord::class,
                    predicate: fn(BrowserProfileRecord $row) => $row->storeId === $id,
                ),
            ) !== 1
        ) {
            throw new RuntimeException('Unknown space profile');
        }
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

    private function validatedName(string $name, ?string $except = null): string
    {
        $name = trim($name);
        if (
            $name === ''
            || preg_match('//u', $name) !== 1
            || mb_strlen($name) > 48
            || preg_match('/[\x00-\x1f\x7f]/', $name)
        ) {
            throw new \InvalidArgumentException('Enter a space name of 1–48 characters.');
        }
        foreach ($this->items as $id => $row) {
            if ($id !== $except && mb_strtolower($row->name) === mb_strtolower($name)) {
                throw new \InvalidArgumentException('A space with this name already exists.');
            }
        }
        return $name;
    }

    public function active(): BrowserSpaceRecord
    {
        return $this->items[$this->selection] ?? throw new RuntimeException('No active browser space');
    }

    public function get(string $id): BrowserSpaceRecord
    {
        return $this->items[$id] ?? throw new RuntimeException('Unknown browser space');
    }

    public function referencesProfile(string $id): bool
    {
        return array_any($this->items, static fn(BrowserSpaceRecord $row) => $row->profileId === $id);
    }

    public function forProfile(?string $id): ?BrowserSpaceRecord
    {
        foreach ($this->items as $row) {
            if ($row->profileId === $id) {
                return $row;
            }
        }
        return null;
    }

    /** A profile-menu request for a new implicit space needs a distinct
     * display name too; existing explicitly named spaces are never renamed. */
    public function availableName(string $base): string
    {
        $used = array_map(static fn(BrowserSpaceRecord $row) => mb_strtolower($row->name), $this->items);
        if (!in_array(mb_strtolower($base), $used, true)) {
            return $base;
        }
        for ($i = 2;; ++$i) {
            $suffix = ' ' . $i;
            $candidate = mb_substr($base, 0, 48 - mb_strlen($suffix)) . $suffix;
            if (!in_array(mb_strtolower($candidate), $used, true)) {
                return $candidate;
            }
        }
    }

    public function create(string $name, ?string $profileId): string
    {
        $this->requireProfile($profileId);
        $position = $this->items === []
            ? 0
            : max(array_map(static fn(BrowserSpaceRecord $row) => $row->position, $this->items)) + 1;
        $row = new BrowserSpaceRecord(BrowserId::make(), $this->validatedName($name), $profileId, $position);
        $this->context->insert($row);
        $this->save();
        $this->items[$row->spaceId] = $row;
        return $row->spaceId;
    }

    public function select(string $id): void
    {
        $this->get($id);
        if ($id === $this->selection) {
            return;
        }
        // One space saved as the active one, whichever window chose it last (windows each show a space of their own).
        foreach ($this->items as $row) {
            $row->selected = $row->spaceId === $id;
        }
        $this->save();
        $this->selection = $id;
    }

    /** Another window's view of the spaces, as Nook's BrowserWindowState.spaceID: the same spaces, the space it shows its own. */
    public function forWindow(): self
    {
        $window = clone $this;
        $window->items = &$this->items;
        return $window;
    }

    /** Move to the slot currently occupied by $target. Selection and ownership use IDs. */
    public function move(string $id, string $target): void
    {
        $row = $this->get($id);
        $this->get($target);
        if ($id === $target) {
            return;
        }
        $order = array_values($this->items);
        $to = array_search($this->items[$target], $order, true);
        array_splice($order, (int) array_search($row, $order, true), 1);
        array_splice($order, (int) $to, 0, [$row]);
        $sorted = [];
        foreach ($order as $position => $item) {
            $item->position = $position;
            $sorted[$item->spaceId] = $item;
        }
        $this->save();
        $this->items = $sorted;
    }

    public function rename(string $id, string $name): void
    {
        $this->get($id)->name = $this->validatedName($name, $id);
        $this->save();
    }

    public function setIcon(string $id, string $symbol): void
    {
        if (!isset(self::ICONS[$symbol])) {
            throw new \InvalidArgumentException('Unknown space icon');
        }
        $space = $this->get($id);
        $space->icon = $symbol === self::SATURN_ICON ? 'star' : $symbol;
        $space->iconVariant = $symbol === self::SATURN_ICON ? $symbol : '';
        $this->save();
    }

    public function setTheme(string $id, ?BrowserTheme $theme): void
    {
        $row = $this->get($id);
        if ($theme !== null) {
            $theme = new BrowserTheme(
                $theme->x,
                $theme->y,
                $theme->intensity,
                $theme->colors,
                $theme->complementary,
                $theme->tone,
                $theme->grain,
                $theme->texture,
                $theme->appearance,
            );
        }
        $row->themeX = $theme?->x;
        $row->themeY = $theme?->y ?? 0.5;
        $row->themeIntensity = $theme?->intensity ?? 0.6;
        $row->themeColors = $theme?->colors ?? 1;
        $row->themeComplementary = $theme?->complementary ?? false;
        $row->themeTone = $theme?->tone;
        $row->themeGrain = $theme?->grain ?? 0.0;
        $row->themeTexture = $theme?->texture ?? 'grain';
        $row->themeAppearance = $theme?->appearance ?? 'system';
        $this->save();
    }

    /** Removes metadata only; the owning BrowserState must close its tabs first. */
    public function remove(string $id): void
    {
        $row = $this->get($id);
        if (count($this->items) <= 1) {
            throw new RuntimeException('Keep at least one space.');
        }
        $next = $this->selection;
        if ($next === $id) {
            $keys = array_keys($this->items);
            $index = array_search($id, $keys, true);
            $next = $keys[$index + 1] ?? $keys[$index - 1];
            $this->items[$next]->selected = true;
        }
        foreach ($this->context->fetch(
            new FetchDescriptor(
                BrowserSavedRecord::class,
                predicate: fn(BrowserSavedRecord $saved) => $saved->spaceId === $id,
            ),
        ) as $saved) {
            $this->context->delete($saved);
        }
        foreach ($this->context->fetch(
            new FetchDescriptor(
                BrowserSessionRecord::class,
                predicate: fn(BrowserSessionRecord $sess) => $sess->spaceId === $id,
            ),
        ) as $sess) {
            $this->context->delete($sess);
        }
        $this->context->delete($row);
        $this->save();
        unset($this->items[$id]);
        $this->selection = $next;
    }
}
