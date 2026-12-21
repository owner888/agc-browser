<?php

declare(strict_types=1);

namespace AgcBrowser;

use Closure;
use MyPHP\{
    App,
    Clipboard,
    Dialog,
    FileFilter,
    OpenDialogOptions,
    PasswordPromptDecision,
    PasswordPromptRequest,
    PathName,
    SaveDialogOptions
};
use MyPHP\Plugins\Chromium\{PasswordEntry, Passwords};

/** Password Manager state and actions: Chromium Save/Update prompt, Manage Passwords routing, Touch ID unlock, CRUD & CSV. */
trait BrowserStatePasswords
{
    public const PASSWORD_UNLOCK_TTL = 60.0;

    /** Invoked when a tab or menu asks to open Settings › Passwords. @var ?Closure(?string): void */
    public ?Closure $onOpenPasswords = null;

    /** Pending Save / Update Password popover for the active tab (null when closed).
     * @var ?array{tabId: string, origin: string, host: string, url: string, isUpdate: bool} */
    public ?array $passwordPrompt = null;
    public string $passwordPromptUsername = '', $passwordPromptPassword = '';
    public bool $passwordPromptReveal = false;
    private ?Closure $passwordPromptDecide = null;

    // Settings › Passwords state (active regular profile).
    public bool $passwordsSupported = false, $passwordsLoading = false;
    public bool $passwordsOfferToSave = true, $passwordsAutoSignIn = true;
    public string $passwordsQuery = '', $passwordsError = '', $passwordsRevealedKey = '';
    public bool $passwordsAdding = false, $passwordFormReveal = false;
    public ?string $passwordsEditingKey = null;
    public string
        $passwordFormUrl = '',
        $passwordFormUsername = '',
        $passwordFormPassword = '',
        $passwordFormNote = '',
        $passwordFormError = ''
    ;
    /** @var list<PasswordEntry> */
    public array $passwordsEntries = [];
    public int $passwordsLockRevision = 0;
    private float $passwordsUnlockedUntil = 0.0;
    private int $passwordsFetchGeneration = 0;

    /** Optional test double for headless unit tests when no CEF runtime is loaded.
     * @var ?array{
     *   supported?: Closure(): bool,
     *   getPrefs?: Closure(?string): array{offerToSave: bool, autoSignIn: bool},
     *   setPrefs?: Closure(?string, bool, bool): bool,
     *   list?: Closure(?string, Closure): bool,
     *   add?: Closure(?string, string, string, string, string, ?string, ?Closure): bool,
     *   update?: Closure(?string, PasswordEntry, string, string, string, ?Closure): bool,
     *   remove?: Closure(?string, PasswordEntry, ?Closure): bool,
     *   authenticate?: Closure(string, Closure): bool,
     *   now?: Closure(): float,
     *   clipboard?: Closure(string): void
     * }
     */
    private static ?array $passwordsTestBackend = null;

    /** @internal Injects a headless test backend (null restores production Chromium runtime). */
    public static function setPasswordsTestBackend(?array $backend): void
    {
        self::$passwordsTestBackend = $backend;
    }

    private function passwordsNow(): float
    {
        if (isset(self::$passwordsTestBackend['now'])) {
            return (float) self::$passwordsTestBackend['now']();
        }
        return hrtime(true) / 1e9;
    }

    private function passwordsActiveProfileId(): ?string
    {
        if ($this->isPrivate()) {
            return null;
        }
        return $this->activeProfile();
    }

    /** Handles Chromium's native Save/Update password prompt for a regular tab. */
    public function handlePasswordPrompt(string $tabId, PasswordPromptRequest $request, Closure $decide): void
    {
        if ($this->isPrivate() || $this->tabs->selection !== $tabId || $request->password === '') {
            $decide(PasswordPromptDecision::dismiss());
            return;
        }
        $this->dismissPasswordPrompt();
        $host = BrowserPasswords::hostForUrl($request->url !== '' ? $request->url : $request->origin);
        $this->passwordPrompt = [
            'tabId' => $tabId,
            'origin' => $request->origin,
            'host' => $host !== '' ? $host : $request->origin,
            'url' => $request->url,
            'isUpdate' => $request->isUpdate,
        ];
        $this->passwordPromptUsername = $request->username;
        $this->passwordPromptPassword = $request->password;
        $this->passwordPromptReveal = false;
        $this->passwordPromptDecide = $decide;
    }

