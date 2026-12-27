<?php

declare(strict_types=1);

namespace AgcBrowser;

/** Bounded local sources for the shared address panel. Never fetch a suggestion from the network. */
trait BrowserStateAddressMatches
{
    private array $addressMatches = [];

    private function webKitAddressMatches(string $typed): array
    {
        $spaces = $this->profileSpaceIds();
        $space = $this->spaces->selection;
        $profile = $this->activeProfile();
        $key = [$typed, $space, $profile, $spaces, $this->saved->revision, $this->history->revision];
        if (($this->addressMatches[0] ?? null) === $key) {
            return $this->addressMatches[1];
        }
        $matches = [];
        $visits = $this->history->search($profile, $typed, 12);
        // A completion is a separate row. Never edit the draft or accept it on Go.
        $prefix = strtolower($typed);
        if (preg_match('/^[a-z0-9][a-z0-9.-]{1,252}$/D', $prefix)) {
            foreach ($visits as $entry) {
                $host = strtolower((string) parse_url($entry->url, PHP_URL_HOST));
                if ($entry->visitCount > 1 && $host !== $prefix && str_starts_with($host, $prefix)) {
                    $matches["https://$host/"] = ['host:' . $entry->entryId, $host, 'globe'];
                    break;
                }
            }
        }
        foreach ($this->saved->addressMatches($space, $spaces, $typed) as $saved) {
            if (self::restorableWebKitURL($saved->url)) {
                $matches[$saved->url] = [
                    'saved:' . $saved->savedId,
                    $saved->title,
                    $saved->kind === BrowserSavedItems::FAVORITE ? 'star.fill' : 'pin.fill',
                ];
            }
        }
        foreach ($visits as $visit) {
            if (self::restorableWebKitURL($visit->url)) {
                $matches[$visit->url] ??= ['history:' . $visit->entryId, $visit->title, 'clock'];
            }
        }
        $this->addressMatches = [$key, $matches];
        return $matches;
    }

    private function chooseWebKitMatch(string $id): void
    {
        if (
            $this->isPrivate()
            || $this->privateWorkspace !== null
            || $this->closed
            || !in_array($id, array_column($this->addressSuggestions(), 'id'), true)
        ) {
            return;
        }
        if (str_starts_with($id, 'saved:')) {
            $saved = $this->saved->items[substr($id, 6)] ?? null;
            if ($saved && $this->isAccessibleSaved($saved) && self::restorableWebKitURL($saved->url)) {
                $this->openSaved($saved->savedId);
            }
            return;
        }
        $visit = $this->history->items[substr($id, 5)] ?? null;
        if ($visit && $visit->profileId === $this->activeProfile() && self::restorableWebKitURL($visit->url)) {
            $this->address = 'https://' . parse_url($visit->url, PHP_URL_HOST) . '/';
            $this->navigate();
        }
    }
}
