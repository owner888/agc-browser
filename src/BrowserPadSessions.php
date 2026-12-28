<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Native\ObjC;
use RuntimeException;

/** Scene order is not stable. UIKit owns session lifetime even while disconnected. */
final class BrowserPadSessions
{
    public static function open(): array
    {
        $app = ObjC::msg('p:', ObjC::cls('UIApplication'), 'sharedApplication');
        $sessions = ObjC::msg('p:', $app, 'openSessions');
        $iterator = ObjC::msg('p:', $sessions, 'objectEnumerator');
        $ids = [];
        while (($session = ObjC::msg('p:', $iterator, 'nextObject')) !== null) {
            $ids[ObjC::phpStr(ObjC::msg('p:', $session, 'persistentIdentifier'))] = $session;
        }
        return $ids;
    }

    /** Ask UIKit for retained, disconnected workspaces only. Never create replacements. */
    public static function reconnect(string $root, string $connected): void
    {
        $dir = $root . '/WindowTabs';
        $owner = file_get_contents($dir . '/primary');
        foreach (self::open() as $id => $session) {
            if ($id === $connected || ObjC::msg('p:', $session, 'scene') !== null) {
                continue;
            }
            $key = hash('sha256', $id);
            if ($key === $owner || is_file("$dir/$key.json")) {
                $request = ObjC::msg(
                    'p:p',
                    ObjC::cls('UISceneSessionActivationRequest'),
                    'requestWithSession:',
                    $session,
                );
                $app = ObjC::msg('p:', ObjC::cls('UIApplication'), 'sharedApplication');
                ObjC::msg('v:pp', $app, 'activateSceneSessionForRequest:errorHandler:', $request, null);
            }
        }
    }

    /** Null selects the original workspace. Never promote a restored auxiliary window. */
    public static function snapshot(string $root, string $id, array $open, array $connected = []): ?string
    {
        // UIKit may omit an attached peer during reconnection. Never reclaim
        // its catalog or prune its snapshot until the window actually closes.
        $open = array_values(array_unique(array_merge($open, $connected)));
        if ($id === '' || !in_array($id, $open, true)) {
            throw new RuntimeException('Unknown window');
        }
        $dir = $root . '/WindowTabs';
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new RuntimeException('Cannot create window storage');
        }
        $key = hash('sha256', $id);
        $active = array_map(static fn(string $s) => hash('sha256', $s), $open);
        $primary = $dir . '/primary';
        $owner = is_file($primary) ? file_get_contents($primary) : null;
        $path = "$dir/$key.json";
        foreach (glob("$dir/*.json") ?: [] as $file) {
            if (!in_array(basename($file, '.json'), $active, true)) {
                unlink($file);
            }
        }
        if (!in_array($owner, $active, true) && !is_file($path)) {
            self::replace($primary, $key);
            $owner = $key;
        }
        return $owner === $key ? null : $path;
    }

    public static function replace(string $file, string $data): void
    {
        // Atomic replacement needs room for the whole new snapshot beside the old one.
        $available = @disk_free_space(dirname($file));
        if ($available !== false && $available < strlen($data)) {
            throw new RuntimeException('Insufficient space to save window');
        }
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $file)) {
            if (is_file($tmp)) {
                unlink($tmp);
            }
            throw new RuntimeException('Cannot save window');
        }
    }
}
