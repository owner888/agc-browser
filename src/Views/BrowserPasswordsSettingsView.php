<?php

declare(strict_types=1);

namespace AgcBrowser;

use ButtonRole;
use ButtonStyle;
use Color;
use ControlSize;
use Font;
use HorizontalAlignment;
use LabelStyle;
use MyPHP\App;
use MyPHP\Plugins\Chromium\PasswordEntry;
use MyPHP\UI\Declarative\{Binding, View};
use ToggleStyle;
use Weight;

/** Settings › Passwords pane: Chromium profile password preferences, Touch ID–gated vault list, add/edit/delete, declined sites & CSV. */
final class BrowserPasswordsSettingsView
{
    /** @return list<View> */
    public static function sections(BrowserState $s): array
    {
        $offerBinding = new Binding(
            fn() => $s->passwordsOfferToSave,
            fn(bool $v) => $s->setPasswordsOfferToSave($v),
        );
        $autoSignInBinding = new Binding(
            fn() => $s->passwordsAutoSignIn,
            fn(bool $v) => $s->setPasswordsAutoSignIn($v),
        );
        $filtered = $s->filteredPasswords();
        $saved = $filtered['saved'];
        $blocked = $filtered['blocked'];
        $unlocked = $s->isPasswordsUnlocked();
        $profileName = $s->profiles->name($s->activeProfile());

        $sections = [];

        if (!$s->passwordsSupported) {
            $sections[] = Section()(
                VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                    HStack(spacing: 6)(
                        Image(systemName: 'info.circle.fill')
                            ->font(Font::system(13))
                            ->foregroundStyle(Color::orange),
                        Text('Password Manager bridge awaiting Chromium codecs-3 build')
                            ->font(Font::system(12, Weight::semibold)),
                    ),
                    Text(
                        'Autofill preferences below apply immediately. Save prompts and Login Data management activate automatically once the cef-158.0.7-codecs-3 Chromium framework is installed.',
                    )
                        ->font(Font::system(11))
                        ->foregroundStyle(Color::secondary),
                )->id('passwords-bridge-notice'),
            );
        }

        $sections[] = Section(header: String(localized: 'Preferences'))(
            HStack(spacing: 8)(
                Text('Profile')->font(Font::system(12))->foregroundStyle(Color::secondary),
                Text(verbatim: $profileName)->font(Font::system(12, Weight::semibold)),
                Spacer(),
                $unlocked
                    ? Button('Lock', systemImage: 'lock.fill', action: fn() => App::later(fn() => $s->lockPasswords()))
                        ->buttonStyle(ButtonStyle::bordered)
                        ->controlSize(ControlSize::small)
                    : Text('Locked (Touch ID / Password required)')
                        ->font(Font::system(11))
                        ->foregroundStyle(Color::secondary),
            ),
            Toggle('Offer to save passwords', isOn: $offerBinding)
                ->toggleStyle(ToggleStyle::switch)
                ->controlSize(ControlSize::small),
            Toggle('Auto sign-in', isOn: $autoSignInBinding)
                ->toggleStyle(ToggleStyle::switch)
                ->controlSize(ControlSize::small),
        );

