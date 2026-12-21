<?php

declare(strict_types=1);

namespace AgcBrowser;

use Alignment;
use ButtonStyle;
use Color;
use Font;
use HorizontalAlignment;
use KeyEquivalent;
use KeyPressResult;
use LabelStyle;
use MyPHP\App;
use MyPHP\UI\Declarative\View;
use VerticalAlignment;
use Weight;

/**
 * Chromium-style macOS Save / Update Password popover anchored at the top-right of the browser window.
 * Matches Chrome's PasswordSaveUpdateView hierarchy: key badge, title + close, origin host, editable username,
 * revealable password, and Never/No thanks + prominent Save/Update buttons.
 */
final class BrowserPasswordPromptView
{
    public static function overlay(BrowserState $s): ?View
    {
        $prompt = $s->passwordPrompt;
        if ($prompt === null) {
            return null;
        }
        $isUpdate = $prompt['isUpdate'];
        $title = $isUpdate ? 'Update password?' : 'Save password?';
        $primaryLabel = $isUpdate ? 'Update' : 'Save';
        $secondaryLabel = $isUpdate ? 'No thanks' : 'Never';
        $card = VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            HStack(spacing: 8)(
                Image(systemName: 'key.fill')
                    ->font(Font::system(13, Weight::semibold))
                    ->foregroundStyle(Color::accentColor)
                    ->frame(width: 26, height: 26)
                    ->background(RoundedRectangle(cornerRadius: 7)->fill(Color::accentColor->opacity(0.14))),
                VStack(alignment: HorizontalAlignment::leading, spacing: 1)(
                    Text($title)->font(Font::system(14, Weight::semibold)),
                    Text(verbatim: $prompt['host'])
                        ->font(Font::system(11))
                        ->foregroundStyle(Color::secondary)
                        ->lineLimit(1),
                ),
                Spacer(),
                Button(
                    action: fn() => App::later(fn() => $s->dismissPasswordPrompt()),
                    label: Label('Dismiss', systemImage: 'xmark'),
                )
                    ->labelStyle(LabelStyle::iconOnly)
                    ->buttonStyle(ButtonStyle::borderless)
                    ->help('Dismiss'),
            ),
            VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                Text('Username')->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                TextField('Username', text: $s->passwordPromptUsername)
                    ->labelsHidden()
                    ->frame(maxWidth: INF)
                    ->id('password-prompt-username'),
            ),
            VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                Text('Password')->font(Font::system(11, Weight::medium))->foregroundStyle(Color::secondary),
                HStack(spacing: 6)(
                    $s->passwordPromptReveal
                        ? TextField('Password', text: $s->passwordPromptPassword)
                            ->labelsHidden()
                            ->frame(maxWidth: INF)
                            ->id('password-prompt-password-plain')
                        : SecureField('Password', text: $s->passwordPromptPassword)
                            ->labelsHidden()
                            ->frame(maxWidth: INF)
                            ->id('password-prompt-password-secure'),
                    Button(
                        action: fn() => App::later(fn() => $s->togglePasswordPromptReveal()),
                        label: Label(
                            $s->passwordPromptReveal ? 'Hide Password' : 'Show Password',
                            systemImage: $s->passwordPromptReveal ? 'eye.slash' : 'eye',
                        ),
                    )
                        ->labelStyle(LabelStyle::iconOnly)
                        ->buttonStyle(ButtonStyle::borderless)
                        ->help($s->passwordPromptReveal ? 'Hide Password' : 'Show Password'),
                ),
            ),
            HStack(spacing: 8)(
                Button($secondaryLabel, action: fn() => App::later(
                    fn() => $isUpdate ? $s->dismissPasswordPrompt() : $s->neverPasswordPrompt(),
                ))
                    ->buttonStyle(ButtonStyle::bordered)
                    ->id('password-prompt-secondary'),
                Spacer(),
                Button($primaryLabel, action: fn() => App::later(fn() => $s->acceptPasswordPrompt()))
                    ->buttonStyle(ButtonStyle::borderedProminent)
                    ->disabled($s->passwordPromptPassword === '')
                    ->id('password-prompt-save'),
            ),
        )
            ->padding(14)
            ->frame(width: 320)
            ->background(Color::secondarySystemBackground)
            ->cornerRadius(12)
            ->overlay(
                RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.14), 1)->allowsHitTesting(false),
            )
            ->shadow(Color::black->opacity(0.32), radius: 18, y: 8)
            ->onKeyPress(KeyEquivalent::escape, function () use ($s) {
                $s->dismissPasswordPrompt();
                return KeyPressResult::handled;
            })
            ->id('password-prompt-card');

        return VStack(alignment: HorizontalAlignment::trailing, spacing: 0)(
            Spacer()->frame(height: 14)->allowsHitTesting(false),
            HStack(alignment: VerticalAlignment::top, spacing: 0)(
                Spacer()->allowsHitTesting(false),
                $card,
                Spacer()->frame(width: 14)->allowsHitTesting(false),
            ),
            Spacer()->allowsHitTesting(false),
        )->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topTrailing);
    }
}
