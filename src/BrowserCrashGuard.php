<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\{App, Logger};

/**
 * Chrome's and Arc's guard against a crash loop: a run that does not quit cleanly leaves its marker, so the next launch
 * restores the tabs without loading them (a page that crashed the browser would crash it again as the restored tabs warm)
 * and says which sites the last run opened just before it ended. The marker keeps only the hosts of the last pages a
 * regular window committed, on this Mac, in the app's data folder; any run that quits cleanly removes it.
 */
final class BrowserCrashGuard
{
    private const KEEP = 5;

    private static ?string $file = null;
    /** @var list<string> this run's hosts, the newest first */
    private static array $hosts = [];
    /** @var ?list<string> the hosts the last run opened last, the newest first; null when it ended cleanly */
    private static ?array $previous = null;
    private static bool $handled = false;
    private static ?Closure $unlistenQuit = null;
    private static bool $shutdownRegistered = false;

    /** At launch, before the first window: reads the last run's marker and leaves this run's in $dir. */
    public static function start(string $dir): void
    {
        self::$file = "$dir/running.json";
        self::$hosts = [];
        self::$previous = null;
        self::$handled = false;
        if (is_file(self::$file)) {
            $data = json_decode((string) file_get_contents(self::$file), true);
            self::$previous = is_array($data['hosts'] ?? null)
                ? array_values(array_filter($data['hosts'], 'is_string'))
                : [];
            Logger::warn('Browser did not quit cleanly last time; the restored tabs wait to be chosen', 'browser');
        }
        self::write();
        if (self::$unlistenQuit !== null) {
            (self::$unlistenQuit)();
        }
        // macOS quits via [NSApp terminate:] after App::onQuit without PHP's shutdown stage.
        self::$unlistenQuit = App::onQuit(self::finish(...));
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(self::finish(...));
        }
    }

    /** Removes this run's marker on a clean exit. */
    public static function finish(): void
    {
        if (self::$file === null) {
            return;
        }
        $file = self::$file;
        self::$file = null;
        if (is_file($file) && !unlink($file)) {
            Logger::warn('Browser crash guard marker could not be removed', 'browser');
        }
    }

    /** Whether the last run ended without quitting, for the first window of this one only: it asks once. */
    public static function takeUncleanExit(): ?array
    {
        if (self::$handled || self::$previous === null) {
            return null;
        }
        self::$handled = true;
        return self::$previous;
    }

    /** A regular window's page committed $url: its host leads the marker's. */
    public static function committed(string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (self::$file === null || $host === '') {
            return;
        }
        self::$hosts = array_slice(array_values(array_unique([$host, ...self::$hosts])), 0, self::KEEP);
        self::write();
    }

    private static function write(): void
    {
        if (file_put_contents(self::$file, json_encode(['hosts' => self::$hosts])) === false) {
            Logger::warn('Browser crash guard marker could not be written', 'browser');
        }
    }
}
