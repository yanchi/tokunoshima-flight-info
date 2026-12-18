<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\AccuracyCount;
use App\Application\DTO\DailyCount;
use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\DTO\StageNote;
use App\Application\DTO\WeatherCount;
use App\Application\Purge\OutlookSpaceNotReclaimed;
use App\Domain\Flight\Direction;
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
     * @param non-empty-list<DayOutcome> $outcomes       at most one per direction
     * @param ?DayCategory               $weather        the weather category of the day, when it is known: the same
     *                                                   numbers are then added to the counts of that category too
     * @param bool                       $recordDay      keeps the numbers of the day itself too (specs/005). A failure
     *                                                   to keep them never stops the counts from being added
     * @param bool                       $recordAccuracy adds the day to the counts of how often the stage shown the
     *                                                   day before was right, for each direction that has a stage note,
     *                                                   and deletes that note (specs/004). A failure there never stops
     *                                                   the counts from being added
     *
     * @return bool whether the day was added
     */
    public function addDay(ServiceDate $day, array $outcomes, ?DayCategory $weather = null, bool $recordDay = false, bool $recordAccuracy = false): bool;

    /**
     * Keeps the stage shown for a day and direction, over the one kept before
     * for the same day and direction.
     */
    public function saveStageNote(StageNote $note): void;

    public function deleteStageNote(ServiceDate $day, Direction $direction): void;

    /**
     * Whether a stage note of a day before the given one is kept (such a day
     * is over: it is counted or never will be).
     */
    public function hasStageNotesBefore(ServiceDate $today): bool;

    /**
     * @return int the notes deleted
     */
    public function deleteStageNotesBefore(ServiceDate $today): int;

    /**
     * How many stage notes are kept (never what they say).
     */
    public function stageNoteCount(): int;

    /**
     * @return list<AccuracyCount> ordered by settings, year, month, direction and stage
     */
    public function accuracyCounts(): array;

    /**
     * Whether any accuracy count or stage note is kept.
     */
    public function hasAccuracyRecords(): bool;

    /**
     * Keeps the numbers of a day that was counted before it was recorded.
     *
     * @param non-empty-list<DayOutcome> $outcomes at most one per direction
     *
     * @return bool false, and nothing is written, when the day has a record already
     */
    public function addDailyRecord(ServiceDate $day, array $outcomes): bool;

    /**
     * @return list<DailyCount> ordered by date and direction
     */
    public function dailyCounts(): array;

    public function hasDailyRecords(): bool;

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
     * Deletes the counts by weather category, the accuracy counts and the stage
     * notes, and leaves the monthly counts and both dates. Succeeds when there is nothing.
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
