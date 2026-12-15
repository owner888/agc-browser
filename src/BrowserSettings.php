<?php
declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\{Window, WindowOptions};
use MyPHP\UI\Content;

/**
 * The Settings window, as Nook's (SettingsWindow, SettingsUtils, SettingsNavigation): one for the app, as SwiftUI's Settings
 * scene, a fixed sidebar of the tabs under a search field beside the tab's page, Back and Forward through every tab visited.
 * Its pages change the regular window last used (BrowserApplication's), whose state the settings are kept through.
 */
final class BrowserSettings
{
    /** Nook's window size, its least: System Settings is resizable and remembers its size. */
    public const WIDTH = 780, HEIGHT = 540;
    /** Nook's sidebar width. */
    public const SIDEBAR = 230;
    /**
     * Nook's SettingsTabs, those AGC has settings of: the name, the symbol, the chip's color and the words a search also finds
     * it by. Spaces (accent colors) is Nook's too and comes with its settings.
     * @var array<string, array{0: string, 1: string, 2: \Color, 3: list<string>}>
     */
    public const TABS = [
        'general' => ['General', 'gearshape', \Color::gray, ['startup', 'search engine', 'tabs', 'quit', 'update', 'language']],
        'appearance' => ['Appearance', 'paintbrush', \Color::pink, ['theme', 'dark', 'light', 'sidebar', 'icon']],
        'ai' => ['AI', 'sparkles', \Color::purple, ['gemini', 'openrouter', 'ollama', 'mcp']],
        'privacy' => ['Privacy', 'lock.shield', \Color::blue, ['cookies', 'cache', 'tracking', 'website data', 'history']],
        'adBlocker' => ['Ad Blocker', 'shield.lefthalf.filled', \Color::green, ['ads', 'filters', 'blocking', 'allowlist', 'whitelist']],
        'links' => ['Links', 'link', \Color::mint, ['air traffic control', 'routing', 'rules', 'domains', 'external', 'mini window']],
        'shortcuts' => ['Shortcuts', 'keyboard', \Color::indigo, ['keyboard', 'keys', 'hotkeys']],
        'extensions' => ['Extensions', 'puzzlepiece.extension', \Color::teal, ['web extensions', 'chrome', 'add-ons']],
        'developer' => ['Developer', 'hammer', \Color::gray, ['devtools', 'inspector', 'console', 'network', 'mcp', 'browser control']],
        'tweaks' => ['Tweaks', 'wand.and.stars', \Color::orange, ['youtube', 'shorts', 'thumbnails', 'sponsorblock', 'facebook', 'instagram', 'reels', 'download', 'social media']],
    ];
    /** Nook's sidebarGroups: groups set apart by space. @var list<list<string>> */
    public const GROUPS = [['general', 'appearance'], ['ai'], ['privacy', 'adBlocker', 'links'], ['shortcuts', 'extensions', 'developer'], ['tweaks']];

    /** The tab shown, the search's text, the row under the pointer. */
    public string $tab = 'general', $query = '', $hovered = '';
    /** Every tab visited before and after this one (Nook's back and forward). @var list<string> */
    public array $back = [], $forward = [];
    public ?Window $window = null;

    /** @param Closure(): ?BrowserState $target the regular window whose state the pages change */
    public function __construct(private readonly Closure $target) {}

    public function target(): ?BrowserState
    {
        $s = ($this->target)();
        return $s === null || $s->isPrivate() || $s->window?->isDestroyed() ? null : $s; // BrowserApplication lets a closed window go
    }

    /** Settings… (⌘,): the window, made once and brought forward after, as the Settings scene's; on $tab when one is named
     * (Manage Extensions…). */
    public function show(?string $tab = null): void
    {
        if ($tab !== null) { $this->select($tab); }
        if ($this->window !== null && !$this->window->isDestroyed()) { $this->window->focus(); return; }
        $this->window = new Window(new WindowOptions(title: String(localized: 'Settings'), width: self::WIDTH, height: self::HEIGHT,
            minWidth: self::WIDTH, minHeight: self::HEIGHT, stateKey: 'settings', content: Content::file(__DIR__ . '/../settings.php', $this)));
        $this->window->on('closed', function (): void { $this->window = null; });
    }

    /** A pick in the sidebar: a fresh move abandons the forward history, as a browser's. */
    public function select(string $tab): void
    {
        if ($tab === $this->tab || !isset(self::TABS[$tab])) { return; }
        $this->back[] = $this->tab;
        $this->forward = [];
        $this->tab = $tab;
    }

    public function goBack(): void
    {
        if ($this->back === []) { return; }
        $this->forward[] = $this->tab;
        $this->tab = array_pop($this->back);
    }

    public function goForward(): void
    {
        if ($this->forward === []) { return; }
        $this->back[] = $this->tab;
        $this->tab = array_pop($this->forward);
    }

    /** Nook's SettingsTabs.matches: the name, in the language shown or in English, or one of its words. */
    public function matches(string $tab): bool
    {
        $term = mb_strtolower(trim($this->query));
        if ($term === '') { return true; }
        [$name, , , $words] = self::TABS[$tab];
        if (str_contains(mb_strtolower($name), $term) || str_contains(mb_strtolower(String(localized: $name)), $term)) { return true; }
        foreach ($words as $w) { if (str_contains($w, $term)) { return true; } }
        return false;
    }
}
