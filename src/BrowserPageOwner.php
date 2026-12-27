<?php

declare(strict_types=1);

namespace AgcBrowser;

use WeakReference;

/** A tab's page reports to the window it is in, which changes as the page moves between the windows sharing the tabs
 * (Nook's TabsController.window(for:)): get() finds that window, null once none holds it. */
final class BrowserPageOwner
{
    /** @var list<WeakReference<BrowserState>> the windows sharing the tabs, a reference to their shared list */
    private array $windows;

    /** @param list<WeakReference<BrowserState>> $windows */
    public function __construct(
        array &$windows,
        private readonly string $id,
        private readonly ?WeakReference $source = null,
    ) {
        $this->windows = &$windows;
    }

    /** @internal Follow a successful native move without registering duplicate page listeners. */
    public function rebind(array &$windows): void
    {
        $this->windows = &$windows;
    }

    public function get(): ?BrowserState
    {
        foreach ($this->windows as $ref) {
            $s = $ref->get();
            if (
                $s !== null
                && $s->holdsPage($this->id)
                && ($this->source === null || $s->ownsWebKitView($this->id, $this->source->get()))
            ) {
                return $s;
            }
        }
        return null;
    }
}
