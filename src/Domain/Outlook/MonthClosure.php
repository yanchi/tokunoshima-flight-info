<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

use App\Domain\Flight\ServiceDate;

/**
 * Whether a month is over for what is shown: its last day is counted (or a
 * later day is). The calendar is not used: going by it, a month would be
 * shown before its last day is counted, and the difference between two
 * visits would be the counts of that one day (specs/002 FR-006a).
 */
final class MonthClosure
{
    public static function isOver(int $year, int $month, ?ServiceDate $lastCountedDay): bool
    {
        if (null === $lastCountedDay) {
            return false;
        }
        $lastDay = ServiceDate::fromString(\sprintf('%04d-%02d-01', $year, $month))->toDateTime()->modify('last day of this month')->format('Y-m-d');

        return $lastCountedDay->toString() >= $lastDay;
    }
}
