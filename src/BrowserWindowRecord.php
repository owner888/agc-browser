<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

/** A regular window as it was, Nook's DeviceState.WindowRecord: what it showed of the shared tabs and where it was.
 * Tabs are named by their session keys (BrowserSessionRecord::$tabKey). Never a private window's. */
#[Model, Unique(['windowKey'])]
final class BrowserWindowRecord
{
    use PersistentModel;

    public function __construct(
        public string $windowKey,
        /** Its place among the windows, in the order they opened. */
        public int $position,
        /** The space it showed, '' for none. */
        public string $spaceId = '',
        /** JSON object: by space id, the session key of the tab it showed there (Nook's selectedItemBySpace). */
        public string $selections = '{}',
        /** Its split, the session keys of the two panes, '' for none, and the left pane's share (Nook's SplitRecord). */
        public string $splitLeft = '',
        public string $splitRight = '',
        public float $splitFraction = 0.5,
        /** Its frame, "x,y,width,height" in points as Window::bounds(), '' before it had one; a full screen window keeps the last. */
        public string $frame = '',
    ) {}
}
