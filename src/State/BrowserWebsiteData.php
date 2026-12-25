<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\WebView;
use WeakReference;

/** One presentation is tied to one WebKit view and its storage partition. */
final class BrowserWebsiteData
{
    public bool $visible = false;
    public bool $busy = false;
    public bool $confirm = false;
    public string $selected = '';
    public string $query = '';
    public string $error = '';
    /** @var list<array{displayName:string,hasCookies:bool}> */
    private array $rows = [];
    private string $filter = '';
    private array $matches = [];
    private int $generation = 0;
    private ?WeakReference $view = null;
    private string $tab = '';

    public function open(BrowserState $s): void
    {
        if (!$s->canStartPrivateBrowsing() || $this->visible) {
            return;
        }
        $this->tab = $s->tabs->selection;
        $view = $s->activeView();
        $this->view = $view ? WeakReference::create($view) : null;
        $this->visible = true;
        $this->busy = $this->confirm = false;
        $this->selected = $this->query = $this->filter = $this->error = '';
        $this->rows = $this->matches = [];
        ++$this->generation;
        $this->refresh($s);
    }

    public function dismiss(): void
    {
        ++$this->generation;
        $this->rows = $this->matches = [];
        $this->selected = $this->query = '';
        $this->visible = $this->confirm = $this->busy = false;
        $this->view = null;
    }

    public function filtered(): array
    {
        $query = strtolower(trim($this->query));
        if ($query === '') {
            return $this->rows;
        }
        if ($query !== $this->filter) {
            $this->filter = $query;
            $this->matches = array_values(array_filter($this->rows, static fn(array $row) => str_contains(
                $row['displayName'],
                $query,
            )));
        }
        return $this->matches;
    }

    private function current(BrowserState $s, WebView $view): bool
    {
        return (
            $this->visible
            && $s->canStartPrivateBrowsing()
            && !$view->isDestroyed()
            && $this->tab === $s->tabs->selection
            && $s->activeView() === $view
        );
    }

    public function select(string $name): void
    {
        if (
            !$this->visible
            || $this->busy
            || $this->confirm
            || !in_array($name, array_column($this->rows, 'displayName'), true)
        ) {
            return;
        }
        $this->selected = $name;
        $this->confirm = true;
    }

    /** Run in an app task. Recheck the originating view before deletion and after each WebKit reply. */
    public function refresh(BrowserState $s, ?string $remove = null): void
    {
        if (!$this->visible || $this->busy || $remove !== null && ($remove === '' || $remove !== $this->selected)) {
            return;
        }
        $this->selected = $this->error = '';
        $this->confirm = false;
        $view = $this->view?->get();
        if (!$view || !$this->current($s, $view)) {
            $this->error = 'The selected site changed; confirm again.';
            return;
        }
        $this->busy = true;
        $generation = $this->generation;
        try {
            $page = $view->page();
            if ($remove !== null) {
                $ok = $page->removeWebsiteDataRecord($remove);
                if ($generation !== $this->generation || !$this->current($s, $view)) {
                    return;
                }
                if (!$ok) {
                    $this->error = 'Site data clearing was not confirmed.';
                }
            }
            $rows = $page->websiteDataRecords();
            if ($generation === $this->generation && $this->current($s, $view)) {
                $this->rows = $rows;
                $this->filter = '';
                $this->matches = [];
            }
        } catch (\Throwable) {
            if ($generation === $this->generation) {
                $this->error = 'The operation couldn’t be completed.';
            }
        } finally {
            if ($generation === $this->generation) {
                $this->busy = false;
            }
        }
    }
}
