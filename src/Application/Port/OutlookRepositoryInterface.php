<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\DTO\WeatherCount;
use App\Application\Purge\OutlookSpaceNotReclaimed;
use App\Domain\Flight\ServiceDate;

/**
 * The cancellation counts (specs/002-cancellation-outlook). Failures are
 * thrown as they are: callers log only the class and the error code.
 */
interface OutlookRepositoryInterface
{
    /**
     * Adds one finished day to the counts of its month, and records it as the
     * last counted day, in one transaction. A day that is not later than the
     * last counted day is not added (never counted twice).
     *
     * @param non-empty-list<DayOutcome> $outcomes at most one per direction
     * @param ?DayCategory               $weather  the weather category of the day, when it is known: the same
     *                                             numbers are then added to the counts of that category too
     *
     * @return bool whether the day was added
     */
    public function addDay(ServiceDate $day, array $outcomes, ?DayCategory $weather = null): bool;

    public function progress(): OutlookProgress;

    /**
     * @param string $scheme fingerprint of the thresholds: only the counts made with them
     *
     * @return list<WeatherCount>
     */
    public function weatherCounts(string $scheme): array;

    /**
     * @return list<MonthlyCount> ordered by year, month and direction
     */
    public function monthlyCounts(): array;

    /**
     * Deletes the counts by weather category only, and leaves the monthly counts
     * and both dates. Succeeds when there is nothing.
     *
     * @return array<string, int> deleted rows by table
     *
     * @throws OutlookSpaceNotReclaimed
     */
    public function purgeWeather(): array;

    /**
     * Deletes every count and both dates. Succeeds when there is nothing.
     *
     * @return array<string, int> deleted rows by table
     *
     * @throws OutlookSpaceNotReclaimed when the rows are deleted but the database file could not be rewritten without them
     */
    public function purgeAll(): array;
}
