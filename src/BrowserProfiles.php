<?php

declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{FetchDescriptor, ModelConfiguration, ModelContainer, ModelContext, SortDescriptor};
use MyPHP\Plugins\Chromium\{NamedProfileResetResult, Profile};
use RuntimeException;

/** Persistent stable identities; default null is the original CEF context. */
final class BrowserProfiles
{
    /** @var array<string,BrowserProfileRecord> */
    public array $items = [];
    private ?BrowserSpaces $spaces = null;
    private ?BrowserSavedItems $savedItems = null;
    private ?BrowserSessionTabs $sessionTabs = null;
    private ?BrowserSessionWindows $sessionWindows = null;
    private ?BrowserHistory $history = null;
    private ?BrowserDownloadHistory $downloadHistory = null;
    private ?BrowserArchive $archive = null;
    private ?BrowserNotes $notes = null;
    private ?BrowserPreferences $preferences = null;
    /** @var array<string, mixed> memoized decoded JSON preference arrays (invalidated on write) */
    private array $jsonCache = [];

    public function __construct(
        private readonly ModelContext $context,
        public readonly bool $webKitWorkspace = false,
    ) {
        foreach ($context->fetch(new FetchDescriptor(BrowserProfileRecord::class, sortBy: [new SortDescriptor(
            'name',
        )])) as $row) {
            if (!Profile::validId($row->storeId) || $row->name !== $this->validatedName($row->name)) {
                throw new RuntimeException('Invalid saved browser profile metadata');
            }
            $this->items[$row->storeId] = $row;
        }
    }

    public function inMemory(): bool
    {
        return $this->context->container->configuration->isStoredInMemoryOnly;
    }

    /** Scratch store for tests and isolated previews. */
    public static function memory(): self
    {
        return new self(new ModelContext(new ModelContainer(for: [
            BrowserProfileRecord::class,
            BrowserSpaceRecord::class,
            BrowserSavedRecord::class,
            BrowserSessionRecord::class,
            BrowserWindowRecord::class,
            BrowserHistoryRecord::class,
            BrowserDownloadRecord::class,
            BrowserArchiveRecord::class,
            BrowserNoteRecord::class,
            BrowserPreferences::class,
        ], configuration: new ModelConfiguration(isStoredInMemoryOnly: true))));
    }

    public static function open(string $path): self
    {
        return self::disk($path, false);
    }

    /** Isolated from the desktop catalog. Never use this for private tabs or website storage. */
    public static function iPad(string $appDataDirectory): self
    {
        return self::disk($appDataDirectory . '/ipad-workspace.store', true);
    }

    private static function disk(string $path, bool $webKit): self
    {
        return new self(new ModelContext(new ModelContainer(for: [
            BrowserProfileRecord::class,
            BrowserSpaceRecord::class,
            BrowserSavedRecord::class,
            BrowserSessionRecord::class,
            BrowserWindowRecord::class,
            BrowserHistoryRecord::class,
            BrowserDownloadRecord::class,
            BrowserArchiveRecord::class,
            BrowserNoteRecord::class,
            BrowserPreferences::class,
            ...($webKit ? [BrowserWebsiteStorage::class, BrowserHistoryConsent::class, BrowserSiteDisplay::class] : []),
        ], configuration: new ModelConfiguration(url: $path))), $webKit);
    }

    public function siteDisplayChoices(): array
    {
        $choices = [];
        if ($this->webKitWorkspace) {
            foreach ($this->context->fetch(new FetchDescriptor(BrowserSiteDisplay::class)) as $row) {
                if ($row->profile === '' || isset($this->items[$row->profile])) {
                    $choices[$row->profile] = BrowserSiteDisplay::validate(json_decode(
                        $row->modes,
                        true,
                        4,
                        JSON_THROW_ON_ERROR,
                    ));
                }
            }
        }
        return $choices;
    }

