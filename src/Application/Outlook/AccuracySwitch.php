<?php

declare(strict_types=1);

namespace App\Application\Outlook;

/**
 * Whether the stage shown the day before is kept and checked against the
 * day's cancellations (specs/004-outlook-accuracy). Off unless the setting is
 * exactly "1", and off while the outlook page is not shown or the weather is
 * not used: there is no stage to keep then.
 */
final readonly class AccuracySwitch
{
    public function __construct(private string $enabled, private OutlookVisibility $visibility, private WeatherSwitch $weather)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled && $this->visibility->isVisible() && $this->weather->isEnabled();
    }
}
