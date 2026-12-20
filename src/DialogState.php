<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\App;

/** Nook v1.7's DialogManager: one dialog over the window, its scrim closing it unless told not to. The dialog is a
 * closure building its view, Nook's AnyView; closing keeps it a quarter second so it can fade out, and a dialog
 * shown during that fade is not cleared with it. */
final class DialogState
{
    public bool $isVisible = false;
    /** @var (Closure(): \MyPHP\UI\Declarative\View)|null */
    public ?Closure $activeDialog = null;
    public bool $closesOnBackdropClick = true;

    /** @param Closure(): \MyPHP\UI\Declarative\View $dialog */
    public function showDialog(Closure $dialog, bool $closesOnBackdropClick = true): void
    {
        $this->activeDialog = $dialog;
        $this->closesOnBackdropClick = $closesOnBackdropClick;
        $this->isVisible = true;
    }

    public function closeDialog(): void
    {
        if (!$this->isVisible) {
            $this->activeDialog = null;
            return;
        }
        $this->isVisible = false;
        // A dialog shown during the fade (a second extension prompt) must not be cleared with it.
        App::after(0.25, function (): void {
            if (!$this->isVisible) {
                $this->activeDialog = null;
            }
        });
    }
}
