<?php

declare(strict_types=1);

namespace App\Application\DTO;

/**
 * The coming days of /outlook (specs/003-weather-outlook). $available is
 * false when no forecast is kept (not fetched yet, or the source did not
 * answer for a long time); nothing is shown for the days then.
 */
final readonly class WeatherOutlookView
{
    /**
     * @param list<WeatherOutlookDay> $days
     */
    public function __construct(
        public bool $available,
        public array $days,
        public int $minFlights,
        public ?\DateTimeImmutable $fetchedAt = null,
    ) {
    }
}
