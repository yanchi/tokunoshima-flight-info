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

    /**
     * The last stored snapshot of each direction when it is of a day before
     * the given one. Reads only; the counting of past days (specs/002) calls
     * it before the prune deletes them.
     *
     * @return list<OperationSnapshot>
     */
    public function findClosedSnapshots(ServiceDate $today): array;

    /**
     * How many flights of each alerting status the operator was already told
     * about for the direction on the given day (FR-028). Empty for another day.
     *
     * @return array<string, int> status value => number of flights
     */
    public function findAlertedCounts(Direction $direction, ServiceDate $day): array;

    /**
     * Keeps the larger of the given and the stored count of each status for
     * the day, so that a count is never taken back.
     *
     * @param array<string, int> $counts status value => number of flights
     */
    public function saveAlertedCounts(Direction $direction, ServiceDate $day, array $counts): void;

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
