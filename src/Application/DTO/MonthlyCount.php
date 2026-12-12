<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;

/**
 * The stored counts of one month of one year and direction.
 */
final readonly class MonthlyCount
{
    public function __construct(
        public int $year,
        public int $month,
        public Direction $direction,
        public int $scheduledFlights,
        public int $cancelledFlights,
        public int $countedDays,
    ) {
    }
}
