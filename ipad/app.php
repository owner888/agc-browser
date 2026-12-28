<?php

declare(strict_types=1);

use AgcBrowser\{BrowserPadSessions, BrowserProfiles, BrowserState, IPad\WebKitPreview};
use MyPHP\{App, Device, DevTools, PageOptions, Window, WindowOptions};
use MyPHP\Native\iOS;
use MyPHP\UI\Content;

if (!class_exists(App::class)) {
    require (getenv('MYPHP_HOME') ?: throw new RuntimeException('Run with the MyPHP CLI.')) . '/src/autoload.php';
}
if (!App::isIOS() || !Device::isPad()) {
    throw new RuntimeException('This preview runs on iPadOS only.');
}

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/WebKitPreview.php';

$preview = new WebKitPreview(online: true);
App::setName('AGC Browser');
// UIKit can reconnect after the last window has disappeared.
App::onWindowAllClosed(static function (): void {});
App::whenReady(static function () use ($preview): void {
    try {
        $preview->prepare();
    } catch (Throwable $error) {
        // Still present the workspace. The factory refuses every native tab
        // without compiled rules, and openTab reports the failure in the UI.
        MyPHP\Logger::error('Cannot prepare preview rules: ' . $error->getMessage(), 'browser');
    }
    $states = [];
    $sessions = [];
    $initial = true;
    iOS::windows(
        connect: static function (int $id, string $session, string $ticket) use (
            &$states,
            &$sessions,
            &$initial,
            $preview,
        ): void {
            $sessions[$id] = $session;
            try {
                $root = App::path(MyPHP\PathName::UserData);
                $file = BrowserPadSessions::snapshot(
                    $root,
                    $session,
                    array_keys(BrowserPadSessions::open()),
                    $sessions,
                );
                if ($file === null && array_any($states, static fn(BrowserState $s) => $s->profiles->webKitWorkspace)) {
                    throw new RuntimeException('The saved window is still connected');
                }
                $profiles = $file === null ? BrowserProfiles::iPad($root) : BrowserProfiles::memory();
                if ($file === null) {
                    App::setLocale($profiles->language());
                }
                $state = new BrowserState($profiles, skipOnboarding: $file !== null, preview: $preview);
                if ($file !== null) {
                    $state->attachPadSession($file);
                } else {
                    $state->claimWindowRecord();
                }
            } catch (Throwable $e) {
                MyPHP\Logger::error(
                    'Cannot open the iPad workspace. Using temporary storage: ' . $e::class . ':' . $e->getLine(),
                    'browser',
                );
                $state = new BrowserState(BrowserProfiles::memory(), preview: $preview);
                $state->error = 'Cannot open the saved workspace. This session is temporary.';
                $state->showError = true;
            }
            $states[$id] = $state;
            $state->window = new Window(new WindowOptions(
                title: App::name(),
                content: Content::file(__DIR__ . '/view.php', $state),
                page: new PageOptions(devTools: DevTools::Disabled),
            ));
            if ($initial && isset($root) && $state->canRestorePadTabs()) {
                $initial = false;
                $state->window->on('readyToShow', static fn() => App::later(
                    static fn() => BrowserPadSessions::reconnect($root, $session),
                ));
            }
            $state->window->on('closed', static function () use (&$states, &$sessions, $id): void {
                $state = $states[$id];
                unset($states[$id], $sessions[$id]);
                $state->windowClosed();
            });
            if ($ticket !== '') {
                foreach ($states as $other) {
                    if ($other !== $state && $other->deliverPadTab($ticket, $state)) {
                        break;
                    }
                }
            }
            $state->startWebKitWorkspace();
            if ($ticket === '' && !$state->tabs->items && !$state->showError && $state->allowsWebNavigation()) {
                $state->startLikeArc();
            }
        },
        resign: static function (int $id) use (&$states): void {
            $states[$id]->resignWebKitWorkspace();
        },
        openURL: static function (int $id, string $input) use (&$states): void {
            if (($address = BrowserState::externalWebKitAddress($input)) !== null) {
                $states[$id]->reviewWebKitAddress($address);
            }
        },
    );
});
App::run();
