<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CalendarMonthSummary;

/**
 * What /outlook shows. Nothing of it is stored. The last day counted is not
 * here: with the running month left out, it would let a reader work out the
 * counts of a single day from two visits.
 */
final readonly class OutlookView
{
    /**
     * @param ?int                                            $latestYear the newest month that is included, with $latestMonth
     * @param array<int, array<string, CalendarMonthSummary>> $months     calendar month => direction value => summary,
     *                                                                    only months with a count, in month order
     * @param bool                                            $stale      the counting has stopped advancing; the date
     *                                                                    itself is not passed on
     */
    public function __construct(
        public array $months,
        public int $minFlights,
        public ?ServiceDate $startedOn,
        public ?int $latestYear,
        public ?int $latestMonth,
        public bool $stale = false,
    ) {
    }
}
