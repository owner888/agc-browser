<?php
declare(strict_types=1);

namespace AgcBrowser;

/** Customizable keyboard shortcuts registry, validation and conflict detection (ref: Nook KeyboardShortcutManager). */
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
        'split_add' => ['label' => 'Add Split View', 'default' => 'CmdOrCtrl+Shift+D'],
        'command_bar' => ['label' => 'Open Command Bar', 'default' => 'CmdOrCtrl+L'],
        'mute_tab' => ['label' => 'Mute / Unmute Tab', 'default' => 'CmdOrCtrl+Shift+M'],
        'toggle_pip' => ['label' => 'Picture-in-Picture', 'default' => 'CmdOrCtrl+Shift+V'],
        'history' => ['label' => 'History…', 'default' => 'CmdOrCtrl+Y'],
        'library' => ['label' => 'Library…', 'default' => 'CmdOrCtrl+Shift+L'],
        'downloads' => ['label' => 'Downloads', 'default' => 'CmdOrCtrl+Shift+J'],
        'devtools' => ['label' => 'Toggle Developer Tools', 'default' => 'CmdOrCtrl+Alt+I'],
        'ai_assistant' => ['label' => 'Toggle AI Assistant', 'default' => 'CmdOrCtrl+Shift+A'],
    ];

    /** Normalizes and validates a menu accelerator (requires at least one modifier + key). */
    public static function normalize(string $input): ?string
    {
        $raw = trim($input);
        if ($raw === '' || strlen($raw) > 40) { return null; }
        $parts = array_values(array_filter(array_map('trim', explode('+', $raw)), static fn(string $p) => $p !== ''));
        if (count($parts) < 2) { return null; }
        $key = array_pop($parts);
        $mods = [];
        foreach ($parts as $m) {
            $canon = match (strtolower($m)) {
                'cmd', 'command', 'cmdorctrl', 'super' => 'CmdOrCtrl',
                'ctrl', 'control' => 'Ctrl',
                'alt', 'opt', 'option' => 'Alt',
                'shift' => 'Shift',
                default => null,
            };
            if ($canon === null) { return null; }
            $mods[$canon] = true;
        }
        if ($mods === []) { return null; }
        $keyNorm = strlen($key) === 1 ? strtoupper($key) : ucfirst(strtolower($key));
        if (preg_match('/^(?:[A-Z0-9.,\/\[\]\-;=]|Tab|Escape|Return|Space|Up|Down|Left|Right)$/', $keyNorm) !== 1) {
            return null;
        }
        $ordered = [];
        foreach (['CmdOrCtrl', 'Ctrl', 'Alt', 'Shift'] as $ord) {
            if (isset($mods[$ord])) { $ordered[] = $ord; }
        }
        $ordered[] = $keyNorm;
        return implode('+', $ordered);
    }

    /** Returns the conflicting action ID if another action already uses $accel, else null.
     * @param array<string,string> $overrides */
    public static function conflict(string $actionId, string $accel, array $overrides): ?string
    {
        $norm = self::normalize($accel);
        if ($norm === null) { return null; }
        foreach (self::ACTIONS as $id => $meta) {
            if ($id === $actionId) { continue; }
            $effective = $overrides[$id] ?? $meta['default'];
            if (strcasecmp($effective, $norm) === 0) { return $id; }
        }
        return null;
    }

    /** @param array<string,string> $overrides */
    public static function resolve(string $actionId, array $overrides): string
    {
        return $overrides[$actionId] ?? (self::ACTIONS[$actionId]['default'] ?? '');
    }
}
