<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\FindResult;

/** Window-scoped find bar; a result belongs to one page and one request. */
final class FindState
{
    public bool $visible = false, $focused = false, $matchCase = false, $searching = false;
    public string $query = '', $tab = '';
    public int $matches = 0, $active = 0;
    public string $askAnswer = '';
    public bool $asking = false;
    private int $generation = 0;
    private string $requestedQuery = '';
    private bool $requestedCase = false;

    public function canAdvance(): bool
    {
        return (
            $this->visible
            && !$this->searching
            && $this->query !== ''
            && $this->matches > 0
            && $this->query === $this->requestedQuery
            && $this->matchCase === $this->requestedCase
        );
    }

    public function begin(string $tab, bool $next = false): int
    {
        $this->tab = $tab;
        if (!$next) {
            $this->matches = $this->active = 0;
        }
        $this->searching = true;
        $this->requestedQuery = $this->query;
        $this->requestedCase = $this->matchCase;
        return ++$this->generation;
    }

    public function accept(string $tab, int $generation, FindResult $result): bool
    {
        if (
            !$this->visible
            || $this->tab !== $tab
            || $this->generation !== $generation
            || $this->query !== $this->requestedQuery
            || $this->matchCase !== $this->requestedCase
        ) {
            return false;
        }
        $this->matches = $result->matches;
        $this->active = $result->active;
        $this->searching = false;
        return true;
    }

    public function invalidate(): void
    {
        ++$this->generation;
        $this->matches = $this->active = 0;
        $this->searching = false;
    }

    public function close(): void
    {
        $this->invalidate();
        $this->visible = $this->focused = false;
        $this->query = $this->tab = $this->askAnswer = '';
        $this->asking = false;
    }
}