        if ($s->passwordsAdding || $s->passwordsEditingKey !== null) {
            $editing = $s->passwordsEditingKey !== null;
            $sections[] = Section(header: String(localized: $editing ? 'Edit Password' : 'Add Password'))(
                VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
                    $editing
                        ? HStack()(
                            Text('Website')->font(Font::system(12))->foregroundStyle(Color::secondary),
                            Spacer(),
                            Text(verbatim: $s->passwordFormUrl)->font(Font::system(12, Weight::medium))->lineLimit(1),
                        )
                        : TextField('Website URL', text: $s->passwordFormUrl)
                            ->labelsHidden()
                            ->frame(maxWidth: INF)
                            ->id('password-form-url'),
                    TextField('Username', text: $s->passwordFormUsername)
                        ->labelsHidden()
                        ->frame(maxWidth: INF)
                        ->id('password-form-username'),
                    HStack(spacing: 6)(
                        $s->passwordFormReveal
                            ? TextField('Password', text: $s->passwordFormPassword)
                                ->labelsHidden()
                                ->frame(maxWidth: INF)
                                ->id('password-form-password-plain')
                            : SecureField('Password', text: $s->passwordFormPassword)
                                ->labelsHidden()
                                ->frame(maxWidth: INF)
                                ->id('password-form-password-secure'),
                        Button(
                            action: fn() => App::later(function () use ($s): void {
                                $s->passwordFormReveal = !$s->passwordFormReveal;
                            }),
                            label: Label(
                                $s->passwordFormReveal ? 'Hide Password' : 'Show Password',
                                systemImage: $s->passwordFormReveal ? 'eye.slash' : 'eye',
                            ),
                        )
                            ->labelStyle(LabelStyle::iconOnly)
                            ->buttonStyle(ButtonStyle::borderless),
                    ),
                    TextField('Note (optional)', text: $s->passwordFormNote)
                        ->labelsHidden()
                        ->frame(maxWidth: INF)
                        ->id('password-form-note'),
                    $s->passwordFormError !== ''
                        ? Text(verbatim: $s->passwordFormError)
                            ->font(Font::system(11))
                            ->foregroundStyle(Color::red)
                        : null,
                    HStack(spacing: 8)(
                        Button('Cancel', action: fn() => App::later(fn() => $s->cancelPasswordForm()))
                            ->buttonStyle(ButtonStyle::bordered),
                        Spacer(),
                        Button($editing ? 'Update' : 'Save', action: fn() => App::later(
                            fn() => $s->savePasswordForm(),
                        ))
                            ->buttonStyle(ButtonStyle::borderedProminent)
                            ->disabled($s->passwordFormPassword === ''),
                    ),
                )->id('password-form-editor'),
            );
        }

        $toolbar = HStack(spacing: 8)(
            TextField('Search passwords…', text: $s->passwordsQuery)
                ->labelsHidden()
                ->frame(maxWidth: INF)
                ->id('passwords-search'),
            Button('Add…', systemImage: 'plus', action: fn() => App::later(fn() => $s->startAddPassword()))
                ->buttonStyle(ButtonStyle::bordered)
                ->controlSize(ControlSize::small)
                ->disabled(!$s->passwordsSupported),
            Button('Import CSV…', action: fn() => App::later(fn() => App::go($s->importPasswordsCsv(...))))
                ->buttonStyle(ButtonStyle::bordered)
                ->controlSize(ControlSize::small)
                ->disabled(!$s->passwordsSupported),
            Button('Export CSV…', action: fn() => App::later(fn() => $s->exportPasswordsCsv()))
                ->buttonStyle(ButtonStyle::bordered)
                ->controlSize(ControlSize::small)
                ->disabled(!$s->passwordsSupported || $saved === []),
            Button(
                action: fn() => App::later(fn() => $s->refreshPasswords()),
                label: Label('Refresh', systemImage: 'arrow.clockwise'),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->help('Refresh'),
        );

        $savedRows = [$toolbar];
        if ($s->passwordsError !== '') {
            $savedRows[] = Text(verbatim: $s->passwordsError)
                ->font(Font::system(12))
                ->foregroundStyle(Color::red);
        } elseif ($s->passwordsLoading) {
            $savedRows[] = Text('Loading passwords…')
                ->font(Font::system(12))
                ->foregroundStyle(Color::secondary);
        } elseif ($saved === []) {
            $savedRows[] = Text($s->passwordsQuery !== '' ? 'No matching passwords.' : 'No saved passwords yet.')
                ->font(Font::system(12))
                ->foregroundStyle(Color::secondary);
        } else {
            foreach ($saved as $entry) {
                $savedRows[] = self::savedRow($s, $entry);
            }
        }
        $sections[] = Section(header: String(localized: 'Saved Passwords ({n})', n: count($saved)))(...$savedRows);

        if ($blocked !== []) {
            $blockedRows = [];
            foreach ($blocked as $entry) {
                $blockedRows[] = HStack(spacing: 8)(
                    Image(systemName: 'key.slash')
                        ->font(Font::system(12))
                        ->foregroundStyle(Color::secondary),
                    Text(verbatim: $entry->host())
                        ->font(Font::system(12, Weight::medium))
                        ->lineLimit(1),
                    Spacer(),
                    Button('Remove', role: ButtonRole::destructive, action: fn() => App::later(
                        fn() => $s->deletePasswordEntry($entry),
                    ))
                        ->buttonStyle(ButtonStyle::borderless)
                        ->font(Font::system(11, Weight::medium)),
                )->id('blocked-pw-' . substr($entry->key(), 0, 12));
            }
            $sections[] = Section(header: String(localized: 'Declined Sites ({n})', n: count($blocked)))(
                ...$blockedRows,
            );
        }

        return $sections;
    }

    private static function savedRow(BrowserState $s, PasswordEntry $entry): View
    {
        $key = $entry->key();
        $revealed = $s->isPasswordsUnlocked() && $s->passwordsRevealedKey === $key;
        return HStack(spacing: 8)(
            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                HStack(spacing: 6)(
                    Text(verbatim: $entry->host())
                        ->font(Font::system(13, Weight::semibold))
                        ->lineLimit(1),
                    $entry->username !== ''
                        ? Text(verbatim: $entry->username)
                            ->font(Font::system(12))
                            ->foregroundStyle(Color::secondary)
                            ->lineLimit(1)
                        : null,
                ),
                HStack(spacing: 8)(
                    Text(verbatim: $revealed ? $entry->password : BrowserPasswords::maskPassword($entry->password))
                        ->font(Font::system(12))
                        ->foregroundStyle($revealed ? Color::primary : Color::secondary)
                        ->lineLimit(1),
                    $entry->note !== ''
                        ? Text(verbatim: $entry->note)
                            ->font(Font::system(11))
                            ->foregroundStyle(Color::secondary->opacity(0.75))
                            ->lineLimit(1)
                        : null,
                ),
            ),
            Spacer(minLength: 4),
            Button(
                action: fn() => App::later(fn() => $s->toggleRevealPassword($key)),
                label: Label(
                    $revealed ? 'Hide Password' : 'Show Password',
                    systemImage: $revealed ? 'eye.slash' : 'eye',
                ),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->help($revealed ? 'Hide Password' : 'Show Password'),
            $entry->username !== ''
                ? Button(
                    action: fn() => App::later(fn() => $s->copyPasswordUsername($entry)),
                    label: Label('Copy Username', systemImage: 'person.crop.circle'),
                )
                    ->labelStyle(LabelStyle::iconOnly)
                    ->buttonStyle(ButtonStyle::borderless)
                    ->help('Copy Username')
                : null,
            Button(
                action: fn() => App::later(fn() => $s->copyPasswordSecret($entry)),
                label: Label('Copy Password', systemImage: 'doc.on.doc'),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->help('Copy Password'),
            Button(
                action: fn() => App::later(fn() => $s->startEditPassword($entry)),
                label: Label('Edit', systemImage: 'pencil'),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->help('Edit'),
            Button(
                role: ButtonRole::destructive,
                action: fn() => App::later(fn() => $s->deletePasswordEntry($entry)),
                label: Label('Delete', systemImage: 'trash'),
            )
                ->labelStyle(LabelStyle::iconOnly)
                ->buttonStyle(ButtonStyle::borderless)
                ->help('Delete'),
        )->id('saved-pw-' . substr($key, 0, 12));
    }
}
