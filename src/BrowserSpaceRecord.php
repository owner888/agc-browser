<?php
declare(strict_types=1);

namespace AgcBrowser;

use MyPHP\Data\{Model, PersistentModel, Unique};

/** Space identity is independent from its login context and display name. */
#[Model, Unique(['spaceId'])]
final class BrowserSpaceRecord
{
    use PersistentModel;

    public string $spaceId;
    public string $name;
    public ?string $profileId;
    public int $position;
    public bool $selected = false;
    public string $icon = 'circle.fill';
    public ?float $themeX = null;
    public float $themeY = 0.5, $themeIntensity = 0.6;
    public int $themeColors = 1;
    public bool $themeComplementary = false;
    public ?float $themeTone = null;
    public float $themeGrain = 0.0;
    public string $themeTexture = 'grain';

    public function theme(): ?BrowserTheme
    {
        return $this->themeX === null ? null : new BrowserTheme($this->themeX, $this->themeY, $this->themeIntensity, $this->themeColors, $this->themeComplementary, $this->themeTone, $this->themeGrain, $this->themeTexture);
    }

    public function __construct(string $spaceId, string $name, ?string $profileId, int $position)
    {
        $this->spaceId = $spaceId; $this->name = $name; $this->profileId = $profileId; $this->position = $position;
    }
}