    /** Null is a full website-store reset, not a default profile. */
    public function saveSiteDisplay(?string $profile, array $modes): void
    {
        if (
            !$this->webKitWorkspace
            || $profile !== null && $profile !== '' && !isset($this->items[$profile])
            || $profile === null && $modes !== []
        ) {
            throw new \LogicException('Expected a regular iPad profile');
        }
        $json = json_encode(BrowserSiteDisplay::validate($modes), JSON_THROW_ON_ERROR);
        $rows = $this->context->fetch(
            $profile === null
                ? new FetchDescriptor(BrowserSiteDisplay::class)
                : new FetchDescriptor(
                    BrowserSiteDisplay::class,
                    predicate: fn(BrowserSiteDisplay $r) => $r->profile === $profile,
                    fetchLimit: 1,
                ),
        );
        try {
            if ($modes === []) {
                foreach ($rows as $row) {
                    $this->context->delete($row);
                }
            } elseif ($rows === []) {
                $this->context->insert(new BrowserSiteDisplay($profile, $json));
            } else {
                $rows[0]->modes = $json;
            }
            $this->context->save();
        } catch (\Throwable $error) {
            $this->context->rollback();
            throw $error;
        }
    }

    public function websiteStorage(): ?BrowserWebsiteStorage
    {
        if (!$this->webKitWorkspace) {
            return null;
        }
        $rows = $this->context->fetch(new FetchDescriptor(BrowserWebsiteStorage::class, fetchLimit: 2));
        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1 || $rows[0]->key !== 'regular' || !preg_match('/^[a-f0-9]{32}$/D', $rows[0]->token)) {
            throw new RuntimeException('Invalid website storage preference');
        }
        return $rows[0];
    }

    /** Save the deletion marker before yielding to WebKit. A relaunch must finish deletion first. */
    public function changeWebsiteStorage(bool $enable, bool $clearing = false): ?BrowserWebsiteStorage
    {
        if (!$this->webKitWorkspace) {
            throw new \LogicException('Website storage requires a regular iPad workspace');
        }
        $row = $this->websiteStorage();
        try {
            if ($enable) {
                if ($row !== null) {
                    throw new \LogicException('Website storage already configured');
                }
                $row = new BrowserWebsiteStorage();
                $row->token = bin2hex(random_bytes(16));
                $this->context->insert($row);
            } elseif ($row !== null) {
                if ($clearing) {
                    $row->clearing = true;
                } elseif ($row->clearing) {
                    $this->context->delete($row);
                    $row = null;
                } else {
                    throw new \LogicException('Website storage has not been cleared');
                }
            }
            $this->context->save();
            return $row;
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    private function preferences(): BrowserPreferences
    {
        if ($this->preferences !== null) {
            return $this->preferences;
        }
        $rows = $this->context->fetch(new FetchDescriptor(BrowserPreferences::class));
        if ($rows === []) {
            $row = new BrowserPreferences();
            if ($this->webKitWorkspace) {
                $row->restoreSession = false;
            }
            $this->context->insert($row);
            try {
                $this->context->save();
            } catch (\Throwable $e) {
                $this->context->rollback();
                throw $e;
            }
        } else {
            if (
                count($rows) !== 1
                || $rows[0]->key !== 'browser'
                || !is_finite($rows[0]->sidebarWidth)
                || $rows[0]->sidebarWidth < 164
                || $rows[0]->sidebarWidth > 500
                || !isset(BrowserPreferences::SEARCH_ENGINES[$rows[0]->searchEngine])
                || !isset(BrowserPreferences::IDLE_UNLOAD_OPTIONS[$rows[0]->idleUnloadMinutes])
            ) {
                throw new RuntimeException('Invalid browser preferences');
            }
            $row = $rows[0];
        }
        return $this->preferences = $row;
    }

    public function sidebarWidth(): float
    {
        return $this->preferences()->sidebarWidth;
    }

    public function setSidebarWidth(float $width): void
    {
        if (!is_finite($width) || $width < 164 || $width > 500) {
            throw new \InvalidArgumentException('Invalid sidebar width');
        }
        $this->preferences()->sidebarWidth = $width;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function searchEngine(): string
    {
        return $this->preferences()->searchEngine;
    }

    public function setSearchEngine(string $engine): void
    {
        if (!isset(BrowserPreferences::SEARCH_ENGINES[$engine])) {
            throw new \InvalidArgumentException('Unknown search engine');
        }
        $this->preferences()->searchEngine = $engine;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function restoreSession(): bool
    {
        return $this->preferences()->restoreSession;
    }

    public function setRestoreSession(bool $on): void
    {
        $this->preferences()->restoreSession = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function startupLoadMode(): string
    {
        return $this->preferences()->startupLoadMode;
    }

    public function setStartupLoadMode(string $mode): void
    {
        if (!isset(BrowserState::STARTUP_LOAD_MODES[$mode])) {
            throw new \InvalidArgumentException('Unknown startup load mode');
        }
        $this->preferences()->startupLoadMode = $mode;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function idleUnloadMinutes(): int
    {
        return $this->preferences()->idleUnloadMinutes;
    }

    public function setIdleUnloadMinutes(int $minutes): void
    {
        if (!isset(BrowserPreferences::IDLE_UNLOAD_OPTIONS[$minutes])) {
            throw new \InvalidArgumentException('Invalid idle unload interval');
        }
        $this->preferences()->idleUnloadMinutes = $minutes;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function autoArchiveHours(): int
    {
        return $this->preferences()->autoArchiveHours;
    }

    public function setAutoArchiveHours(int $hours): void
    {
        if (!isset(BrowserPreferences::AUTO_ARCHIVE_OPTIONS[$hours])) {
            throw new \InvalidArgumentException('Invalid auto-archive interval');
        }
        $this->preferences()->autoArchiveHours = $hours;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function onboardingCompleted(): bool
    {
        return $this->preferences()->onboardingCompleted;
    }

    public function setOnboardingCompleted(bool $done): void
    {
        $this->preferences()->onboardingCompleted = $done;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return array<string, float> persisted non-100% zoom factors keyed by lowercase host */
    public function siteZoomLevels(): array
    {
        if (isset($this->jsonCache['siteZoom'])) {
            return $this->jsonCache['siteZoom'];
        }
        $raw = json_decode($this->preferences()->siteZoomJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['siteZoom'] = [];
        }
        $out = [];
        foreach ($raw as $host => $val) {
            if (
                is_string($host)
                && $host !== ''
                && (is_float($val) || is_int($val))
                && $val >= 0.5
                && $val <= 2.0
                && abs((float) $val - 1.0) >= 0.005
            ) {
                $out[strtolower($host)] = (float) $val;
            }
        }
        return $this->jsonCache['siteZoom'] = $out;
    }

    public function siteZoom(string $host): float
    {
        $key = strtolower(trim($host));
        return $key === '' ? 1.0 : $this->siteZoomLevels()[$key] ?? 1.0;
    }

    public function setSiteZoom(string $host, float $factor): void
    {
        $key = strtolower(trim($host));
        if ($key === '') {
            return;
        }
        $clamped = max(0.5, min(2.0, round($factor, 2)));
        $map = $this->siteZoomLevels();
        if (abs($clamped - 1.0) < 0.005) {
            unset($map[$key]);
        } else {
            $map[$key] = $clamped;
        }
        if (count($map) > 500) {
            $map = array_slice($map, -500, null, true);
        }
        $this->preferences()->siteZoomJson = json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}';
        unset($this->jsonCache['siteZoom']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<array{id:string,domain:string,spaceId:string,enabled:bool}> */
    public function routingRules(): array
    {
        if (isset($this->jsonCache['routingRules'])) {
            return $this->jsonCache['routingRules'];
        }
        $raw = json_decode($this->preferences()->routingRulesJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['routingRules'] = [];
        }
        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r)) {
                continue;
            }
            $dom = BrowserRouting::normalizeDomain((string) ($r['domain'] ?? ''));
            $sp = (string) ($r['spaceId'] ?? '');
            $id = (string) ($r['id'] ?? '');
            if ($dom !== '' && $sp !== '' && $id !== '') {
                $out[] = ['id' => $id, 'domain' => $dom, 'spaceId' => $sp, 'enabled' => (bool) ($r['enabled'] ?? true)];
            }
        }
        return $this->jsonCache['routingRules'] = $out;
    }

    /** @param list<array{id:string,domain:string,spaceId:string,enabled:bool}> $rules */
    public function setRoutingRules(array $rules): void
    {
        $this->preferences()->routingRulesJson = json_encode(array_values($rules), JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['routingRules']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<array{id:string,keyword:string,name:string,template:string}> */
    public function siteSearches(): array
    {
        if (isset($this->jsonCache['siteSearches'])) {
            return $this->jsonCache['siteSearches'];
        }
        $raw = json_decode($this->preferences()->siteSearchesJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['siteSearches'] = [];
        }
        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r)) {
                continue;
            }
            $kw = strtolower(trim((string) ($r['keyword'] ?? '')));
            $name = trim((string) ($r['name'] ?? ''));
            $tpl = trim((string) ($r['template'] ?? ''));
            $id = (string) ($r['id'] ?? '');
            if ($id !== '' && $kw !== '' && $name !== '' && BrowserRouting::validSearchTemplate($tpl)) {
                $out[] = ['id' => $id, 'keyword' => $kw, 'name' => $name, 'template' => $tpl];
            }
        }
        return $this->jsonCache['siteSearches'] = $out;
    }

    /** @param list<array{id:string,keyword:string,name:string,template:string}> $entries */
    public function setSiteSearches(array $entries): void
    {
        $this->preferences()->siteSearchesJson = json_encode(array_values($entries), JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['siteSearches']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function allowLauncherUrls(): bool
    {
        return $this->preferences()->allowLauncherUrls;
    }

    public function setAllowLauncherUrls(bool $allow): void
    {
        $this->preferences()->allowLauncherUrls = $allow;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function externalLinksInMiniWindow(): bool
    {
        return $this->preferences()->externalLinksInMiniWindow;
    }

    public function setExternalLinksInMiniWindow(bool $mini): void
    {
        $this->preferences()->externalLinksInMiniWindow = $mini;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function adBlockerEnabled(): bool
    {
        return $this->preferences()->adBlockerEnabled;
    }

    public function setAdBlockerEnabled(bool $on): void
    {
        $this->preferences()->adBlockerEnabled = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function stripTrackingParams(): bool
    {
        return $this->preferences()->stripTrackingParams;
    }

    public function setStripTrackingParams(bool $on): void
    {
        $this->preferences()->stripTrackingParams = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<string> normalized domains allowed through the ad & tracker blocker */
    public function adBlockerAllowlist(): array
    {
        if (isset($this->jsonCache['allowlist'])) {
            return $this->jsonCache['allowlist'];
        }
        $raw = json_decode($this->preferences()->adBlockerAllowlistJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['allowlist'] = [];
        }
        $out = [];
        foreach ($raw as $dom) {
            if (!is_string($dom)) {
                continue;
            }
            $d = BrowserRouting::normalizeDomain($dom);
            if ($d !== '' && !in_array($d, $out, true)) {
                $out[] = $d;
            }
        }
        return $this->jsonCache['allowlist'] = $out;
    }

    /** @param list<string> $domains */
    public function setAdBlockerAllowlist(array $domains): void
    {
        $clean = [];
        foreach ($domains as $dom) {
            $d = BrowserRouting::normalizeDomain((string) $dom);
            if ($d !== '' && !in_array($d, $clean, true)) {
                $clean[] = $d;
            }
        }
        $this->preferences()->adBlockerAllowlistJson = json_encode($clean, JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['allowlist']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<string> enabled filter list IDs from BrowserFilterLists::CATALOG */
    public function enabledFilterLists(): array
    {
        if (isset($this->jsonCache['filterLists'])) {
            return $this->jsonCache['filterLists'];
        }
        $raw = json_decode($this->preferences()->enabledFilterListsJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['filterLists'] = ['easylist', 'easyprivacy', 'peter-lowes', 'ublock-filters'];
        }
        $out = [];
        foreach ($raw as $id) {
            if (is_string($id) && isset(BrowserFilterLists::CATALOG[$id]) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $this->jsonCache['filterLists'] = $out;
    }

    /** @param list<string> $ids */
    public function setEnabledFilterLists(array $ids): void
    {
        $clean = [];
        foreach ($ids as $id) {
            if (isset(BrowserFilterLists::CATALOG[$id]) && !in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }
        $this->preferences()->enabledFilterListsJson = json_encode($clean, JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['filterLists']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function filterListsUpdatedAt(): int
    {
        return $this->preferences()->filterListsUpdatedAt;
    }

    public function setFilterListsUpdatedAt(int $ts): void
    {
        $this->preferences()->filterListsUpdatedAt = $ts;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<array{id:string,host:string,name:string,enabled:bool,fontFamily:string,fontScale:int,zapSelectors:list<string>,customCss:string}> */
    public function boosts(): array
    {
        if (isset($this->jsonCache['boosts'])) {
            return $this->jsonCache['boosts'];
        }
        $raw = json_decode($this->preferences()->boostsJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['boosts'] = [];
        }
        $out = [];
        foreach ($raw as $b) {
            if (!is_array($b)) {
                continue;
            }
            $id = (string) ($b['id'] ?? '');
            $host = BrowserRouting::normalizeDomain((string) ($b['host'] ?? ''));
            if ($id === '' || $host === '') {
                continue;
            }
            $font = (string) ($b['fontFamily'] ?? '');
            if (!isset(BrowserBoosts::FONT_FAMILIES[$font])) {
                $font = '';
            }
            $scale = max(75, min(150, (int) ($b['fontScale'] ?? 100)));
            $zaps = [];
            foreach (is_array($b['zapSelectors'] ?? null) ? $b['zapSelectors'] : [] as $sel) {
                if (is_string($sel) && BrowserBoosts::safeSelector($sel)) {
                    $zaps[] = trim($sel);
                }
            }
            $out[] = [
                'id' => $id,
                'host' => $host,
                'name' => trim((string) ($b['name'] ?? '')) ?: $host,
                'enabled' => (bool) ($b['enabled'] ?? true),
                'fontFamily' => $font,
                'fontScale' => $scale,
                'zapSelectors' => array_values(array_unique($zaps)),
                'customCss' => substr((string) ($b['customCss'] ?? ''), 0, 32768),
            ];
        }
        return $this->jsonCache['boosts'] = $out;
    }

    /** @param list<array{id:string,host:string,name:string,enabled:bool,fontFamily:string,fontScale:int,zapSelectors?:list<string>,customCss:string}> $boosts */
    public function setBoosts(array $boosts): void
    {
        $this->preferences()->boostsJson = json_encode(array_values($boosts), JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['boosts']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return array<string,bool> */
    public function siteTweaks(): array
    {
        if (isset($this->jsonCache['siteTweaks'])) {
            return $this->jsonCache['siteTweaks'];
        }
        $raw = json_decode($this->preferences()->siteTweaksJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['siteTweaks'] = [];
        }
        $out = [];
        foreach (array_keys(BrowserBoosts::SITE_TWEAKS) as $k) {
            if (!empty($raw[$k])) {
                $out[$k] = true;
            }
        }
        return $this->jsonCache['siteTweaks'] = $out;
    }

    /** @param array<string,bool> $tweaks */
    public function setSiteTweaks(array $tweaks): void
    {
        $clean = [];
        foreach (array_keys(BrowserBoosts::SITE_TWEAKS) as $k) {
            if (!empty($tweaks[$k])) {
                $clean[$k] = true;
            }
        }
        $this->preferences()->siteTweaksJson = json_encode($clean, JSON_UNESCAPED_SLASHES) ?: '{}';
        unset($this->jsonCache['siteTweaks']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function aiAssistantEnabled(): bool
    {
        return $this->preferences()->aiAssistantEnabled;
    }

    public function setAiAssistantEnabled(bool $on): void
    {
        $this->preferences()->aiAssistantEnabled = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function aiProvider(): string
    {
        return $this->preferences()->aiProvider;
    }

    public function aiEndpoint(): string
    {
        return $this->preferences()->aiEndpoint;
    }

    public function aiModel(): string
    {
        return $this->preferences()->aiModel;
    }

    public function setAiConfig(string $provider, string $endpoint, string $model): void
    {
        if (!isset(BrowserAIAssistant::PROVIDERS[$provider])) {
            $provider = 'custom';
        }
        $ep = trim($endpoint);
        if ($ep !== '' && !BrowserAIAssistant::validEndpoint($ep)) {
            throw new \InvalidArgumentException('AI endpoint must use HTTPS or loopback HTTP.');
        }
        $p = $this->preferences();
        $p->aiProvider = $provider;
        $p->aiEndpoint = $ep !== '' ? $ep : BrowserAIAssistant::PROVIDERS[$provider]['endpoint'];
        $p->aiModel = trim($model) !== '' ? trim($model) : BrowserAIAssistant::PROVIDERS[$provider]['model'];
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function devMcpEnabled(): bool
    {
        return $this->preferences()->devMcpEnabled;
    }

    public function setDevMcpEnabled(bool $on): void
    {
        $this->preferences()->devMcpEnabled = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<array{id:string,name:string,version:string,manifestVersion:int,description:string,path:string,profileId:?string,shared:bool,enabled:bool,allowInPrivate:bool,popup:?string,permissions:list<string>,hostPermissions:list<string>}> */
    public function extensions(): array
    {
        if (isset($this->jsonCache['extensions'])) {
            return $this->jsonCache['extensions'];
        }
        $raw = json_decode($this->preferences()->extensionsJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['extensions'] = [];
        }
        $out = [];
        foreach ($raw as $e) {
            if (!is_array($e)) {
                continue;
            }
            $id = (string) ($e['id'] ?? '');
            $name = trim((string) ($e['name'] ?? ''));
            $path = (string) ($e['path'] ?? '');
            if ($id === '' || $name === '' || $path === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => $name,
                'version' => (string) ($e['version'] ?? '0.0.0'),
                'manifestVersion' => (int) ($e['manifestVersion'] ?? 3),
                'description' => (string) ($e['description'] ?? ''),
                'path' => $path,
                'profileId' => is_string($e['profileId'] ?? null) ? $e['profileId'] : null,
                'shared' => (bool) ($e['shared'] ?? true),
                'enabled' => (bool) ($e['enabled'] ?? true),
                'allowInPrivate' => (bool) ($e['allowInPrivate'] ?? false),
                'popup' => is_string($e['popup'] ?? null) && $e['popup'] !== '' ? $e['popup'] : null,
                'permissions' => is_array($e['permissions'] ?? null) ? array_values($e['permissions']) : [],
                'hostPermissions' => is_array($e['hostPermissions'] ?? null) ? array_values($e['hostPermissions']) : [],
            ];
        }
        return $this->jsonCache['extensions'] = $out;
    }

    /** @param list<array<string,mixed>> $list */
    public function setExtensions(array $list): void
    {
        $this->preferences()->extensionsJson = json_encode(array_values($list), JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['extensions']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<string> Shared MV3 extensions for the process-wide CEF startup flag. */
    public function activeExtensionPaths(): array
    {
        $paths = [];
        foreach ($this->extensions() as $e) {
            // This flag reaches every regular context; it cannot enforce a profile-only grant.
            // On the pinned CEF, an MV2 load failure can also block startup in a native modal.
            if (
                $e['enabled']
                && $e['shared']
                && $e['manifestVersion'] === 3
                && is_file($e['path'] . '/manifest.json')
            ) {
                $paths[] = $e['path'];
            }
        }
        return $paths;
    }

    /** @return array<string,string> custom keyboard shortcut overrides (actionId => normalized accelerator) */
    public function shortcuts(): array
    {
        if (isset($this->jsonCache['shortcuts'])) {
            return $this->jsonCache['shortcuts'];
        }
        $raw = json_decode($this->preferences()->shortcutsJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['shortcuts'] = [];
        }
        $out = [];
        foreach ($raw as $id => $accel) {
            if (!is_string($id) || !isset(BrowserShortcuts::ACTIONS[$id]) || !is_string($accel)) {
                continue;
            }
            $norm = BrowserShortcuts::normalize($accel);
            if ($norm !== null && $norm !== BrowserShortcuts::ACTIONS[$id]['default']) {
                $out[$id] = $norm;
            }
        }
        return $this->jsonCache['shortcuts'] = $out;
    }

    public function shortcutFor(string $actionId): string
    {
        return BrowserShortcuts::resolve($actionId, $this->shortcuts());
    }

    public function setShortcut(string $actionId, string $accel): ?string
    {
        if (!isset(BrowserShortcuts::ACTIONS[$actionId])) {
            return String(localized: 'Unknown shortcut action.');
        }
        $norm = BrowserShortcuts::normalize($accel);
        if ($norm === null) {
            return String(localized: 'Enter a modifier + key (e.g. CmdOrCtrl+Shift+K).');
        }
        $map = $this->shortcuts();
        if (($conflict = BrowserShortcuts::conflict($actionId, $norm, $map)) !== null) {
            return String(
                localized: 'Conflicts with "{action}".',
                action: String(localized: BrowserShortcuts::ACTIONS[$conflict]['label']),
            );
        }
        if ($norm === BrowserShortcuts::ACTIONS[$actionId]['default']) {
            unset($map[$actionId]);
        } else {
            $map[$actionId] = $norm;
        }
        $this->preferences()->shortcutsJson = json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}';
        unset($this->jsonCache['shortcuts']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        return null;
    }

    public function resetShortcuts(): void
    {
        $this->preferences()->shortcutsJson = '{}';
        unset($this->jsonCache['shortcuts']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    /** @return list<array{id:string,name:string,url:string,enabled:bool}> */
    public function mcpServers(): array
    {
        if (isset($this->jsonCache['mcpServers'])) {
            return $this->jsonCache['mcpServers'];
        }
        $raw = json_decode($this->preferences()->mcpServersJson, true);
        if (!is_array($raw)) {
            return $this->jsonCache['mcpServers'] = [];
        }
        $out = [];
        foreach ($raw as $s) {
            if (!is_array($s)) {
                continue;
            }
            $id = (string) ($s['id'] ?? '');
            $name = trim((string) ($s['name'] ?? ''));
            $url = trim((string) ($s['url'] ?? ''));
            if ($id !== '' && $name !== '' && BrowserAIAssistant::validEndpoint($url)) {
                $out[] = ['id' => $id, 'name' => $name, 'url' => $url, 'enabled' => (bool) ($s['enabled'] ?? true)];
            }
        }
        return $this->jsonCache['mcpServers'] = $out;
    }

    /** @param list<array{id:string,name:string,url:string,enabled:bool}> $servers */
    public function setMcpServers(array $servers): void
    {
        $this->preferences()->mcpServersJson = json_encode(array_values($servers), JSON_UNESCAPED_SLASHES) ?: '[]';
        unset($this->jsonCache['mcpServers']);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function tidyTabTitles(): bool
    {
        return $this->preferences()->tidyTabTitles;
    }

    public function setTidyTabTitles(bool $on): void
    {
        $this->preferences()->tidyTabTitles = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function tidyDownloads(): bool
    {
        return $this->preferences()->tidyDownloads;
    }

    public function setTidyDownloads(bool $on): void
    {
        $this->preferences()->tidyDownloads = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function autoPiP(): bool
    {
        return $this->preferences()->autoPiP;
    }

    public function setAutoPiP(bool $on): void
    {
        $this->preferences()->autoPiP = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function liveGithubRepo(): string
    {
        return $this->preferences()->liveGithubRepo;
    }

    public function setLiveGithubRepo(string $repo): void
    {
        $this->preferences()->liveGithubRepo = BrowserLiveFeeds::normalizeRepo($repo);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function appIcon(): string
    {
        $v = $this->preferences()->appIcon;
        return BrowserAppIcons::valid($v) ? $v : BrowserAppIcons::DEFAULT;
    }

    public function setAppIcon(string $id): void
    {
        if (!BrowserAppIcons::valid($id)) {
            throw new \InvalidArgumentException('Invalid app icon');
        }
        $this->preferences()->appIcon = $id;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function language(): string
    {
        return $this->preferences()->language;
    }

    public function setLanguage(string $tag): void
    {
        $this->preferences()->language = $tag;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function warnBeforeQuitting(): bool
    {
        return $this->preferences()->warnBeforeQuitting;
    }

    public function setWarnBeforeQuitting(bool $on): void
    {
        $this->preferences()->warnBeforeQuitting = $on;
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }

    public function spaces(): BrowserSpaces
    {
        return $this->spaces ??= new BrowserSpaces($this->context);
    }

    public function savedItems(): BrowserSavedItems
    {
        $this->spaces();
        return $this->savedItems ??= new BrowserSavedItems($this->context);
    }

    public function sessionTabs(): BrowserSessionTabs
    {
        $this->spaces();
        return $this->sessionTabs ??= new BrowserSessionTabs($this->context);
    }

    public function sessionWindows(): BrowserSessionWindows
    {
        return $this->sessionWindows ??= new BrowserSessionWindows($this->context);
    }

    public function history(): BrowserHistory
    {
        if (!$this->webKitWorkspace) {
            return $this->history ??= new BrowserHistory($this->context);
        }
        if (!$this->history) {
            $rows = $this->context->fetch(new FetchDescriptor(BrowserHistoryConsent::class, fetchLimit: 2));
            if ($rows !== [] && (count($rows) !== 1 || $rows[0]->key !== 'regular')) {
                throw new RuntimeException('Invalid visit storage preference');
            }
            $this->visitConsent = $rows[0] ?? null;
            $this->history = $this->ipadHistory($this->visitConsent !== null);
        }
        return $this->history;
    }

    private ?BrowserHistoryConsent $visitConsent = null;

    private function ipadHistory(bool $disk): BrowserHistory
    {
        return new BrowserHistory(
            $disk
                ? $this->context
                : new ModelContext(new ModelContainer(
                    for: [BrowserHistoryRecord::class],
                    configuration: new ModelConfiguration(isStoredInMemoryOnly: true),
                )),
            200,
        );
    }

    public function savesVisits(): bool
    {
        return $this->visitConsent !== null;
    }

    public function changeVisitStorage(bool $enable): BrowserHistory
    {
        if (!$this->webKitWorkspace) {
            throw new \LogicException('Expected an iPad workspace');
        }
        $old = $this->history();
        if ($this->savesVisits() === $enable) {
            return $old;
        }
        // Do not backfill visits made before consent. Revocation and deletion
        // are one save, so interruption cannot leave the flag and rows apart.
        $new = $this->ipadHistory($enable);
        $consent = $enable ? new BrowserHistoryConsent() : null;
        try {
            if ($consent) {
                $this->context->insert($consent);
            } else {
                foreach ($old->items as $row) {
                    $this->context->delete($row);
                }
                $this->context->delete($this->visitConsent);
            }
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        $this->visitConsent = $consent;
        $new->revision = $old->revision + 1;
        return $this->history = $new;
    }

    public function downloadHistory(): BrowserDownloadHistory
    {
        return $this->downloadHistory ??= new BrowserDownloadHistory($this->context);
    }

    public function archive(): BrowserArchive
    {
        return $this->archive ??= new BrowserArchive($this->context);
    }

    public function notes(): BrowserNotes
    {
        return $this->notes ??= new BrowserNotes($this->context);
    }

    public function name(?string $id): string
    {
        return $id === null
            ? 'Default'
            : $this->items[$id]->name ?? throw new RuntimeException('Unknown browser profile');
    }

    private function validatedName(string $name, ?string $except = null): string
    {
        $name = trim($name);
        if (
            $name === ''
            || preg_match('//u', $name) !== 1
            || mb_strlen($name) > 48
            || preg_match('/[\x00-\x1f\x7f]/', $name)
        ) {
            throw new \InvalidArgumentException('Enter a profile name of 1–48 characters.');
        }
        if (mb_strtolower($name) === 'default') {
            throw new \InvalidArgumentException('Default is reserved for the original profile.');
        }
        foreach ($this->items as $id => $row) {
            if ($id !== $except && mb_strtolower($row->name) === mb_strtolower($name)) {
                throw new \InvalidArgumentException('A profile with this name already exists.');
            }
        }
        return $name;
    }

    public function create(string $name): string
    {
        $row = new BrowserProfileRecord(Profile::newId(), $this->validatedName($name));
        $this->context->insert($row);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        $this->items[$row->storeId] = $row;
        return $row->storeId;
    }

    /** A completed native delete result is the only permission to remove
     * the catalog identity. Replay after a crash between save and ack is safe. */
    public function applyNamedResetResult(NamedProfileResetResult $result): void
    {
        if (!$result->completed) {
            return;
        }
        $this->history()->clearProfile($result->id);
        $this->archive()->clearProfile($result->id);
        if (!$result->deleteIdentity || !isset($this->items[$result->id])) {
            return;
        }
        if ($this->spaces()->referencesProfile($result->id)) {
            throw new RuntimeException('A saved space still refers to this profile.');
        }
        $row = $this->items[$result->id];
        $this->context->delete($row);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
        unset($this->items[$result->id]);
    }

    public function rename(string $id, string $name): void
    {
        $row = $this->items[$id] ?? throw new RuntimeException('Unknown browser profile');
        $row->name = $this->validatedName($name, $id);
        try {
            $this->context->save();
        } catch (\Throwable $e) {
            $this->context->rollback();
            throw $e;
        }
    }
}
