<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;

/** Window-scoped command palette, Nook v1.7's CommandPalette: whether it shows, what it opens with, and whether
 * Return navigates the selected page or opens a new one. Its visibility is its own, not the text field's focus:
 * the field takes the focus when the palette shows, and losing it does not close the palette. */
final class CommandPaletteState
{
    /** Whether the command palette is visible. */
    public bool $isVisible = false;
    public bool $opening = false;
    /** Text to prefill in the command palette. */
    public string $prefilledText = '';
    /** Whether pressing Return should navigate the current tab (vs creating a new tab). */
    public bool $shouldNavigateCurrentTab = false;
    /** Incremented on every open/close so rapid close→open or Cmd+L→Cmd+T triggers onChange and cancels stale open turns. */
    public int $generation = 0;

    /** Opens the command palette with optional prefill text; it shows on the next turn of the loop, as in Nook. */
    public function open(string $prefill = '', bool $navigateCurrentTab = false): void
    {
        $this->prefilledText = $prefill;
        $this->shouldNavigateCurrentTab = $navigateCurrentTab;
        $this->opening = true;
        $gen = ++$this->generation;
        App::later(function () use ($gen): void {
            if ($this->generation === $gen) {
                $this->isVisible = true;
                $this->opening = false;
            }
        });
    }

    /** Opens the command palette with the current tab's URL. */
    public function openWithCurrentURL(string $url): void
    {
        $this->open($url, true);
    }

    /** Closes the command palette. */
    public function close(): void
    {
        ++$this->generation;
        $this->opening = false;
        $this->isVisible = false;
        $this->shouldNavigateCurrentTab = false;
        $this->prefilledText = '';
    }

    /** Toggles the command palette's visibility. */
    public function toggle(): void
    {
        $this->isVisible ? $this->close() : $this->open();
    }
}
