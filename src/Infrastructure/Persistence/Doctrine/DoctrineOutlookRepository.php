<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Application\DTO\AccuracyCount;
use App\Application\DTO\DailyCount;
use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\DTO\StageNote;
use App\Application\DTO\WeatherCount;
use App\Application\Port\OutlookRepositoryInterface;
use App\Application\Purge\OutlookSpaceNotReclaimed;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\WeatherCategory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * SQL on the entities' tables: an addition is one statement per row, which
 * an ORM flush would hide. Dates are plain Y-m-d strings (JST days).
 */
final readonly class DoctrineOutlookRepository implements OutlookRepositoryInterface
{
    private const COUNT_TABLE = 'outlook_monthly_count';
    private const STATE_TABLE = 'outlook_state';
    private const WEATHER_TABLE = 'outlook_weather_count';
    private const DAILY_TABLE = 'outlook_daily_count';
    private const NOTE_TABLE = 'outlook_stage_note';
    private const ACCURACY_TABLE = 'outlook_accuracy_count';

    public function __construct(private EntityManagerInterface $entityManager, private LoggerInterface $logger)
    {
    }

    public function addDay(ServiceDate $day, array $outcomes, ?DayCategory $weather = null, bool $recordDay = false, bool $recordAccuracy = false): bool
    {
        $yearMonth = substr($day->toString(), 0, 7);

        $logger = $this->logger;

        return $this->connection()->transactional(static function (Connection $connection) use ($day, $outcomes, $yearMonth, $weather, $recordDay, $recordAccuracy, $logger): bool {
            $state = $connection->fetchAssociative('SELECT last_counted_date, started_on FROM '.self::STATE_TABLE.' WHERE id = 1');
            $last = \is_array($state) && \is_string($state['last_counted_date']) ? $state['last_counted_date'] : null;
            // Never twice, and never a day that is older than the last one.
            if (null !== $last && $day->toString() <= $last) {
                return false;
            }

            foreach ($outcomes as $outcome) {
                $existing = $connection->fetchAssociative(
                    'SELECT scheduled_flights, cancelled_flights, counted_days FROM '.self::COUNT_TABLE.' WHERE year_month = ? AND direction = ?',
                    [$yearMonth, $outcome->direction->value],
                );
                if (false === $existing) {
                    $connection->insert(self::COUNT_TABLE, [
                        'year_month' => $yearMonth,
                        'direction' => $outcome->direction->value,
                        'scheduled_flights' => $outcome->scheduledFlights,
                        'cancelled_flights' => $outcome->cancelledFlights,
                        'counted_days' => 1,
                    ]);
                    continue;
                }
                $connection->update(self::COUNT_TABLE, [
                    'scheduled_flights' => self::int($existing['scheduled_flights']) + $outcome->scheduledFlights,
                    'cancelled_flights' => self::int($existing['cancelled_flights']) + $outcome->cancelledFlights,
                    'counted_days' => self::int($existing['counted_days']) + 1,
                ], ['year_month' => $yearMonth, 'direction' => $outcome->direction->value]);
            }

            if (null !== $weather) {
                foreach ($outcomes as $outcome) {
                    $existing = $connection->fetchAssociative(
                        'SELECT scheduled_flights, cancelled_flights, counted_days FROM '.self::WEATHER_TABLE.' WHERE scheme = ? AND year_month = ? AND category = ? AND direction = ?',
                        [$weather->scheme, $yearMonth, $weather->category->key(), $outcome->direction->value],
                    );
                    if (false === $existing) {
                        $connection->insert(self::WEATHER_TABLE, [
                            'scheme' => $weather->scheme,
                            'year_month' => $yearMonth,
                            'category' => $weather->category->key(),
                            'direction' => $outcome->direction->value,
                            'scheduled_flights' => $outcome->scheduledFlights,
                            'cancelled_flights' => $outcome->cancelledFlights,
                            'counted_days' => 1,
                        ]);
                        continue;
                    }
                    $connection->update(self::WEATHER_TABLE, [
                        'scheduled_flights' => self::int($existing['scheduled_flights']) + $outcome->scheduledFlights,
                        'cancelled_flights' => self::int($existing['cancelled_flights']) + $outcome->cancelledFlights,
                        'counted_days' => self::int($existing['counted_days']) + 1,
                    ], ['scheme' => $weather->scheme, 'year_month' => $yearMonth, 'category' => $weather->category->key(), 'direction' => $outcome->direction->value]);
                }
            }

            if (false === $state) {
                $connection->insert(self::STATE_TABLE, ['id' => 1, 'last_counted_date' => $day->toString(), 'started_on' => $day->toString()]);
            } else {
                $connection->update(self::STATE_TABLE, [
                    'last_counted_date' => $day->toString(),
                    'started_on' => \is_string($state['started_on']) ? $state['started_on'] : $day->toString(),
                ], ['id' => 1]);
            }

            if ($recordDay) {
                try {
                    // A savepoint of its own: what fails here is undone alone,
                    // and the counts above are still committed (specs/005 FR-007).
                    $connection->transactional(static function (Connection $connection) use ($day, $outcomes): void {
                        self::insertDay($connection, $day, $outcomes);
                    });
                } catch (\Throwable $e) {
                    // The class only: a driver message may quote values.
                    $logger->error('The numbers of the day could not be recorded ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);
                }
            }

            if ($recordAccuracy) {
                try {
                    // Another savepoint, apart from the one above: a failure of
                    // one never undoes the other, nor the counts (specs/004 FR-006).
                    $connection->transactional(static function (Connection $connection) use ($day, $outcomes, $yearMonth): void {
                        self::addAccuracy($connection, $day, $outcomes, $yearMonth);
                    });
                } catch (\Throwable $e) {
                    $logger->error('The accuracy of the day could not be recorded ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);
                }
            }

            return true;
        });
    }

    public function addDailyRecord(ServiceDate $day, array $outcomes): bool
    {
        return $this->connection()->transactional(static function (Connection $connection) use ($day, $outcomes): bool {
            if (false !== $connection->fetchOne('SELECT 1 FROM '.self::DAILY_TABLE.' WHERE service_date = ?', [$day->toString()])) {
                return false;
            }
            self::insertDay($connection, $day, $outcomes);

            return true;
        });
    }

    public function saveStageNote(StageNote $note): void
    {
        $this->connection()->transactional(static function (Connection $connection) use ($note): void {
            $connection->delete(self::NOTE_TABLE, ['service_date' => $note->day->toString(), 'direction' => $note->direction->value]);
            $connection->insert(self::NOTE_TABLE, [
                'service_date' => $note->day->toString(),
                'direction' => $note->direction->value,
                'stage' => $note->stage->value,
                'scheme' => $note->scheme,
                'scale' => $note->scale,
            ]);
        });
    }

    public function deleteStageNote(ServiceDate $day, Direction $direction): void
    {
        $this->connection()->delete(self::NOTE_TABLE, ['service_date' => $day->toString(), 'direction' => $direction->value]);
    }

    public function hasStageNotesBefore(ServiceDate $today): bool
    {
        return false !== $this->connection()->fetchOne('SELECT 1 FROM '.self::NOTE_TABLE.' WHERE service_date < ? LIMIT 1', [$today->toString()]);
    }

    public function deleteStageNotesBefore(ServiceDate $today): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM '.self::NOTE_TABLE.' WHERE service_date < ?', [$today->toString()]);
    }

    public function stageNoteCount(): int
    {
        return self::int($this->connection()->fetchOne('SELECT COUNT(*) FROM '.self::NOTE_TABLE));
    }

    public function accuracyCounts(): array
    {
        $counts = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT scheme, scale, year_month, direction, stage, scheduled_flights, cancelled_flights, counted_days FROM '.self::ACCURACY_TABLE.' ORDER BY scheme, scale, year_month, direction, stage') as $row) {
            $stage = OutlookStage::tryFrom(self::string($row['stage']));
            if (null === $stage) {
                continue;
            }
            $yearMonth = self::string($row['year_month']);
            $counts[] = new AccuracyCount(self::string($row['scheme']), self::string($row['scale']), (int) substr($yearMonth, 0, 4), (int) substr($yearMonth, 5, 2), Direction::from(self::string($row['direction'])), $stage, self::int($row['scheduled_flights']), self::int($row['cancelled_flights']), self::int($row['counted_days']));
        }

        return $counts;
    }

    public function hasAccuracyRecords(): bool
    {
        $connection = $this->connection();

        return false !== $connection->fetchOne('SELECT 1 FROM '.self::ACCURACY_TABLE.' LIMIT 1')
            || false !== $connection->fetchOne('SELECT 1 FROM '.self::NOTE_TABLE.' LIMIT 1');
    }

    public function dailyCounts(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT service_date, direction, scheduled_flights, cancelled_flights FROM '.self::DAILY_TABLE.' ORDER BY service_date, direction');

        return array_map(static fn (array $row): DailyCount => new DailyCount(
            ServiceDate::fromString(self::string($row['service_date'])),
            Direction::from(self::string($row['direction'])),
            self::int($row['scheduled_flights']),
            self::int($row['cancelled_flights']),
        ), $rows);
    }

    public function hasDailyRecords(): bool
    {
        return false !== $this->connection()->fetchOne('SELECT 1 FROM '.self::DAILY_TABLE.' LIMIT 1');
    }

    public function progress(): OutlookProgress
    {
        $row = $this->connection()->fetchAssociative('SELECT last_counted_date, started_on FROM '.self::STATE_TABLE.' WHERE id = 1');
        if (false === $row) {
            return new OutlookProgress(null, null);
        }

        return new OutlookProgress(
            \is_string($row['last_counted_date']) ? ServiceDate::fromString($row['last_counted_date']) : null,
            \is_string($row['started_on']) ? ServiceDate::fromString($row['started_on']) : null,
        );
    }

    public function weatherCounts(string $scheme): array
    {
        $counts = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT year_month, category, direction, scheduled_flights, cancelled_flights, counted_days FROM '.self::WEATHER_TABLE.' WHERE scheme = ? ORDER BY year_month, category, direction', [$scheme]) as $row) {
            $category = WeatherCategory::fromKey(self::string($row['category']));
            if (null === $category) {
                continue;
            }
            $counts[] = new WeatherCount((int) substr(self::string($row['year_month']), 0, 4), (int) substr(self::string($row['year_month']), 5, 2), $category, Direction::from(self::string($row['direction'])), self::int($row['scheduled_flights']), self::int($row['cancelled_flights']), self::int($row['counted_days']));
        }

        return $counts;
    }

    public function monthlyCounts(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT year_month, direction, scheduled_flights, cancelled_flights, counted_days FROM '.self::COUNT_TABLE.' ORDER BY year_month, direction');

        return array_map(static fn (array $row): MonthlyCount => new MonthlyCount(
            (int) substr(self::string($row['year_month']), 0, 4),
            (int) substr(self::string($row['year_month']), 5, 2),
            Direction::from(self::string($row['direction'])),
            self::int($row['scheduled_flights']),
            self::int($row['cancelled_flights']),
            self::int($row['counted_days']),
        ), $rows);
    }

    public function purgeWeather(): array
    {
        $connection = $this->connection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The purge must not run inside a transaction.');
        }
        // One transaction: no half of the three tables is left behind.
        $deleted = $connection->transactional(static function (Connection $connection): array {
            $deleted = [];
            foreach ([self::WEATHER_TABLE, self::ACCURACY_TABLE, self::NOTE_TABLE] as $table) {
                $deleted[$table] = (int) $connection->executeStatement('DELETE FROM '.$table);
            }

            return $deleted;
        });

        $this->reclaim($connection, $deleted);

        return $deleted;
    }

    public function purgeAll(): array
    {
        $connection = $this->connection();
        // Inside an outer transaction the deletion would not be committed
        // here, and VACUUM would fail after reporting the rows deleted.
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The purge must not run inside a transaction.');
        }

        $deleted = $connection->transactional(static function (Connection $connection): array {
            $deleted = [];
            foreach ([self::COUNT_TABLE, self::WEATHER_TABLE, self::DAILY_TABLE, self::ACCURACY_TABLE, self::NOTE_TABLE, self::STATE_TABLE] as $table) {
                $deleted[$table] = (int) $connection->executeStatement('DELETE FROM '.$table);
            }

            return $deleted;
        });

        $this->reclaim($connection, $deleted);

        return $deleted;
    }

    /**
     * Adds the day to the accuracy counts of the stage shown for it, one
     * direction at a time, and deletes the note it used. A direction with no
     * note adds nothing (specs/004 FR-003).
     *
     * @param non-empty-list<DayOutcome> $outcomes
     */
    private static function addAccuracy(Connection $connection, ServiceDate $day, array $outcomes, string $yearMonth): void
    {
        foreach ($outcomes as $outcome) {
            $note = $connection->fetchAssociative('SELECT stage, scheme, scale FROM '.self::NOTE_TABLE.' WHERE service_date = ? AND direction = ?', [$day->toString(), $outcome->direction->value]);
            if (false === $note) {
                continue;
            }
            $key = ['scheme' => self::string($note['scheme']), 'scale' => self::string($note['scale']), 'year_month' => $yearMonth, 'direction' => $outcome->direction->value, 'stage' => self::string($note['stage'])];
            $existing = $connection->fetchAssociative(
                'SELECT scheduled_flights, cancelled_flights, counted_days FROM '.self::ACCURACY_TABLE.' WHERE scheme = ? AND scale = ? AND year_month = ? AND direction = ? AND stage = ?',
                array_values($key),
            );
            if (false === $existing) {
                $connection->insert(self::ACCURACY_TABLE, $key + ['scheduled_flights' => $outcome->scheduledFlights, 'cancelled_flights' => $outcome->cancelledFlights, 'counted_days' => 1]);
            } else {
                $connection->update(self::ACCURACY_TABLE, [
                    'scheduled_flights' => self::int($existing['scheduled_flights']) + $outcome->scheduledFlights,
                    'cancelled_flights' => self::int($existing['cancelled_flights']) + $outcome->cancelledFlights,
                    'counted_days' => self::int($existing['counted_days']) + 1,
                ], $key);
            }
            $connection->delete(self::NOTE_TABLE, ['service_date' => $day->toString(), 'direction' => $outcome->direction->value]);
        }
    }

    /**
     * @param non-empty-list<DayOutcome> $outcomes
     */
    private static function insertDay(Connection $connection, ServiceDate $day, array $outcomes): void
    {
        foreach ($outcomes as $outcome) {
            $connection->insert(self::DAILY_TABLE, [
                'service_date' => $day->toString(),
                'direction' => $outcome->direction->value,
                'scheduled_flights' => $outcome->scheduledFlights,
                'cancelled_flights' => $outcome->cancelledFlights,
            ]);
        }
    }

    /**
     * DELETE leaves the bytes of the rows in the file's free pages. The rows
     * are gone either way, so a failure here is reported as such and the purge
     * is run again (specs/002 FR-009). Only SQLite is rewritten (the project's
     * database, CLAUDE.md §3); another database is left as it is, and a move
     * to one needs its own way to reclaim the space.
     *
     * @param array<string, int> $deleted
     */
    private function reclaim(Connection $connection, array $deleted): void
    {
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }
        try {
            $this->rewriteSqliteFile($connection);
        } catch (\Throwable $e) {
            throw new OutlookSpaceNotReclaimed($deleted, $e);
        }
    }

    /**
     * The same rewrite as DoctrineTimetableDataPurger: VACUUM, and in WAL mode
     * a checkpoint that moves the pages back and empties the -wal file.
     */
    private function rewriteSqliteFile(Connection $connection): void
    {
        $connection->executeStatement('VACUUM');
        $journalMode = $connection->fetchOne('PRAGMA journal_mode');
        if (!\is_string($journalMode)) {
            throw new \RuntimeException('The journal mode could not be read.');
        }
        if ('wal' !== strtolower($journalMode)) {
            return;
        }
        $checkpoint = $connection->fetchNumeric('PRAGMA wal_checkpoint(TRUNCATE)');
        if (false === $checkpoint || !\in_array($checkpoint[0] ?? null, [0, '0'], true)) {
            throw new \RuntimeException('The WAL checkpoint did not complete.');
        }
    }

    /**
     * The driver returns numbers as int or numeric string, by platform.
     */
    private static function int(mixed $value): int
    {
        if (\is_int($value) || (\is_string($value) && is_numeric($value))) {
            return (int) $value;
        }

        throw new \UnexpectedValueException('A stored count is not a number.');
    }

    private static function string(mixed $value): string
    {
        if (\is_string($value)) {
            return $value;
        }

        throw new \UnexpectedValueException('A stored value is not a string.');
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
