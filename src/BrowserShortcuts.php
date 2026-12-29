<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Shortcuts\ShortcutRegistry;

/** AGC Browser shortcut action catalog delegating normalization/conflict checks to MyPHP\Shortcuts\ShortcutRegistry. */
final class BrowserShortcuts
{
    /** @var array<string, array{label:string,default:string}> */
    public const ACTIONS = [
        'new_tab' => ['label' => 'New Tab', 'default' => 'CmdOrCtrl+T'],
        'reopen_tab' => ['label' => 'Reopen Closed Tab', 'default' => 'CmdOrCtrl+Shift+T'],
        'pin_tab' => ['label' => 'Pin / Unpin Tab', 'default' => 'CmdOrCtrl+D'],
        'copy_url' => ['label' => 'Copy Current URL', 'default' => 'CmdOrCtrl+Shift+C'],
        'close_tab' => ['label' => 'Close Tab', 'default' => 'CmdOrCtrl+W'],
        'print' => ['label' => 'Print…', 'default' => 'CmdOrCtrl+P'],
        'capture_page' => ['label' => 'Capture Page Screenshot…', 'default' => 'CmdOrCtrl+Shift+P'],
        'toggle_sidebar' => ['label' => 'Toggle Sidebar', 'default' => 'CmdOrCtrl+S'],
        'split_add' => ['label' => 'Add Split View', 'default' => 'Ctrl+Shift+='], // Arc's New Split
        'new_easel' => ['label' => 'New Easel', 'default' => 'Ctrl+Shift+E'], // Arc's
        'command_bar' => ['label' => 'Open Command Bar', 'default' => 'CmdOrCtrl+L'],
        'mute_tab' => ['label' => 'Mute / Unmute Tab', 'default' => 'CmdOrCtrl+Shift+M'],
        'toggle_pip' => ['label' => 'Picture-in-Picture', 'default' => 'CmdOrCtrl+Shift+V'],
        'history' => ['label' => 'History…', 'default' => 'CmdOrCtrl+Y'],
        'library' => ['label' => 'Library…', 'default' => 'CmdOrCtrl+Shift+L'],
        'downloads' => ['label' => 'Downloads', 'default' => 'CmdOrCtrl+Shift+J'],
        'devtools' => ['label' => 'Toggle Developer Tools', 'default' => 'CmdOrCtrl+Alt+I'],
        'ai_assistant' => ['label' => 'Toggle AI Assistant', 'default' => 'CmdOrCtrl+Shift+A'],
    ];

    public const FIXED = [
        'settings' => 'CmdOrCtrl+,',
        'new_window' => 'CmdOrCtrl+N',
        'private_window' => 'CmdOrCtrl+Shift+N',
        'back' => 'CmdOrCtrl+[',
        'forward' => 'CmdOrCtrl+]',
        'reload' => 'CmdOrCtrl+R',
        'find' => 'CmdOrCtrl+F',
        'next_match' => 'CmdOrCtrl+G',
        'previous_match' => 'CmdOrCtrl+Shift+G',
    ];

    /** @var list<string> Commands also available in a temporary or private workspace. */
    public const BASIC = ['command_bar', 'new_tab', 'close_tab', 'reload', 'find'];
    private const REGULAR = [
        'settings',
        'new_window',
        'private_window',
        'back',
        'forward',
        'next_match',
        'previous_match',
        'reopen_tab',
        'toggle_sidebar',
        'history',
        'downloads',
        'print',
        'pin_tab',
    ];

    /** UIKit represents shifted letters in uppercase. Keep the existing Command-J alias.
     * @return list<array{string,int,string}>
     */
    public static function bindings(bool $regular, array $overrides): array
    {
        static $cache = [];
        $slot = (int) $regular;
        if (isset($cache[$slot]) && $cache[$slot][0] === $overrides) {
            return $cache[$slot][1];
        }
        $keys = [];
        if ($regular) {
            foreach (str_split('1234567890=-+') as $key) {
                $keys[$key] = $key;
            }
        }
        foreach ($regular ? [...self::BASIC, ...self::REGULAR] : self::BASIC as $action) {
            $accelerator = self::FIXED[$action] ?? self::resolve($action, $overrides);
            if (!preg_match('/^CmdOrCtrl\+(Shift\+)?([A-Z0-9,\[\]=\-])$/D', $accelerator, $parts)) {
                continue;
            }
            $key = $parts[1] === '' ? strtolower($parts[2]) : $parts[2];
            if ($parts[1] !== '' && strtolower($key) === $key || str_contains('ACVXZ', strtoupper($key))) {
                continue;
            }
            $keys[$key] = $action;
        }
        if ($regular && !isset($overrides['downloads'])) {
            $keys['j'] ??= 'downloads';
        }
        $bindings = [];
        foreach ($keys as $key => $action) {
            $key = (string) $key;
            $mods = \MyPHP\UI\Key::COMMAND | (strtolower($key) !== $key ? \MyPHP\UI\Key::SHIFT : 0);
            $bindings[] = [strtolower($key), $mods, $action];
        }
        $cache[$slot] = [$overrides, $bindings];
        return $bindings;
    }

    public static function hint(BrowserState $state, string $action): string
    {
        return \MyPHP\UI\DrawnMenu::shortcutText(str_replace(
            'CmdOrCtrl',
            PHP_OS_FAMILY === 'Darwin' ? 'Super' : 'Ctrl',
            self::FIXED[$action] ?? $state->shortcutFor($action),
        ));
    }

    public static function normalize(string $input): ?string
    {
        return ShortcutRegistry::normalize($input);
    }

    /** @param array<string,string> $overrides */
    public static function conflict(string $actionId, string $accel, array $overrides): ?string
    {
        return ShortcutRegistry::conflict($actionId, $accel, self::ACTIONS, $overrides);
    }

    /** @param array<string,string> $overrides */
    public static function resolve(string $actionId, array $overrides): string
    {
        return ShortcutRegistry::resolve($actionId, self::ACTIONS, $overrides);
    }
}
