<?php

declare(strict_types=1);

namespace App\Application\Operation;

use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\OperationStatus;

/**
 * Which statuses of the data source make the operator be mailed (FR-028,
 * 2026-12-09 operator decision, option A): a cancellation, a flight moved to
 * the next day, an undecided time, a change of the arrival place, and any
 * value this site cannot show (so that the first real cancellation is seen
 * even if it arrives in a form the status table does not know, U-1).
 *
 * Delays and the like are not in the list. A delay that arrives only as free
 * text is not detected either.
 */
final readonly class OperationAlertPolicy
{
    /** @var list<OperationStatus> */
    public const STATUSES = [
        OperationStatus::Cancelled,
        OperationStatus::PostponedTomorrow,
        OperationStatus::Indefinite,
        OperationStatus::Diverted,
        OperationStatus::DestinationChanged,
        OperationStatus::Unrecognised,
        OperationStatus::Other,
    ];

    /**
     * How many flights of the snapshot have each alerting status.
     *
     * @return array<string, int> status value => number of flights, only for the statuses present
     */
    public function count(OperationSnapshot $snapshot): array
    {
        $counts = [];
        foreach ($snapshot->operations as $operation) {
            if (null !== $operation->status && \in_array($operation->status, self::STATUSES, true)) {
                $counts[$operation->status->value] = ($counts[$operation->status->value] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
