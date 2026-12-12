<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * The only weather information that is stored (specs/003-weather-outlook):
 * one of a few categories, never a measured value and never a date.
 */
final readonly class WeatherCategory
{
    public function __construct(public WindBand $wind, public VisibilityBand $visibility)
    {
    }

    /**
     * @return string e.g. "windy_poor": the stored key
     */
    public function key(): string
    {
        return $this->wind->value.'_'.$this->visibility->value;
    }

    public static function fromKey(string $key): ?self
    {
        $parts = explode('_', $key);
        if (2 !== \count($parts)) {
            return null;
        }
        $wind = WindBand::tryFrom($parts[0]);
        $visibility = VisibilityBand::tryFrom($parts[1]);

        return null === $wind || null === $visibility ? null : new self($wind, $visibility);
    }
}
