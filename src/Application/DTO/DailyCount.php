<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;

/**
 * The numbers of flights of one day and direction
 * (specs/005-daily-cancellation-record). No flight is in it.
 */
final readonly class DailyCount
{
    public function __construct(
        public ServiceDate $date,
        public Direction $direction,
        public int $scheduledFlights,
        public int $cancelledFlights,
    ) {
    }
}