    public function togglePasswordPromptReveal(): void
    {
        $this->passwordPromptReveal = !$this->passwordPromptReveal;
    }

    public function acceptPasswordPrompt(): void
    {
        $prompt = $this->passwordPrompt;
        $decide = $this->passwordPromptDecide;
        if ($prompt === null || $decide === null || $this->passwordPromptPassword === '') {
            return;
        }
        $isUpdate = $prompt['isUpdate'];
        $username = $this->passwordPromptUsername;
        $password = $this->passwordPromptPassword;
        $this->clearPasswordPromptState();
        $decide(PasswordPromptDecision::save($username, $password));
        $this->showToast(
            $isUpdate ? String(localized: 'Password updated') : String(localized: 'Password saved'),
            'key.fill',
            $prompt['host'],
        );
        if ($this->passwordsSupported) {
            $this->refreshPasswords();
        }
    }

    public function neverPasswordPrompt(): void
    {
        $prompt = $this->passwordPrompt;
        $decide = $this->passwordPromptDecide;
        if ($prompt === null || $decide === null) {
            return;
        }
        $this->clearPasswordPromptState();
        $decide(PasswordPromptDecision::never());
        $this->showToast(
            String(localized: 'Passwords won\'t be saved for this site'),
            'key.slash',
            $prompt['host'],
        );
        if ($this->passwordsSupported) {
            $this->refreshPasswords();
        }
    }

    public function dismissPasswordPrompt(): void
    {
        $decide = $this->passwordPromptDecide;
        $this->clearPasswordPromptState();
        if ($decide !== null) {
            $decide(PasswordPromptDecision::dismiss());
        }
    }

    private function clearPasswordPromptState(): void
    {
        $this->passwordPrompt = null;
        $this->passwordPromptUsername = '';
        $this->passwordPromptPassword = '';
        $this->passwordPromptReveal = false;
        $this->passwordPromptDecide = null;
    }

    /** Handles clicking "Manage passwords..." inside Chromium's native autofill dropdown popup. */
    public function handleManagePasswordsRequest(string $tabId, string $url): void
    {
        $host = BrowserPasswords::hostForUrl($url);
        $this->openPasswordManager($host !== '' ? $host : null);
    }

    public function openPasswordManager(?string $filterHost = null): void
    {
        $this->closeSiteSettings();
        if ($filterHost !== null) {
            $this->passwordsQuery = $filterHost;
        }
        $this->refreshPasswords();
        $this->onOpenPasswords?->__invoke($filterHost);
    }

    public function isPasswordsUnlocked(): bool
    {
        return $this->passwordsUnlockedUntil > $this->passwordsNow();
    }

    public function lockPasswords(): void
    {
        $this->passwordsUnlockedUntil = 0.0;
        $this->passwordsRevealedKey = '';
        $this->passwordsEditingKey = null;
        $this->passwordFormPassword = '';
        $this->passwordsLockRevision++;
    }

    public function refreshPasswords(): void
    {
        if ($this->isPrivate()) {
            $this->passwordsSupported = false;
            $this->passwordsEntries = [];
            $this->passwordsLoading = false;
            return;
        }
        $profileId = $this->passwordsActiveProfileId();
        $supported = isset(self::$passwordsTestBackend['supported'])
            ? (bool) self::$passwordsTestBackend['supported']()
            : Passwords::isSupported();
        $this->passwordsSupported = $supported;
        $prefs = isset(self::$passwordsTestBackend['getPrefs'])
            ? self::$passwordsTestBackend['getPrefs']($profileId)
            : Passwords::getPrefs($profileId);
        $this->passwordsOfferToSave = (bool) ($prefs['offerToSave'] ?? true);
        $this->passwordsAutoSignIn = (bool) ($prefs['autoSignIn'] ?? true);
        if (!$supported) {
            $this->passwordsLoading = false;
            $this->passwordsEntries = [];
            $this->passwordsError = '';
            return;
        }
        $this->passwordsLoading = true;
        $this->passwordsError = '';
        $gen = ++$this->passwordsFetchGeneration;
        $done = function (?array $entries) use ($gen): void {
            if ($gen !== $this->passwordsFetchGeneration) {
                return;
            }
            $this->passwordsLoading = false;
            if ($entries === null) {
                $this->passwordsError = String(localized: 'Could not read saved passwords for this profile.');
                return;
            }
            $this->passwordsEntries = $entries;
        };
        $started = isset(self::$passwordsTestBackend['list'])
            ? (bool) self::$passwordsTestBackend['list']($profileId, $done)
            : Passwords::list($profileId, $done);
        if (!$started) {
            $this->passwordsLoading = false;
            $this->passwordsError = String(localized: 'Password store is not ready yet.');
        }
    }

