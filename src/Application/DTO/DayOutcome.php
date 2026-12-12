<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;

/**
 * What one direction of one finished day adds to the counts: two numbers and
 * nothing else. It is not stored as it is (specs/002-cancellation-outlook
 * FR-001 to FR-003).
 */
final readonly class DayOutcome
{
    public function __construct(
        public Direction $direction,
        public int $scheduledFlights,
        public int $cancelledFlights,
    ) {
        if ($scheduledFlights < 1 || $cancelledFlights < 0 || $cancelledFlights > $scheduledFlights) {
            throw new \InvalidArgumentException('The cancelled flights must be between 0 and the scheduled flights.');
        }
    }
}
