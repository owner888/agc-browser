<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\App;
use MyPHP\UI\Declarative\{DragGesture, DragGestureValue, View};

/** One gesture owner per hit target. The model owns previews, validation and commits. */
final class BrowserSidebarDrag
{
    public static function row(BrowserState $state, string $id, bool $pinned, bool $grip = false): DragGesture
    {
        if ($grip) {
            return self::direct(fn(DragGestureValue $v, bool $ended) => $state->dragTabGrip(
                $id,
                $pinned,
                $v->translation->width,
                $v->translation->height,
                $ended,
                $v->startLocation->y,
            ));
        }
        return DragGesture(minimumDistance: 4)
            ->onChanged(fn(DragGestureValue $v) => $pinned
                ? $state->dragPinnedRow($id, $v->translation->height, $v->startLocation->x, $v->startLocation->y)
                : $state->dragOrdinaryTab($id, $v->translation->height, $v->startLocation->x, $v->startLocation->y))
            ->onEnded(fn(DragGestureValue $v) => $pinned
                ? $state->endDragPinnedRow($id, $v->translation->height)
                : $state->reorderOrdinaryTab($id, $v->translation->height));
    }

    /** @param list<string>|null $order Only a scroll surface needs a local lift instead of a finger pan. */
    public static function favorite(
        View $tile,
        BrowserState $state,
        string $id,
        bool $touch,
        int $columns,
        float $pitch,
        ?array $order,
    ): View {
        if ($order !== null) {
            return $tile->draggable(value: ['source' => $id, 'order' => $order])
                ->dropDestination(for: 'array', action: fn(array $payload) => App::later(
                    fn() => $state->dropFavoriteTile($payload, $id),
                ));
        }
        if ($touch) {
            return $tile->gesture(self::direct(fn(DragGestureValue $v, bool $ended) => $state->dragFavoriteTile(
                $id,
                $columns,
                $pitch,
                $v->translation->width,
                $v->translation->height,
                $ended,
            )));
        }
        return $tile->gesture(DragGesture(minimumDistance: 4)
            ->onChanged(fn(DragGestureValue $v) => $state->dragFavorite(
                $id,
                $v->translation->width,
                $v->translation->height,
                $v->startLocation->x,
                $v->startLocation->y,
            ))
            ->onEnded(fn(DragGestureValue $v) => $state->reorderFavorite(
                $id,
                $v->translation->width,
                $v->translation->height,
            )));
    }

    private static function direct(\Closure $move): DragGesture
    {
        return DragGesture(minimumDistance: 6)
            ->onChanged(fn($v) => $move($v, false))
            ->onEnded(fn($v) => $move($v, true));
    }
}
