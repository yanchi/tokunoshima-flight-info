<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Outlook\WeatherCategory;

/**
 * The weather category of a day and the fingerprint of the thresholds that
 * made it: counts made with other thresholds mean another thing, so they are
 * never added together (specs/003-weather-outlook FR-008).
 */
final readonly class DayCategory
{
    public function __construct(
        public WeatherCategory $category,
        public string $scheme,
    ) {
    }
}
