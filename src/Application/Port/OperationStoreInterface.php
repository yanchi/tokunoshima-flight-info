<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\OperationAttempt;
use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;

/**
 * Today's operation status, kept apart from the timetable (FR-020). Failures
 * are thrown as they are: callers log only the class and the error code.
 */
interface OperationStoreInterface
{
    /**
     * Replaces the direction's snapshot, unless the stored one was fetched
     * later (and not later than now, so a clock set back cannot freeze it).
     *
     * @return bool whether it was replaced
     */
    public function replace(OperationSnapshot $snapshot, \DateTimeImmutable $now): bool;

    /**
     * @return ?OperationSnapshot null unless the stored one is of the given day
     */
    public function find(Direction $direction, ServiceDate $today): ?OperationSnapshot;

    public function saveAttempt(OperationAttempt $attempt): void;

    public function findAttempt(Direction $direction): ?OperationAttempt;

    /**
     * Deletes every snapshot and fetch record that is not of the given day.
     *
     * @return int number of snapshots deleted
     */
    public function prune(ServiceDate $today): int;

    /**
     * Deletes everything, today included, when the licence ends (FR-022).
     *
     * @return array<string, int> deleted rows by table
     */
    public function purgeAll(): array;
}
