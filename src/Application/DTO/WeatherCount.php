<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Outlook\WeatherCategory;

/**
 * The stored counts of one weather category and direction in one month (all
 * days of the month together, no dates). A month, as for the monthly counts,
 * so that the view can use only the months that are over (specs/003
 * FR-002).
 */
final readonly class WeatherCount
{
    public function __construct(
        public int $year,
        public int $month,
        public WeatherCategory $category,
        public Direction $direction,
        public int $scheduledFlights,
        public int $cancelledFlights,
        public int $countedDays,
    ) {
    }
}
