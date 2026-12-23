<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\{Http, HttpResponse};
use MyPHP\Plugins\Chromium\Runtime;

/** EasyList / uBlock Origin / ABP filter list manager: network domain rules, cosmetic element hiding (## / domain## / #@#/ ~negation), and ETag-cached HTTPS updates (ref: Nook FilterListManager). */
final class BrowserFilterLists
{
    public const MAX_LIST_BYTES = 15 * 1024 * 1024;

    /** Built-in filter list catalog (enabled defaults + optional regional/annoyance lists). */
    public const CATALOG = [
        'easylist' => [
            'name' => 'EasyList',
            'category' => 'Ads',
            'default' => true,
            'url' => 'https://easylist.to/easylist/easylist.txt',
        ],
        'easyprivacy' => [
            'name' => 'EasyPrivacy',
            'category' => 'Privacy',
            'default' => true,
            'url' => 'https://easylist.to/easylist/easyprivacy.txt',
        ],
        'peter-lowes' => [
            'name' => "Peter Lowe's Ad Servers",
            'category' => 'Ads',
            'default' => true,
            'url' => 'https://pgl.yoyo.org/adservers/serverlist.php?hostformat=adblockplus&showintro=0&mimetype=plaintext',
        ],
        'ublock-filters' => [
            'name' => 'uBlock Filters',
            'category' => 'Ads',
            'default' => true,
            'url' => 'https://ublockorigin.github.io/uAssetsCDN/filters/filters.min.txt',
        ],
        'adguard-annoyances' => [
            'name' => 'AdGuard Annoyances',
            'category' => 'Annoyances',
            'default' => false,
            'url' => 'https://filters.adtidy.org/extension/ublock/filters/14.txt',
        ],
        'easylist-cookie' => [
            'name' => 'EasyList Cookie',
            'category' => 'Annoyances',
            'default' => false,
            'url' => 'https://secure.fanboy.co.nz/fanboy-cookiemonster.txt',
        ],
        'adguard-chinese' => [
            'name' => 'AdGuard Chinese',
            'category' => 'Regional',
            'default' => false,
            'url' => 'https://filters.adtidy.org/extension/ublock/filters/224.txt',
        ],
    ];

    /** @var array<string,true> */
    private array $networkBlocked = [];
    /** @var array<string,true> */
    private array $networkExceptions = [];
    /** @var list<string> */
    private array $genericCosmetic = [];
    /** @var array<string,list<string>> domain => selectors */
    private array $domainCosmetic = [];
    /** @var array<string,array<string,true>> domain => [selector => true] */
    private array $cosmeticExceptions = [];
    private int $ruleCount = 0;
    public bool $updating = false;

