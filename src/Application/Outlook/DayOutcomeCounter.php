<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use App\Application\DTO\DayOutcome;
use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;

/**
 * Counts one direction of one finished day from its last stored snapshot, or
 * refuses when the day cannot be counted reliably (research.md R-2, FR-005).
 */
final readonly class DayOutcomeCounter
{
    /**
     * @return DayOutcome|SkipReason the reason when the day is not to be counted
     */
    public function count(OperationSnapshot $snapshot, ServiceDate $today, CancellationDefinition $definition): DayOutcome|SkipReason
    {
        if ($definition->isEmpty()) {
            return SkipReason::NoDefinition;
        }
        // (1) Only days that are over.
        if ($snapshot->serviceDate->compareTo($today) >= 0) {
            return SkipReason::NotOver;
        }
        // (2) A response with no flight says nothing about the day.
        if ([] === $snapshot->operations) {
            return SkipReason::NoFlights;
        }

        // (3) The last fetch must have been made after the last flight was due,
        // or the cancellation of a late flight may be missing. Flights without
        // a time are left out of this check, and none of them can prove it.
        $latestDue = null;
        foreach ($snapshot->operations as $operation) {
            if (null === $operation->scheduledTime) {
                continue;
            }
            $due = $snapshot->serviceDate->toDateTime()->modify(\sprintf('%s:00', $operation->scheduledTime));
            if (null === $latestDue || $due > $latestDue) {
                $latestDue = $due;
            }
        }
        if (null === $latestDue) {
            return SkipReason::NoScheduledTime;
        }
        if ($snapshot->fetchedAt < $latestDue) {
            return SkipReason::FetchStoppedEarly;
        }

        $cancelled = 0;
        foreach ($snapshot->operations as $operation) {
            if ($definition->isCancellation($operation->status)) {
                ++$cancelled;
            }
        }

        return new DayOutcome($snapshot->direction, \count($snapshot->operations), $cancelled);
    }
}
