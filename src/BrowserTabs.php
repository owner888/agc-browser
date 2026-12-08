<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Pure tab model: stable identity, order and independent navigation state. */
final class BrowserTabs
{
    /** @var array<string, array{id:string,title:string,url:string,pendingUrl:?string,showWeb:bool,loading:bool,back:bool,forward:bool,zoom:float}> */
    public array $items = [];
    public string $selection = '';
    private int $nextId = 1;

    public function add(string $url, bool $select = true): string
    {
        $id = 'tab-' . $this->nextId++;
        $title = $url === 'about:blank' ? 'New Tab' : (string)(parse_url($url, PHP_URL_HOST) ?? 'New Tab');
        $this->items[$id] = ['id' => $id, 'title' => $title, 'url' => $url, 'pendingUrl' => null, 'showWeb' => $url !== 'about:blank', 'loading' => $url !== 'about:blank', 'back' => false, 'forward' => false, 'zoom' => 1.0];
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

    /** Mount the browser when navigation is requested, not when its URL commits. */
    public function beginNavigation(string $id, string $url): void
    {
        $this->update($id, ['pendingUrl' => $url, 'showWeb' => $url !== 'about:blank', 'loading' => $url !== 'about:blank']);
    }

    /** The initial blank commit and canceled loads must not hide a requested page. */
    public function commit(string $id, string $url): void
    {
        $this->addressChanged($id, $url);
        if ($url === 'about:blank' && ($this->items[$id]['pendingUrl'] ?? null) === null) {
            $this->update($id, ['title' => 'New Tab']);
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
        if ($url !== 'about:blank') { $changes['showWeb'] = true; }
        $this->update($id, $changes);
    }

    public function cancelNavigation(string $id): void
    {
        $this->update($id, ['pendingUrl' => null]);
    }

    public function update(string $id, array $changes): void
    {
        if (isset($this->items[$id])) { $this->items[$id] = array_replace($this->items[$id], $changes); }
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
