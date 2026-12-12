<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Operation;

use App\Application\DTO\FlightOperation;
use App\Application\DTO\OperationAttempt;
use App\Application\DTO\OperationAttemptResult;
use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\AirportCode;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use Doctrine\DBAL\Connection;

/**
 * A SQLite file of its own with at most one snapshot and one fetch record per
 * direction. The tables are made on demand: the data lives one day, so there
 * is no schema to migrate.
 *
 * secure_delete overwrites deleted content, so a past day does not stay in
 * the file (FR-020).
 */
final readonly class SqliteOperationStore implements OperationStoreInterface
{
    // Fixed width and always UTC, so that strings sort in time order.
    private const INSTANT_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(private Connection $connection)
    {
    }

    public function replace(OperationSnapshot $snapshot, \DateTimeImmutable $now): bool
    {
        $this->prepare();

        return $this->connection->transactional(function () use ($snapshot, $now): bool {
            $direction = $snapshot->direction->value;
            $fetchedAt = self::formatUtc($snapshot->fetchedAt);
            $stored = $this->connection->fetchOne('SELECT fetched_at FROM operation_snapshot WHERE direction = ?', [$direction]);
            if (\is_string($stored) && $stored > $fetchedAt && $stored <= self::formatUtc($now)) {
                return false;
            }

            $this->connection->executeStatement('DELETE FROM operation_snapshot WHERE direction = ?', [$direction]);
            $this->connection->insert('operation_snapshot', [
                'direction' => $direction,
                'service_date' => $snapshot->serviceDate->toString(),
                'fetched_at' => $fetchedAt,
                'operations' => json_encode(array_map(self::toArray(...), $snapshot->operations), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ]);

            return true;
        });
    }

    public function find(Direction $direction, ServiceDate $today): ?OperationSnapshot
    {
        if (!$this->hasTable('operation_snapshot')) {
            return null;
        }

        /** @var array{fetched_at: string, operations: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT fetched_at, operations FROM operation_snapshot WHERE direction = ? AND service_date = ?',
            [$direction->value, $today->toString()],
        );
        if (false === $row) {
            return null;
        }

        return $this->hydrate($direction, $today, $row);
    }

    public function findClosedSnapshots(ServiceDate $today): array
    {
        if (!$this->hasTable('operation_snapshot')) {
            return [];
        }

        $snapshots = [];
        foreach (Direction::cases() as $direction) {
            /** @var array{service_date: string, fetched_at: string, operations: string}|false $row */
            $row = $this->connection->fetchAssociative(
                'SELECT service_date, fetched_at, operations FROM operation_snapshot WHERE direction = ? AND service_date < ?',
                [$direction->value, $today->toString()],
            );
            if (false !== $row) {
                $snapshots[] = $this->hydrate($direction, ServiceDate::fromString($row['service_date']), $row);
            }
        }

        return $snapshots;
    }

    /**
     * @param array{fetched_at: string, operations: string} $row
     */
    private function hydrate(Direction $direction, ServiceDate $day, array $row): OperationSnapshot
    {
        /** @var list<array{flightNumbers: non-empty-list<string>, origin: ?string, destination: ?string, status: ?string, scheduledTime: ?string, estimatedTime: ?string, summaryJa: ?string, textJa: ?string, generatedAt: string, validUntil: string}> $operations */
        $operations = json_decode($row['operations'], true, 512, \JSON_THROW_ON_ERROR);

        return new OperationSnapshot(
            $day,
            $direction,
            new \DateTimeImmutable($row['fetched_at']),
            array_map(static fn (array $data): FlightOperation => new FlightOperation(
                $direction,
                array_map(FlightNumber::fromString(...), $data['flightNumbers']),
                null === $data['origin'] ? null : AirportCode::fromString($data['origin']),
                null === $data['destination'] ? null : AirportCode::fromString($data['destination']),
                null === $data['status'] ? null : OperationStatus::from($data['status']),
                $data['scheduledTime'],
                $data['estimatedTime'],
                $data['summaryJa'],
                $data['textJa'],
                new \DateTimeImmutable($data['generatedAt']),
                new \DateTimeImmutable($data['validUntil']),
            ), $operations),
        );
    }

    public function saveAttempt(OperationAttempt $attempt): void
    {
        $this->prepare();
        $this->connection->executeStatement(
            'REPLACE INTO operation_attempt (direction, finished_at, result, flight_count, reason, omitted_free_text) VALUES (?, ?, ?, ?, ?, ?)',
            [
                $attempt->direction->value,
                self::formatUtc($attempt->finishedAt),
                $attempt->result->value,
                $attempt->count,
                $attempt->reason,
                $attempt->omittedFreeText,
            ],
        );
    }

    public function findAlertedCounts(Direction $direction, ServiceDate $day): array
    {
        if (!$this->hasTable('operation_alert')) {
            return [];
        }

        $counts = $this->connection->fetchOne('SELECT counts FROM operation_alert WHERE direction = ? AND service_date = ?', [$direction->value, $day->toString()]);
        if (!\is_string($counts)) {
            return [];
        }

        try {
            $decoded = json_decode($counts, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        // A damaged value counts as "nothing told yet": the operator may be
        // mailed again, which is safer than not at all.
        if (!\is_array($decoded)) {
            return [];
        }
        $valid = [];
        foreach ($decoded as $status => $number) {
            if (\is_string($status) && \is_int($number) && $number > 0) {
                $valid[$status] = $number;
            }
        }

        return $valid;
    }

    public function saveAlertedCounts(Direction $direction, ServiceDate $day, array $counts): void
    {
        $this->prepare();

        // Read again and keep the larger count of each status, so that two
        // runs that overlap (one started by hand) cannot take a count back.
        $this->connection->transactional(function () use ($direction, $day, $counts): void {
            $merged = $counts;
            foreach ($this->findAlertedCounts($direction, $day) as $status => $number) {
                $merged[$status] = max($number, $merged[$status] ?? 0);
            }
            $this->connection->executeStatement(
                'REPLACE INTO operation_alert (direction, service_date, counts) VALUES (?, ?, ?)',
                [$direction->value, $day->toString(), json_encode($merged, \JSON_THROW_ON_ERROR)],
            );
        });
    }

    public function findAttempt(Direction $direction): ?OperationAttempt
    {
        if (!$this->hasTable('operation_attempt')) {
            return null;
        }

        /** @var array{finished_at: string, result: string, flight_count: int|string, reason: ?string, omitted_free_text: int|string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT * FROM operation_attempt WHERE direction = ?', [$direction->value]);
        if (false === $row) {
            return null;
        }

        return new OperationAttempt(
            $direction,
            new \DateTimeImmutable($row['finished_at']),
            OperationAttemptResult::from($row['result']),
            (int) $row['flight_count'],
            $row['reason'],
            (int) $row['omitted_free_text'],
        );
    }

    public function prune(ServiceDate $today): int
    {
        if (!$this->hasTable('operation_snapshot')) {
            return 0;
        }
        $this->prepare();

        // The fetch records hold no flight, but their counts come from the
        // source's data, so they are kept for the day only as well (FR-020).
        $this->connection->executeStatement('DELETE FROM operation_attempt WHERE finished_at < ? OR finished_at >= ?', [
            self::formatUtc($today->toDateTime()),
            self::formatUtc($today->addDays(1)->toDateTime()),
        ]);

        // Counts only, but they too belong to one day.
        $this->connection->executeStatement('DELETE FROM operation_alert WHERE service_date <> ?', [$today->toString()]);

        return (int) $this->connection->executeStatement('DELETE FROM operation_snapshot WHERE service_date <> ?', [$today->toString()]);
    }

    public function purgeAll(): array
    {
        $deleted = ['operation_snapshot' => 0, 'operation_attempt' => 0, 'operation_alert' => 0];
        // The tables are made together, so one stands for all.
        if (!$this->hasTable('operation_snapshot')) {
            return $deleted;
        }
        $this->prepare();

        // All or nothing, so that "not deleted" in the report is true.
        return $this->connection->transactional(function () use ($deleted): array {
            foreach (array_keys($deleted) as $table) {
                $deleted[$table] = (int) $this->connection->executeStatement('DELETE FROM '.$table);
            }

            return $deleted;
        });
    }

    /**
     * Before every write: the directory, the pragma (which lasts only as long
     * as the connection) and the tables.
     */
    private function prepare(): void
    {
        $path = $this->path();
        if (null !== $path) {
            $directory = \dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0o770, true) && !is_dir($directory)) {
                throw new \RuntimeException('The operation database directory could not be created.');
            }
        }

        $this->connection->executeStatement('PRAGMA secure_delete = ON');
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS operation_snapshot (direction TEXT PRIMARY KEY NOT NULL, service_date TEXT NOT NULL, fetched_at TEXT NOT NULL, operations TEXT NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS operation_attempt (direction TEXT PRIMARY KEY NOT NULL, finished_at TEXT NOT NULL, result TEXT NOT NULL, flight_count INTEGER NOT NULL, reason TEXT, omitted_free_text INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS operation_alert (direction TEXT PRIMARY KEY NOT NULL, service_date TEXT NOT NULL, counts TEXT NOT NULL)');
    }

    /**
     * Reading creates neither the file nor a table.
     */
    private function hasTable(string $table): bool
    {
        $path = $this->path();
        if (null !== $path && !is_file($path)) {
            return false;
        }

        return false !== $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
    }

    private function path(): ?string
    {
        $path = $this->connection->getParams()['path'] ?? null;

        return \is_string($path) && '' !== $path && ':memory:' !== $path ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(FlightOperation $operation): array
    {
        return [
            'flightNumbers' => array_map(static fn (FlightNumber $number): string => $number->value, $operation->flightNumbers),
            'origin' => $operation->origin?->value,
            'destination' => $operation->destination?->value,
            'status' => $operation->status?->value,
            'scheduledTime' => $operation->scheduledTime,
            'estimatedTime' => $operation->estimatedTime,
            'summaryJa' => $operation->summaryJa,
            'textJa' => $operation->textJa,
            'generatedAt' => self::formatUtc($operation->generatedAt),
            'validUntil' => self::formatUtc($operation->validUntil),
        ];
    }

    private static function formatUtc(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format(self::INSTANT_FORMAT);
    }
}