    /** Parses ABP / uBO / Hosts filter text into network domain rules + cosmetic hiding rules.
     * Uses native C++/FFI parsing when the Chromium runtime is active. */
    public function parseText(string $text): void
    {
        if (
            method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'hasNativeFilter')
            && \MyPHP\Plugins\Chromium\Runtime::hasNativeFilter()
        ) {
            $count = \MyPHP\Plugins\Chromium\Runtime::filterParse($text);
            if ($count !== null) {
                $this->ruleCount = $count;
                return;
            }
        }
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || $line[0] === '!' || $line[0] === '[') {
                continue;
            }
            if ($line[0] === '#' && !str_starts_with($line, '##') && !str_starts_with($line, '#@#')) {
                continue;
            }

            // 1. Cosmetic exception rule: domain#@#selector or #@#selector
            if (($pos = strpos($line, '#@#')) !== false) {
                $domainsPart = substr($line, 0, $pos);
                $selector = trim(substr($line, $pos + 3));
                if (!self::safeSelector($selector)) {
                    continue;
                }
                $domains = $domainsPart === '' ? ['*'] : explode(',', $domainsPart);
                foreach ($domains as $d) {
                    $norm = $d === '*' ? '*' : BrowserRouting::normalizeDomain($d);
                    if ($norm !== '') {
                        $this->cosmeticExceptions[$norm][$selector] = true;
                        ++$this->ruleCount;
                    }
                }
                continue;
            }

            // 2. Cosmetic hiding rule: ##selector or domain1,domain2,~excl##selector
            if (($pos = strpos($line, '##')) !== false) {
                // Skip extended procedural filters (#?# / ##+js)
                if (
                    str_contains($line, '+js(')
                    || str_contains($line, ':has-text(')
                    || str_contains($line, ':xpath(')
                ) {
                    continue;
                }
                $domainsPart = substr($line, 0, $pos);
                $selector = trim(substr($line, $pos + 2));
                if (!self::safeSelector($selector)) {
                    continue;
                }
                if ($domainsPart === '') {
                    if (count($this->genericCosmetic) < 4000) {
                        $this->genericCosmetic[] = $selector;
                        ++$this->ruleCount;
                    }
                    continue;
                }
                $positives = [];
                $negatives = [];
                foreach (explode(',', $domainsPart) as $d) {
                    $d = trim($d);
                    if ($d === '') {
                        continue;
                    }
                    if ($d[0] === '~') {
                        $n = BrowserRouting::normalizeDomain(substr($d, 1));
                        if ($n !== '') {
                            $negatives[] = $n;
                        }
                    } else {
                        $p = BrowserRouting::normalizeDomain($d);
                        if ($p !== '') {
                            $positives[] = $p;
                        }
                    }
                }
                foreach ($negatives as $neg) {
                    $this->cosmeticExceptions[$neg][$selector] = true;
                }
                if ($positives === [] && $negatives !== []) {
                    if (count($this->genericCosmetic) < 4000) {
                        $this->genericCosmetic[] = $selector;
                        ++$this->ruleCount;
                    }
                } else {
                    foreach ($positives as $dom) {
                        $this->domainCosmetic[$dom][] = $selector;
                        ++$this->ruleCount;
                    }
                }
                continue;
            }

            // 3. Network exception rule: @@||domain.com^
            if (str_starts_with($line, '@@||')) {
                if (preg_match('/^@@\|\|([a-z0-9.-]+)\^$/iD', $line, $m)) {
                    $dom = BrowserRouting::normalizeDomain($m[1]);
                    if ($dom !== '') {
                        $this->networkExceptions[$dom] = true;
                        ++$this->ruleCount;
                    }
                }
                continue;
            }

            // 4. Plain network domain block. Never widen a qualified ABP rule.
            if (str_starts_with($line, '||')) {
                if (preg_match('/^\|\|([a-z0-9.-]+)\^$/iD', $line, $m)) {
                    $dom = BrowserRouting::normalizeDomain($m[1]);
                    if ($dom !== '') {
                        $this->networkBlocked[$dom] = true;
                        ++$this->ruleCount;
                    }
                }
                continue;
            }

            // 5. Hosts-file format: 0.0.0.0 ads.example.com or 127.0.0.1 ads.example.com
            if (preg_match('/^(?:0\.0\.0\.0|127\.0\.0\.1)\s+([a-z0-9.-]+)/i', $line, $m)) {
                $dom = BrowserRouting::normalizeDomain($m[1]);
                if ($dom !== '' && $dom !== 'localhost') {
                    $this->networkBlocked[$dom] = true;
                    ++$this->ruleCount;
                }
            }
        }
    }

    public function reset(): void
    {
        if (
            method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'hasNativeFilter')
            && \MyPHP\Plugins\Chromium\Runtime::hasNativeFilter()
        ) {
            \MyPHP\Plugins\Chromium\Runtime::filterReset();
        }
        $this->networkBlocked = [];
        $this->networkExceptions = [];
        $this->genericCosmetic = [];
        $this->domainCosmetic = [];
        $this->cosmeticExceptions = [];
        $this->ruleCount = 0;
    }

    public function ruleCount(): int
    {
        return $this->ruleCount;
    }

    /** @return list<string> Effective blocked domains (network rules minus @@|| exceptions). */
    public function blockedDomains(): array
    {
        $out = [];
        foreach (array_keys($this->networkBlocked) as $dom) {
            if (!isset($this->networkExceptions[$dom])) {
                $out[] = $dom;
            }
        }
        return $out;
    }

    /** Compiles cosmetic element-hiding CSS for $host (generic + domain/parent-domain rules minus #@# exceptions). */
    public function cosmeticCssForHost(string $host): string
    {
        if (
            method_exists(\MyPHP\Plugins\Chromium\Runtime::class, 'hasNativeFilter')
            && \MyPHP\Plugins\Chromium\Runtime::hasNativeFilter()
        ) {
            $css = \MyPHP\Plugins\Chromium\Runtime::filterCosmeticCss($host);
            if ($css !== null) {
                return $css;
            }
        }
        $h = BrowserRouting::normalizeDomain($host);
        if ($h === '') {
            return '';
        }
        $exempt = $this->cosmeticExceptions['*'] ?? [];
        $selectors = [];
        // Walk host and parent domains (e.g. sub.example.com -> example.com)
        $parts = explode('.', $h);
        for ($i = 0; $i <= (count($parts) - 2); ++$i) {
            $cand = implode('.', array_slice($parts, $i));
            if (isset($this->cosmeticExceptions[$cand])) {
                foreach ($this->cosmeticExceptions[$cand] as $sel => $_) {
                    $exempt[$sel] = true;
                }
            }
            if (isset($this->domainCosmetic[$cand])) {
                foreach ($this->domainCosmetic[$cand] as $sel) {
                    $selectors[$sel] = true;
                }
            }
        }
        foreach ($this->genericCosmetic as $sel) {
            $selectors[$sel] = true;
        }
        $active = [];
        foreach (array_keys($selectors) as $sel) {
            if (!isset($exempt[$sel])) {
                $active[] = $sel;
            }
            if (count($active) >= 800) {
                break;
            }
        }
        if ($active === []) {
            return '';
        }
        return implode(",\n", $active) . " {\n  display: none !important;\n}";
    }

    /** Refresh only the cache. The caller installs a snapshot of the current selections afterwards.
     * @param list<string> $enabledIds
     * @param null|Closure(string,array<string,string>):HttpResponse $request */
    public function refreshFromNetwork(string $cacheDir, array $enabledIds, ?Closure $request = null): bool
    {
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
            return false;
        }
        $request ??= self::download(...);
        $ok = true;
        foreach (array_intersect_key(self::CATALOG, array_fill_keys($enabledIds, true)) as $id => $meta) {
            $file = $cacheDir . '/' . $id . '.txt';
            $etagFile = $cacheDir . '/' . $id . '.etag';
            $etag = is_file($file) && is_file($etagFile)
                ? self::etag((string) @file_get_contents($etagFile, length: 1024))
                : null;
            try {
                $result = $request($meta['url'], $etag === null ? [] : ['If-None-Match' => $etag]);
                if ($result->status === 304 && $etag !== null) {
                    continue;
                }
                if (
                    $result->status !== 200
                    || str_contains(strtolower($result->headers['content-type'] ?? ''), 'text/html')
                    || !self::isFilterText($result->body)
                    || !self::replaceFile($file, $result->body)
                ) {
                    $ok = false;
                    continue;
                }
                $nextTag = self::etag($result->headers['etag'] ?? '');
                if (is_file($etagFile)) {
                    @unlink($etagFile);
                }
                if ($nextTag !== null) {
                    self::replaceFile($etagFile, $nextTag);
                }
            } catch (\RuntimeException) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** @param array<string,string> $headers */
    private static function download(string $url, array $headers): HttpResponse
    {
        $bytes = 0;
        return Http::send(
            'GET',
            $url,
            $headers,
            null,
            15.0,
            'https',
            'AGC Browser',
            'filter lists',
            onData: static function (string $chunk) use (&$bytes): void {
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_LIST_BYTES) {
                    throw new \RuntimeException('Filter list exceeds its size limit');
                }
            },
        );
    }

    private static function etag(string $value): ?string
    {
        return strlen($value) < 1024 && preg_match('/^(?:W\/)?"[^"\x00-\x20\x7f]*"$/D', $value) === 1 ? $value : null;
    }

    private static function replaceFile(string $file, string $contents): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (@file_put_contents($tmp, $contents) === strlen($contents) && @rename($tmp, $file)) {
            return true;
        }
        @unlink($tmp);
        return false;
    }

    private static function isFilterText(string $text): bool
    {
        return (
            strlen($text) <= self::MAX_LIST_BYTES
            && !str_contains($text, "\0")
            && !str_starts_with(ltrim($text), '<')
            && preg_match('/^(?:\|\||@@\|\||(?:0\.0\.0\.0|127\.0\.0\.1)[ \t]|[^!\n]*##)/m', $text) === 1
        );
    }

    /** Loads cached rules for the enabled lists only, without contacting a server.
     * @param list<string> $enabledIds */
    public function loadFromCache(string $cacheDir, array $enabledIds): int
    {
        $texts = [];
        foreach (array_intersect_key(self::CATALOG, array_fill_keys($enabledIds, true)) as $id => $_) {
            $file = $cacheDir . '/' . $id . '.txt';
            if (is_file($file) && !is_link($file)) {
                $text = @file_get_contents($file, length: self::MAX_LIST_BYTES + 1);
                if (is_string($text) && self::isFilterText($text)) {
                    $texts[] = $text;
                }
            }
        }
        $count = Runtime::filterReplace(implode("\n", $texts));
        if ($count !== null) {
            return $this->ruleCount = $count;
        }
        $this->reset();
        foreach ($texts as $text) {
            $this->parseText($text);
        }
        return $this->ruleCount;
    }

    private static function safeSelector(string $sel): bool
    {
        return (
            $sel !== ''
            && strlen($sel) <= 256
            && !str_contains($sel, '{')
            && !str_contains($sel, '}')
            && !str_contains($sel, '</style')
        );
    }
}
