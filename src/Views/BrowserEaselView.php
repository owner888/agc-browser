<?php
declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use CGSize;
use Color;
use Edge;
use Font;
use GraphicsContext;
use HorizontalAlignment;
use LabelStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\{DragGestureValue, View};
use MyPHP\UI\{Image, Path};
use Weight;

/** Arc-style Note editor & full GPU-drawn Easel canvas (freehand strokes, arrows, boxes, draggable cards & live webpage snapshots). */
final class BrowserEaselView
{
    public const PALETTE = [0x111111, 0x2563eb, 0xdc2626, 0x16a34a, 0xea580c, 0x9333ea];
    public const WIDTHS = [2.0 => 'Thin', 4.0 => 'Med', 8.0 => 'Mark'];

    public static function render(BrowserState $s, BrowserNoteRecord $note, mixed $folderTint): View
    {
        if ($note->kind !== BrowserNoteRecord::EASEL) {
            return VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                HStack(spacing: 8)(
                    Image(systemName: 'doc.text')->font(Font::system(16))->foregroundStyle($folderTint),
                    TextField('Note Title', text: $s->noteDraftTitle)->labelsHidden()->font(Font::title3)->frame(maxWidth: INF),
                    Button('Save Note', action: fn() => $s->saveActiveNote())->buttonStyle(ButtonStyle::borderedProminent),
                    Button('Close', action: fn() => $s->closeNote())->buttonStyle(ButtonStyle::borderless),
                ),
                TextField('Write your note here…', text: $s->noteDraftBody)->labelsHidden()->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading),
            )->padding(20)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('note-editor-view');
        }

        $doc = $note->easelDoc();
        $tool = $s->easelTool;
        $toolBtn = static fn(string $key, string $label, string $icon) => Button(
            action: fn() => $s->easelTool = $key,
            label: Label($label, systemImage: $icon),
        )->labelStyle(LabelStyle::iconOnly)->buttonStyle($tool === $key ? ButtonStyle::borderedProminent : ButtonStyle::bordered)->help($label);

        $canvasLayer = Canvas(static function (GraphicsContext $g, CGSize $sz) use ($doc, $s): void {
            // Subtle dot grid backdrop (like Arc Easels).
            $grid = new Path();
            for ($y = 20.0; $y < $sz->height; $y += 24.0) {
                for ($x = 20.0; $x < $sz->width; $x += 24.0) { $grid->circle($x, $y, 0.9); }
            }
            $g->fill($grid, with: Color::primary->opacity(0.08));

            // Committed shapes (boxes & arrows).
            $drawShape = static function (array $sh) use ($g): void {
                $col = Color::rgb((int)$sh['color']);
                [$x1, $y1, $x2, $y2] = [$sh['x1'], $sh['y1'], $sh['x2'], $sh['y2']];
                if ($sh['kind'] === 'arrow') {
                    $p = new Path();
                    $p->moveTo($x1, $y1); $p->lineTo($x2, $y2);
                    $ang = atan2($y2 - $y1, $x2 - $x1);
                    $head = 12.0;
                    $p->moveTo($x2, $y2); $p->lineTo($x2 - $head * cos($ang - 0.45), $y2 - $head * sin($ang - 0.45));
                    $p->moveTo($x2, $y2); $p->lineTo($x2 - $head * cos($ang + 0.45), $y2 - $head * sin($ang + 0.45));
                    $g->stroke($p, with: $col, lineWidth: 2.5);
                } else {
                    $rx = min($x1, $x2); $ry = min($y1, $y2);
                    $rw = max(4.0, abs($x2 - $x1)); $rh = max(4.0, abs($y2 - $y1));
                    $box = Path::rect($rx, $ry, $rw, $rh, 10.0);
                    $g->fill($box, with: $col->opacity(0.08));
                    $g->stroke($box, with: $col, lineWidth: 2.0);
                }
            };
            foreach ($doc['shapes'] as $sh) { $drawShape($sh); }
            if ($s->easelLiveShape !== null) { $drawShape($s->easelLiveShape); }

            // Committed freehand strokes + active live stroke.
            $drawStroke = static function (array $pts, int $rgb, float $w) use ($g): void {
                if (count($pts) < 2) { return; }
                $p = new Path();
                $p->moveTo($pts[0][0], $pts[0][1]);
                for ($i = 1, $n = count($pts); $i < $n; ++$i) { $p->lineTo($pts[$i][0], $pts[$i][1]); }
                $g->stroke($p, with: Color::rgb($rgb), lineWidth: $w);
            };
            foreach ($doc['strokes'] as $st) { $drawStroke($st['points'], $st['color'], $st['width']); }
            if (count($s->easelLiveStroke) >= 2) { $drawStroke($s->easelLiveStroke, $s->easelColor, $s->easelStrokeWidth); }
        })->frame(maxWidth: INF, maxHeight: INF);

        if ($tool === 'pen' || $tool === 'arrow' || $tool === 'box') {
            $canvasLayer->gesture(DragGesture(minimumDistance: 1)
                ->onChanged(fn(DragGestureValue $v) => $s->dragEaselDraw($v->startLocation->x, $v->startLocation->y, $v->location->x, $v->location->y))
                ->onEnded(fn() => $s->endEaselDraw()));
        }

        return VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
            HStack(spacing: 8)(
                Image(systemName: 'rectangle.on.rectangle.angled')->font(Font::system(16))->foregroundStyle($folderTint),
                TextField('Easel Title', text: $s->noteDraftTitle)->labelsHidden()->font(Font::title3)->frame(maxWidth: INF),
                $toolBtn('select', 'Select / Move', 'cursorarrow'),
                $toolBtn('pen', 'Pen Draw', 'pencil.tip'),
                $toolBtn('arrow', 'Arrow', 'arrow.up.right'),
                $toolBtn('box', 'Box Shape', 'rectangle'),
                Button(action: fn() => App::later(fn() => $s->captureActiveTabToEasel()), label: Label('Live Capture', systemImage: 'camera.viewfinder'))
                    ->buttonStyle(ButtonStyle::bordered)->help('Capture active tab onto Easel'),
                Button(action: fn() => $s->undoEaselDrawing(), label: Label('Undo Drawing', systemImage: 'arrow.uturn.backward'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Undo Drawing'),
                Button(action: fn() => $s->clearEaselDrawings(), label: Label('Clear Drawings', systemImage: 'eraser'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Clear Drawings'),
                Button('Save', action: fn() => $s->saveActiveNote())->buttonStyle(ButtonStyle::bordered),
                Button('Close', action: fn() => $s->closeNote())->buttonStyle(ButtonStyle::borderless),
            ),
            HStack(spacing: 8)(
                Each(self::PALETTE)(fn(int $rgb) => Button(
                    action: fn() => $s->easelColor = $rgb,
                    label: Circle()->fill(Color::rgb($rgb))->frame(width: 16, height: 16)
                        ->overlay(Circle()->stroke($s->easelColor === $rgb ? Color::primary : Color::clear, 2)),
                )->buttonStyle(ButtonStyle::plain)->accessibilityLabel('Color ' . dechex($rgb))),
                Each(array_keys(self::WIDTHS))(fn(float $w) => Button(self::WIDTHS[$w], action: fn() => $s->easelStrokeWidth = $w)
                    ->buttonStyle($s->easelStrokeWidth === $w ? ButtonStyle::borderedProminent : ButtonStyle::borderless)->font(Font::caption)),
                Spacer(),
                TextField('Card title', text: $s->easelCardTitle)->labelsHidden()->frame(width: 120),
                TextField('Card note or URL…', text: $s->easelCardText)->labelsHidden()->frame(width: 160),
                Button('Add Card', systemImage: 'plus', action: fn() => $s->addCardToActiveEasel($s->easelCardTitle, $s->easelCardText))->buttonStyle(ButtonStyle::borderedProminent),
            ),
            ZStack(alignment: Alignment::topLeading)(
                $canvasLayer,
                Each($doc['cards'], id: 'id')(function (array $card) use ($s, $tool) {
                    $img = ($card['imagePath'] !== '' && is_file($card['imagePath'])) ? ($s->easelCardImage($card['imagePath'])) : null;
                    $cardView = VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
                        HStack()(
                            Text(verbatim: $card['title'])->font(Font::system(13, Weight::semibold))->lineLimit(1),
                            Spacer(),
                            $card['url'] !== '' ? Button(action: fn() => App::later(fn() => $s->refreshEaselSnapshot($card['id'])), label: Label('Refresh Snapshot', systemImage: 'arrow.clockwise'))->labelStyle(LabelStyle::iconOnly)->buttonStyle(ButtonStyle::borderless)->help('Refresh Live Snapshot') : null,
                            Button(action: fn() => $s->removeCardFromActiveEasel($card['id']), label: Image(systemName: 'xmark')->font(Font::system(10)))->buttonStyle(ButtonStyle::borderless),
                        ),
                        $img !== null ? Image($img)->resizable()->scaledToFit()->frame(maxWidth: 200, maxHeight: 120)->cornerRadius(8) : null,
                        $card['text'] !== '' ? Text(verbatim: $card['text'])->font(Font::system(12))->foregroundStyle(Color::secondary)->lineLimit(3) : null,
                        $card['url'] !== '' ? Button('Open Link', action: fn() => App::later(fn() => $s->openTab($card['url'], true)))->buttonStyle(ButtonStyle::borderless)->font(Font::caption) : null,
                    )->padding(10)->frame(width: 220)->background(Color::secondarySystemBackground)->cornerRadius(12)
                        ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
                        ->shadow(Color::black->opacity(0.14), radius: 8, y: 3)
                        ->offset(x: $card['x'], y: $card['y']);
                    if ($tool === 'select') {
                        $cardView->gesture(DragGesture(minimumDistance: 3)
                            ->onEnded(fn(DragGestureValue $v) => $s->moveEaselCard($card['id'], $card['x'] + $v->translation->width, $card['y'] + $v->translation->height)));
                    }
                    return $cardView;
                }),
            )->frame(maxWidth: INF, maxHeight: INF)->background(Color::primary->opacity(0.02))->cornerRadius(12)
                ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.08), 1)->allowsHitTesting(false)),
        )->padding(16)->frame(maxWidth: INF, maxHeight: INF)->background(Color::systemBackground)->cornerRadius(14)->padding(8)->id('easel-canvas-view');
    }
}
