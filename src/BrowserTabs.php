<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Pure tab model: stable identity, order and independent navigation state. */
final class BrowserTabs
{
    /** @var array<string, array{id:string,profileId:?string,title:string,titleIsFallback:bool,url:string,pendingUrl:?string,showWeb:bool,loading:bool,back:bool,forward:bool,zoom:float,faviconOrigin:?string,favicon:?\MyPHP\UI\Image}> */
    public array $items = [];
    public string $selection = '';
    private int $nextId = 1;

    public function add(string $url, bool $select = true, ?string $profileId = null): string
    {
        $id = 'tab-' . $this->nextId++;
        $this->items[$id] = ['id' => $id, 'profileId' => $profileId, 'title' => self::fallbackTitle($url), 'titleIsFallback' => true, 'url' => $url, 'pendingUrl' => null, 'showWeb' => $url !== 'about:blank', 'loading' => $url !== 'about:blank', 'back' => false, 'forward' => false, 'zoom' => 1.0, 'faviconOrigin' => null, 'favicon' => null];
        if ($select || $this->selection === '') { $this->selection = $id; }
        return $id;
    }

    public function active(): ?array { return $this->items[$this->selection] ?? null; }

    public function displayAddress(): string
    {
        $tab = $this->active();
        $url = $tab['pendingUrl'] ?? $tab['url'] ?? '';
        return $url === 'about:blank' ? '' : $url;
    }

    private static function fallbackTitle(string $url): string
    {
        return $url === '' || $url === 'about:blank' ? 'New Tab' : $url;
    }

    /** Mount the browser and label an unloaded tab before starting navigation. */
    public function beginNavigation(string $id, string $url): void
    {
        if (!isset($this->items[$id])) { return; }
        $changes = ['pendingUrl' => $url, 'showWeb' => $url !== 'about:blank', 'loading' => $url !== 'about:blank'];
        if ($this->items[$id]['titleIsFallback']) { $changes['title'] = self::fallbackTitle($url); }
        $this->update($id, $changes);
    }

    public function titleChanged(string $id, string $title): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) { return; }
        // CEF first creates about:blank. Its empty/synthetic title must not
        // erase a known destination or an already reported real title.
        if ($title === '' || $title === 'about:blank') {
            if ($tab['titleIsFallback']) { $this->update($id, ['title' => self::fallbackTitle($tab['pendingUrl'] ?? $tab['url'])]); }
            return;
        }
        $this->update($id, ['title' => $title, 'titleIsFallback' => false]);
    }

    /** The initial blank commit and canceled loads must not hide a requested page. */
    public function commit(string $id, string $url): void
    {
        $this->addressChanged($id, $url);
        if ($url === 'about:blank' && ($this->items[$id]['pendingUrl'] ?? null) === null) {
            $this->update($id, ['title' => 'New Tab', 'titleIsFallback' => true]);
        }
    }

    /** An address notification can be a same-document history change. */
    public function addressChanged(string $id, string $url): void
    {
        if ($url === '' || !isset($this->items[$id])) { return; }
        $pending = $this->items[$id]['pendingUrl'];
        // The initial blank document may report after a real URL was requested.
        $changes = ['url' => $url];
        if ($url !== 'about:blank' || $pending === 'about:blank') { $changes['pendingUrl'] = null; }
        if ($url !== 'about:blank') {
            $changes['showWeb'] = true;
            if ($this->items[$id]['titleIsFallback']) { $changes['title'] = self::fallbackTitle($url); }
        }
        $this->update($id, $changes);
    }

    public function cancelNavigation(string $id): void
    {
        $tab = $this->items[$id] ?? null;
        if ($tab === null) { return; }
        $changes = ['pendingUrl' => null];
        if ($tab['titleIsFallback']) { $changes['title'] = self::fallbackTitle($tab['url']); }
        $this->update($id, $changes);
    }

    public function update(string $id, array $changes): void
    {
        if (!isset($this->items[$id])) { return; }
        if (array_key_exists('profileId', $changes) && $changes['profileId'] !== $this->items[$id]['profileId']) { throw new \LogicException('A tab cannot change its owning profile'); }
        $this->items[$id] = array_replace($this->items[$id], $changes);
    }

    public function remove(string $id): void
    {
        if (!isset($this->items[$id])) { return; }
        $keys = array_keys($this->items);
        $index = array_search($id, $keys, true);
        unset($this->items[$id]);
        if ($this->selection !== $id) { return; }
        $remaining = array_keys($this->items);
        $this->selection = $remaining[min($index, count($remaining) - 1)] ?? '';
    }
}
