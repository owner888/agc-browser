<?php

declare(strict_types=1);

use MyPHP\App;

// Same query and actions in either arrangement. The detail, not the device
// orientation, determines whether the controls fit beside the field.
return function () {
    $fields = [
        TextField(
            'Find in page',
            text: $this->find->query,
            prompt: 'Find in page',
        )
            ->labelsHidden()
            ->frame(width: 190)
            ->focused($this->find->focused)
            ->onSubmit(fn() => App::later(
                fn() => $this->searchFind(true),
            ))
            ->onKeyPress(KeyEquivalent::escape, function () {
                App::later(fn() => $this->closeFind());
                return KeyPressResult::handled;
            })
            ->onChange(
                of: $this->find->query,
                action: fn() => App::later(
                    fn() => $this->searchFind(),
                ),
            ),
        Text(
            verbatim: $this->find->searching
                ? '…'
                : (
                    $this->find->query === ''
                        ? ''
                        : $this->find->active . ' / ' . $this->find->matches
                ),
        )
            ->foregroundStyle(Color::secondary)
            ->frame(width: 58),
    ];
    $buttons = [
        Toggle(
            'Match Case',
            isOn: $this->find->matchCase,
        )
            ->toggleStyle(ToggleStyle::checkbox)
            ->onChange(
                of: $this->find->matchCase,
                action: fn() => App::later(
                    fn() => $this->searchFind(),
                ),
            ),
        Button(
            action: fn() => App::later(
                fn() => $this->searchFind(true, true),
            ),
            label: Label(
                'Previous Match',
                systemImage: 'chevron.up',
            ),
        )
            ->disabled(!$this->find->canAdvance())
            ->help('Previous Match'),
        Button(
            action: fn() => App::later(
                fn() => $this->searchFind(true),
            ),
            label: Label(
                'Next Match',
                systemImage: 'chevron.down',
            ),
        )
            ->disabled(!$this->find->canAdvance())
            ->help('Next Match'),
        !$this->isPrivate() && $this->aiAssistantEnabled && trim($this->find->query) !== ''
            ? Button(
                'Ask AI',
                systemImage: 'sparkles',
                action: fn() => App::later(
                    fn() => $this->askOnPage(),
                ),
            )
                ->buttonStyle(ButtonStyle::bordered)
                ->disabled($this->find->asking)
            : null,
        Button(
            action: fn() => App::later(
                fn() => $this->closeFind(),
            ),
            label: Label(
                'Close Find',
                systemImage: 'xmark',
            ),
        )->help('Close Find'),
    ];
    $style = fn($bar) => $bar
        ->padding(Edge::horizontal, 12)
        ->padding(Edge::vertical, 8)
        ->buttonStyle(ButtonStyle::borderless)
        ->labelStyle(LabelStyle::iconOnly)
        ->background(Color::secondarySystemBackground)
        ->cornerRadius(12)
        ->overlay(
            RoundedRectangle(cornerRadius: 12)
                ->stroke(
                    Color::primary->opacity(0.14),
                    1,
                )
                ->allowsHitTesting(false),
        )
        ->shadow(
            Color::black->opacity(0.24),
            radius: 14,
            y: 4,
        )
        ->id('find-bar')
        ->frame(maxWidth: INF, alignment: Alignment::trailing);
    return ViewThatFits(in: Axis::horizontal)(
        $style(HStack(spacing: 8)(...$fields, ...$buttons))->frame(idealWidth: 516),
        $style(VStack(spacing: 4)(
            HStack(spacing: 8)(...$fields),
            HStack(spacing: 8)(...$buttons),
        )),
    );
};
