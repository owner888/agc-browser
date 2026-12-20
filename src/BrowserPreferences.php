<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Unique;

/** Shared regular-window defaults, outside Chromium storage. */
#[Model, Unique(['key'])]
final class BrowserPreferences
{
    use PersistentModel;

    public const SEARCH_ENGINES = [
        'google' => ['label' => 'Google', 'template' => 'https://www.google.com/search?q={q}'],
        'duckduckgo' => ['label' => 'DuckDuckGo', 'template' => 'https://duckduckgo.com/?q={q}'],
        'bing' => ['label' => 'Bing', 'template' => 'https://www.bing.com/search?q={q}'],
        'kagi' => ['label' => 'Kagi', 'template' => 'https://kagi.com/search?q={q}'],
        'baidu' => ['label' => 'Baidu', 'template' => 'https://www.baidu.com/s?wd={q}'],
    ];

    public string $key = 'browser';
    public float $sidebarWidth = 260.0;

    public const IDLE_UNLOAD_OPTIONS = [
        0 => 'Never',
        15 => '15 minutes',
        30 => '30 minutes',
        60 => '1 hour',
        120 => '2 hours',
    ];
    public const AUTO_ARCHIVE_OPTIONS = [
        0 => 'Never',
        12 => '12 hours',
        24 => '24 hours',
        72 => '3 days',
        168 => '7 days',
        720 => '30 days',
    ];

    public string $searchEngine = 'google';
    public bool $restoreSession = true;
    /** Nook's StartupLoadMode (BrowserState::STARTUP_LOAD_MODES): what loads at startup besides the last tab. */
    public string $startupLoadMode = 'favoritesAndSpace';
    public int $idleUnloadMinutes = 30;
    public int $autoArchiveHours = 12;
    public bool $onboardingCompleted = false;
    public string $siteZoomJson = '{}';
    public string $routingRulesJson = '[]';
    public string $siteSearchesJson = '[]';
    public bool $allowLauncherUrls = false;
    public bool $externalLinksInMiniWindow = false;
    public bool $adBlockerEnabled = true;
    public bool $stripTrackingParams = true;
    public string $adBlockerAllowlistJson = '[]';
    public string $enabledFilterListsJson = '["easylist","easyprivacy","peter-lowes","ublock-filters"]';
    public int $filterListsUpdatedAt = 0;
    public string $boostsJson = '[]';
    public string $siteTweaksJson = '{}';
    public bool $aiAssistantEnabled = false;
    public string $aiProvider = 'openai';
    public string $aiEndpoint = 'https://api.openai.com/v1/chat/completions';
    public string $aiModel = 'gpt-4o-mini';
    public bool $devMcpEnabled = false;
    public string $extensionsJson = '[]';
    public string $shortcutsJson = '{}';
    public string $mcpServersJson = '[]';
    public bool $tidyTabTitles = false;
    public bool $tidyDownloads = false;
    public bool $autoPiP = false;
    public string $liveGithubRepo = '';
    public string $appIcon = BrowserAppIcons::DEFAULT;
    public bool $warnBeforeQuitting = true;
    /** The language the browser shows, a key of languages(); '' follows the system's. */
    public string $language = '';

    /** The languages the browser is written in, the catalogs of locales/, each by the name it calls itself ("日本語"). @return array<string, string> */
    public static function languages(): array
    {
        $out = [];
        foreach (\MyPHP\App::languages() as $tag) {
            $out[$tag] = \MyPHP\I18n::autonym($tag);
        }
        return $out;
    }
}
