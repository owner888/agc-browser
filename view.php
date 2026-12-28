<?php

declare(strict_types=1);

use MyPHP\App;

$workspace = require __DIR__ . '/src/Views/BrowserWorkspace.php';
$tabRow = fn(array $row) => Label(
    Text(verbatim: $this->tabLabel($row)),
    systemImage: $row['favicon'] !== null
        ? null
        : (\MyPHP\Device::isTouch() && $row['url'] === 'about:blank' ? 'doc' : 'globe'),
    image: $row['favicon'],
)->id('ord-row-' . $row['id'])->tag($row['id']);
$openTab = fn() => App::later(fn() => $this->requestNewTab());
// Compact Back clears selection with null. BrowserTabs uses '' for no active tab.
$selection = new Binding(
    get: fn() => $this->tabs->selection !== '' ? $this->tabs->selection : null,
    set: fn(?string $id) => $this->tabs->selection = $id ?? '',
);

$compose = function (bool $compact) use ($workspace, $tabRow, $openTab, $selection) {
    if ($this->privateWorkspace !== null) {
        return ($this->privateBody)()->id('private-workspace');
    }
    $tab = $this->tabs->active();
    $web = $this->activeView();
    $closeTab = fn() => Button(
        action: fn() => $tab !== null ? App::later(fn() => $this->closeTab($tab['id'])) : null,
        label: Label('Close Tab', systemImage: 'xmark'),
    )
        ->disabled($tab === null)
        ->help('Close Tab');

    [$sidebar, $detail, $decorate] = $workspace(
        ListView(selection: $selection),
        $tab,
        $web === null ? null : WebView($web),
        $tabRow,
        $openTab,
        $closeTab,
        $compact,
    );
    $root = $decorate(NavigationSplitView(columnVisibility: $this->visibility, sidebar: $sidebar, detail: $detail));
    if ($this->profiles->webKitWorkspace && !$this->isPrivate() && !$this->onboardingVisible) {
        $root->sheet(isPresented: $this->settingsPresented, content: fn() => \AgcBrowser\BrowserSettingsPages::sheet(
            $this,
        ));
    }
    if ($this->onboardingVisible || $this->settingsPresented) {
        return $root;
    }
    if (
        $this->preview !== null
        && !$this->libraryVisible
        && !$this->createMenuVisible
        && !$this->readerVisible
        && !$this->overviewVisible
    ) {
        $commands = [
            ',' => $this->presentSettings(...),
            'l' => $this->openCommandBar(...),
            't' => $this->requestNewTab(...),
            'w' => fn() => $tab !== null ? $this->closeTab($tab['id']) : null,
            'r' => fn() => $tab !== null && !($tab['loading'] ?? false) ? $this->reload($tab['id']) : null,
            'f' => $this->showFind(...),
        ];
        foreach ($commands as $letter => $action) {
            $root->onKeyPress($letter, static function (KeyPress $key) use ($action) {
                if ($key->modifiers !== [EventModifiers::command]) {
                    return KeyPressResult::ignored;
                }
                App::later($action);
                return KeyPressResult::handled;
            });
        }
    }
    // One active Space owns the iPad scene's appearance. Return to the
    // system preference for private browsing, reset or an unthemed Space.
    if ($this->preview !== null) {
        $root->preferredColorScheme(match ($this->activeTheme()?->appearance) {
            'dark' => ColorScheme::dark,
            'light' => ColorScheme::light,
            default => null,
        });
    }
    return $root;
};

return fn() => \MyPHP\Device::isTouch() ? new \AgcBrowser\BrowserPadCommands($this, $compose) : $compose(false);
