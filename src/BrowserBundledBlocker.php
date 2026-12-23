<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\{App, Logger};
use MyPHP\Native\Bundle;
use MyPHP\Plugins\Chromium\Runtime;
use RuntimeException;

/** One generation per policy for the regular profiles owned by this application. */
final class BrowserBundledBlocker
{
    /** @var array<string, ?string> */
    private array $started = [];
    private string $generation = '';
    private bool $enabled = true;
    /** @var list<string> */
    private array $exceptions = [];

    public static function fromBundle(): ?self
    {
        $resources = Bundle::resources();
        return $resources !== null && is_dir($resources . '/AGCBundledUBlockOrigin') ? new self() : null;
    }

    /** @param list<string> $exceptions */
    public function configure(bool $enabled, array $exceptions): void
    {
        if ($this->generation !== '' && $enabled === $this->enabled && $exceptions === $this->exceptions) {
            return;
        }
        $this->generation = bin2hex(random_bytes(16));
        $this->enabled = $enabled;
        $this->exceptions = $exceptions;
        foreach ($this->started as $profile) {
            $this->awaitPolicy($profile);
        }
    }

    /** Call after preparing the regular context and before creating its first WebView. */
    public function beforeNavigation(?string $profile): void
    {
        if (!array_key_exists($profile ?? '', $this->started)) {
            if (!Runtime::loadBundledBlocker($profile)) {
                throw new RuntimeException('uBlock Origin: component unavailable');
            }
            $this->started[$profile ?? ''] = $profile;
        }
        $this->awaitPolicy($profile);
    }

    private function awaitPolicy(?string $profile): void
    {
        $start = hrtime(true);
        do {
            // Yield to the engine as in Profile::prepare. Re-read the current
            // policy after each yield: a newer settings change wins.
            $status = Runtime::bundledBlockerPolicy($profile, $this->generation, $this->enabled, $this->exceptions);
            if ($status === true) {
                if ((hrtime(true) - $start) > 10_000_000) {
                    Logger::info('uBlock Origin ready in ' . round((hrtime(true) - $start) / 1e6) . 'ms', 'browser');
                }
                return;
            }
            if ($status === false) {
                break;
            }
            App::sleep(0.025);
        } while ((hrtime(true) - $start) < 15_000_000_000);
        unset($this->started[$profile ?? '']);
        throw new RuntimeException('uBlock Origin: filter engine not ready');
    }
}
