<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** One bounded, ordered map per regular iPad profile. No URLs or permissions. */
#[Model, Unique(['profile'])]
final class BrowserSiteDisplay
{
    use PersistentModel;

    public function __construct(
        public string $profile,
        public string $modes,
    ) {}

    public static function validate(array $modes): array
    {
        if (count($modes) > 64) {
            throw new \InvalidArgumentException('Too many site display choices');
        }
        foreach ($modes as $host => $mode) {
            if (
                !is_string($host)
                || !preg_match('/^[a-z0-9.-]+\.[a-z][a-z-]+$/D', $host)
                || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !in_array($mode, ['desktop', 'mobile'], true)
            ) {
                throw new \InvalidArgumentException('Invalid site display choice');
            }
        }
        return $modes;
    }
}