    public function setPasswordsOfferToSave(bool $enabled): void
    {
        $this->passwordsOfferToSave = $enabled;
        $profileId = $this->passwordsActiveProfileId();
        if (isset(self::$passwordsTestBackend['setPrefs'])) {
            self::$passwordsTestBackend['setPrefs']($profileId, $enabled, $this->passwordsAutoSignIn);
        } else {
            Passwords::setPrefs($profileId, $enabled, $this->passwordsAutoSignIn);
        }
    }

    public function setPasswordsAutoSignIn(bool $enabled): void
    {
        $this->passwordsAutoSignIn = $enabled;
        $profileId = $this->passwordsActiveProfileId();
        if (isset(self::$passwordsTestBackend['setPrefs'])) {
            self::$passwordsTestBackend['setPrefs']($profileId, $this->passwordsOfferToSave, $enabled);
        } else {
            Passwords::setPrefs($profileId, $this->passwordsOfferToSave, $enabled);
        }
    }

    /** @return array{saved: list<PasswordEntry>, blocked: list<PasswordEntry>} */
    public function filteredPasswords(): array
    {
        return BrowserPasswords::filterEntries($this->passwordsEntries, $this->passwordsQuery);
    }

    /** Gates sensitive password actions (reveal, copy secret, edit, export) behind macOS Touch ID / account password. */
    public function authenticateForPasswords(string $reason, Closure $onSuccess): void
    {
        if ($this->isPasswordsUnlocked()) {
            $this->passwordsUnlockedUntil = $this->passwordsNow() + self::PASSWORD_UNLOCK_TTL;
            $onSuccess();
            return;
        }
        $done = function (bool $ok) use ($onSuccess): void {
            if (!$ok) {
                $this->showToast(String(localized: 'Authentication canceled'), 'lock.fill');
                return;
            }
            $this->passwordsUnlockedUntil = $this->passwordsNow() + self::PASSWORD_UNLOCK_TTL;
            $this->passwordsLockRevision++;
            $onSuccess();
        };
        $started = isset(self::$passwordsTestBackend['authenticate'])
            ? (bool) self::$passwordsTestBackend['authenticate']($reason, $done)
            : Passwords::authenticate($reason, $done);
        if (!$started) {
            $this->showToast(String(localized: 'Authentication is unavailable'), 'lock.fill');
        }
    }

    public function toggleRevealPassword(string $key): void
    {
        if ($this->passwordsRevealedKey === $key) {
            $this->passwordsRevealedKey = '';
            return;
        }
        $this->authenticateForPasswords(
            String(localized: 'View saved password in AGC Browser'),
            function () use ($key): void {
                $this->passwordsRevealedKey = $key;
            },
        );
    }

    public function copyPasswordUsername(PasswordEntry $entry): void
    {
        if (isset(self::$passwordsTestBackend['clipboard'])) {
            self::$passwordsTestBackend['clipboard']($entry->username);
        } else {
            Clipboard::writeText($entry->username);
        }
        $this->showToast(String(localized: 'Username copied'), 'doc.on.doc', $entry->host());
    }

    public function copyPasswordSecret(PasswordEntry $entry): void
    {
        $this->authenticateForPasswords(
            String(localized: 'Copy saved password in AGC Browser'),
            function () use ($entry): void {
                if (isset(self::$passwordsTestBackend['clipboard'])) {
                    self::$passwordsTestBackend['clipboard']($entry->password);
                } else {
                    Clipboard::writeText($entry->password);
                }
                $this->showToast(String(localized: 'Password copied'), 'key.fill', $entry->host());
            },
        );
    }

