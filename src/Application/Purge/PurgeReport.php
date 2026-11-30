<?php

declare(strict_types=1);

namespace App\Application\Purge;

/**
 * The outcome of a purge. The timetable and the operation status are in
 * separate databases, so one can be deleted while the other fails; neither
 * failure may be lost or hidden by the other's success.
 */
final readonly class PurgeReport
{
    /**
     * @param ?TimetablePurgeResult $timetable        null when the timetable purge failed
     * @param ?\Throwable           $timetableFailure TimetableSpaceNotReclaimed when the rows are
     *                                                deleted but the file still holds them
     * @param ?array<string, int>   $operationRows    deleted rows by table; null when it failed
     */
    public function __construct(
        public ?TimetablePurgeResult $timetable,
        public ?\Throwable $timetableFailure,
        public ?array $operationRows,
        public ?\Throwable $operationFailure,
    ) {
    }

    public function isComplete(): bool
    {
        return null === $this->timetableFailure && null === $this->operationFailure;
    }
}
