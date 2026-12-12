<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\ServiceDate;

/**
 * What the weather source says about one day (JST) at the airport, over the
 * operating hours. Held in memory only; the counts keep a category, never
 * these values.
 */
final readonly class DayWeather
{
    public function __construct(
        public ServiceDate $day,
        public float $maxGustKmh,
        public float $minVisibilityMeters,
    ) {
    }
}
