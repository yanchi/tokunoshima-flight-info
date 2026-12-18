<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Outlook\OutlookStage;

/**
 * The stored counts of the days that had one stage shown the day before, in
 * one month and direction (specs/004-outlook-accuracy). The rows of other
 * settings (scheme, scale) are not added together.
 */
final readonly class AccuracyCount
{
    public function __construct(
        public string $scheme,
        public string $scale,
        public int $year,
        public int $month,
        public Direction $direction,
        public OutlookStage $stage,
        public int $scheduledFlights,
        public int $cancelledFlights,
        public int $countedDays,
    ) {
    }
}
