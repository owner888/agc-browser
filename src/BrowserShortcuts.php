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