    public function startAddPassword(): void
    {
        $this->passwordsAdding = true;
        $this->passwordsEditingKey = null;
        $this->passwordFormUrl = '';
        $this->passwordFormUsername = '';
        $this->passwordFormPassword = '';
        $this->passwordFormNote = '';
        $this->passwordFormError = '';
        $this->passwordFormReveal = false;
    }

    public function startEditPassword(PasswordEntry $entry): void
    {
        $this->authenticateForPasswords(
            String(localized: 'Edit saved password in AGC Browser'),
            function () use ($entry): void {
                $this->passwordsAdding = false;
                $this->passwordsEditingKey = $entry->key();
                $this->passwordFormUrl = $entry->url;
                $this->passwordFormUsername = $entry->username;
                $this->passwordFormPassword = $entry->password;
                $this->passwordFormNote = $entry->note;
                $this->passwordFormError = '';
                $this->passwordFormReveal = false;
            },
        );
    }

    public function cancelPasswordForm(): void
    {
        $this->passwordsAdding = false;
        $this->passwordsEditingKey = null;
        $this->passwordFormUrl = '';
        $this->passwordFormUsername = '';
        $this->passwordFormPassword = '';
        $this->passwordFormNote = '';
        $this->passwordFormError = '';
        $this->passwordFormReveal = false;
    }

    public function savePasswordForm(): void
    {
        $this->passwordFormError = '';
        if ($this->passwordFormPassword === '') {
            $this->passwordFormError = String(localized: 'Password cannot be empty.');
            return;
        }
        $profileId = $this->passwordsActiveProfileId();
        if ($this->passwordsAdding) {
            $url = BrowserPasswords::normalizeUrl($this->passwordFormUrl);
            if ($url === null) {
                $this->passwordFormError = String(localized: 'Enter a valid HTTP or HTTPS website address.');
                return;
            }
            $realm = BrowserPasswords::signonRealmForUrl($url);
            $done = function (bool $ok) use ($url): void {
                if (!$ok) {
                    $this->passwordFormError = String(localized: 'Could not save password.');
                    return;
                }
                $this->cancelPasswordForm();
                $this->refreshPasswords();
                $this->showToast(String(localized: 'Password added'), 'key.fill', BrowserPasswords::hostForUrl($url));
            };
            $started = isset(self::$passwordsTestBackend['add'])
                ? (bool) self::$passwordsTestBackend['add'](
                    $profileId,
                    $url,
                    $this->passwordFormUsername,
                    $this->passwordFormPassword,
                    $this->passwordFormNote,
                    $realm,
                    $done,
                )
                : Passwords::add(
                    $profileId,
                    $url,
                    $this->passwordFormUsername,
                    $this->passwordFormPassword,
                    $this->passwordFormNote,
                    $realm,
                    $done,
                );
            if (!$started) {
                $this->passwordFormError = String(localized: 'Password store is unavailable.');
            }
            return;
        }
        if ($this->passwordsEditingKey === null) {
            return;
        }
        $target = null;
        foreach ($this->passwordsEntries as $e) {
            if ($e->key() === $this->passwordsEditingKey) {
                $target = $e;
                break;
            }
        }
        if ($target === null) {
            $this->cancelPasswordForm();
            return;
        }
        $done = function (bool $ok) use ($target): void {
            if (!$ok) {
                $this->passwordFormError = String(localized: 'Could not update password.');
                return;
            }
            $this->cancelPasswordForm();
            $this->refreshPasswords();
            $this->showToast(String(localized: 'Password updated'), 'key.fill', $target->host());
        };
        $started = isset(self::$passwordsTestBackend['update'])
            ? (bool) self::$passwordsTestBackend['update'](
                $profileId,
                $target,
                $this->passwordFormUsername,
                $this->passwordFormPassword,
                $this->passwordFormNote,
                $done,
            )
            : Passwords::update(
                $profileId,
                $target,
                $this->passwordFormUsername,
                $this->passwordFormPassword,
                $this->passwordFormNote,
                $done,
            );
        if (!$started) {
            $this->passwordFormError = String(localized: 'Password store is unavailable.');
        }
    }

