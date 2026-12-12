<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

use App\Domain\Flight\Direction;

/**
 * The counts of one calendar month (all years together) and direction, as
 * shown. The numbers and the stage are null while there are too few flights:
 * nothing is shown then (SC-003). Not stored.
 */
final readonly class CalendarMonthSummary
{
    public function __construct(
        public int $month,
        public Direction $direction,
        /** @var non-empty-list<int> the years counted, ascending */
        public array $years,
        public int $countedDays,
        public ?int $scheduledFlights,
        public ?int $cancelledFlights,
        public ?OutlookStage $stage,
    ) {
    }

    public function isSufficient(): bool
    {
        return null !== $this->stage;
    }
}
