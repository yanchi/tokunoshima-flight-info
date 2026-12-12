<?php

declare(strict_types=1);

namespace App\Application\Outlook;

/**
 * Whether the weather is collected and used (specs/003-weather-outlook). Off
 * unless the setting is exactly "1". Switching it on starts counts that
 * cannot be rebuilt, so it is the operator's decision after the thresholds
 * are approved.
 */
final readonly class WeatherSwitch
{
    public function __construct(private string $enabled)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled;
    }
}