    public function deletePasswordEntry(PasswordEntry $entry): void
    {
        $profileId = $this->passwordsActiveProfileId();
        $done = function (bool $ok) use ($entry): void {
            if (!$ok) {
                $this->showToast(String(localized: 'Could not remove entry'), 'exclamationmark.triangle');
                return;
            }
            if ($this->passwordsRevealedKey === $entry->key()) {
                $this->passwordsRevealedKey = '';
            }
            if ($this->passwordsEditingKey === $entry->key()) {
                $this->cancelPasswordForm();
            }
            $this->refreshPasswords();
            $this->showToast(
                $entry->blockedByUser
                    ? String(localized: 'Site removed from declined list')
                    : String(localized: 'Password deleted'),
                'trash',
                $entry->host(),
            );
        };
        if (isset(self::$passwordsTestBackend['remove'])) {
            self::$passwordsTestBackend['remove']($profileId, $entry, $done);
        } else {
            Passwords::remove($profileId, $entry, $done);
        }
    }

    public function importPasswordsCsv(): void
    {
        if (!$this->passwordsSupported) {
            return;
        }
        $paths = Dialog::open(new OpenDialogOptions(
            title: String(localized: 'Import Passwords CSV'),
            filters: [new FileFilter('CSV', ['csv'])],
            directories: false,
            multiple: false,
            parent: $this->window,
        ));
        if ($paths === null || $paths === [] || !is_file($paths[0])) {
            return;
        }
        $raw = @file_get_contents($paths[0]);
        if (!is_string($raw)) {
            $this->showToast(String(localized: 'Could not read CSV file'), 'exclamationmark.triangle');
            return;
        }
        $this->importPasswordsCsvString($raw);
    }

    /** Parses and imports Chrome-format CSV credentials into the active persistent profile. */
    public function importPasswordsCsvString(string $csv): array
    {
        $parsed = BrowserPasswords::parseChromeCsv($csv);
        $entries = $parsed['entries'];
        $skipped = $parsed['skipped'];
        if ($entries === []) {
            $this->showToast(String(localized: 'No valid passwords found in CSV'), 'exclamationmark.triangle');
            return ['imported' => 0, 'skipped' => $skipped];
        }
        $profileId = $this->passwordsActiveProfileId();
        $remaining = count($entries);
        $imported = 0;
        foreach ($entries as $item) {
            $done = function (bool $ok) use (&$remaining, &$imported, $skipped): void {
                if ($ok) {
                    $imported++;
                }
                if (--$remaining <= 0) {
                    $this->refreshPasswords();
                    $subtitle = $skipped > 0 ? "$imported imported, $skipped skipped" : "$imported imported";
                    $this->showToast(String(localized: 'Passwords imported'), 'square.and.arrow.down', $subtitle);
                }
            };
            $started = isset(self::$passwordsTestBackend['add'])
                ? (bool) self::$passwordsTestBackend['add'](
                    $profileId,
                    $item['url'],
                    $item['username'],
                    $item['password'],
                    $item['note'],
                    $item['signonRealm'],
                    $done,
                )
                : Passwords::add(
                    $profileId,
                    $item['url'],
                    $item['username'],
                    $item['password'],
                    $item['note'],
                    $item['signonRealm'],
                    $done,
                );
            if (!$started) {
                $done(false);
            }
        }
        return ['imported' => $imported, 'skipped' => $skipped];
    }

    public function exportPasswordsCsv(): void
    {
        if (!$this->passwordsSupported) {
            return;
        }
        $this->authenticateForPasswords(
            String(localized: 'Export saved passwords from AGC Browser'),
            function (): void {
                App::go(function (): void {
                    $path = Dialog::save(new SaveDialogOptions(
                        parent: $this->window,
                        title: String(localized: 'Export Passwords CSV'),
                        defaultPath: rtrim(App::path(PathName::Downloads), '/') . '/AGC Browser Passwords.csv',
                    ));
                    if ($path === null || $path === '') {
                        return;
                    }
                    $csv = BrowserPasswords::exportChromeCsv($this->passwordsEntries);
                    if (@file_put_contents($path, $csv) === false) {
                        $this->showToast(String(localized: 'Could not write CSV file'), 'exclamationmark.triangle');
                        return;
                    }
                    @chmod($path, 0600);
                    $this->showToast(String(localized: 'Passwords exported'), 'square.and.arrow.up', basename($path));
                });
            },
        );
    }
}
