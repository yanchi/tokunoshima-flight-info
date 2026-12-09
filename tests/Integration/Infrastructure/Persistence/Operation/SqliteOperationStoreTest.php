<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Operation;

use App\Application\DTO\OperationAttempt;
use App\Application\DTO\OperationAttemptResult;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY data, in a temporary SQLite file.
 */
final class SqliteOperationStoreTest extends TestCase
{
    private const NOW = '2026-11-15T23:31:00+00:00';

    private string $directory;
    private string $path;
    private Connection $connection;
    private SqliteOperationStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/tkn-operation-'.bin2hex(random_bytes(6));
        // The directory does not exist yet: the store has to make it.
        $this->path = $this->directory.'/operation.db';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->path]);
        $this->store = new SqliteOperationStore($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        if (is_file($this->path)) {
            unlink($this->path);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testReadingBeforeAnyWriteCreatesNothing(): void
    {
        self::assertNull($this->store->find(Direction::Departure, self::today()));
        self::assertNull($this->store->findAttempt(Direction::Departure));
        self::assertSame(0, $this->store->prune(self::today()));
        self::assertFileDoesNotExist($this->path);
    }

    public function testStoresAndReadsBackASnapshot(): void
    {
        $snapshot = FictionalOperation::snapshot();

        self::assertTrue($this->store->replace($snapshot, self::now()));

        self::assertEquals($snapshot, $this->store->find(Direction::Departure, self::today()));
        self::assertNull($this->store->find(Direction::Arrival, self::today()));
    }

    public function testReplacesOneDirectionOnly(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        $this->store->replace(FictionalOperation::snapshot(Direction::Arrival), self::now());

        $this->store->replace(FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:30:30+00:00', operations: [
            FictionalOperation::flight(flightNumber: 'ZZ1003'),
        ]), self::now());

        $departure = $this->store->find(Direction::Departure, self::today());
        self::assertNotNull($departure);
        self::assertCount(1, $departure->operations);
        self::assertSame('ZZ1003', $departure->operations[0]->flightNumbers[0]->value);
        self::assertNotNull($this->store->find(Direction::Arrival, self::today()));
    }

    public function testAnOlderFetchDoesNotReplace(): void
    {
        $newer = FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:30:30+00:00');
        $this->store->replace($newer, self::now());

        self::assertFalse($this->store->replace(FictionalOperation::snapshot(), self::now()));
        self::assertEquals($newer, $this->store->find(Direction::Departure, self::today()));
    }

    public function testAStoredFetchDatedInTheFutureIsReplaced(): void
    {
        $this->store->replace(FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:50:00+00:00'), self::now());

        self::assertTrue($this->store->replace(FictionalOperation::snapshot(), self::now()));
    }

    public function testAnotherDayIsNeitherReadNorKeptByPrune(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        $tomorrow = ServiceDate::fromString('2026-11-17');

        self::assertNull($this->store->find(Direction::Departure, $tomorrow));
        self::assertSame(1, $this->store->prune($tomorrow));
        self::assertNull($this->store->find(Direction::Departure, self::today()));
    }

    public function testPruneKeepsToday(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());

        self::assertSame(0, $this->store->prune(self::today()));
        self::assertNotNull($this->store->find(Direction::Departure, self::today()));
    }

    public function testDeletedContentDoesNotStayInTheFile(): void
    {
        $marker = 'テスト用の消える目印';
        $this->store->replace(FictionalOperation::snapshot(operations: [FictionalOperation::flight(freeText: $marker)]), self::now());
        self::assertStringContainsString($marker, (string) file_get_contents($this->path));

        $this->store->prune(ServiceDate::fromString('2026-11-17'));
        $this->connection->close();

        self::assertStringNotContainsString($marker, (string) file_get_contents($this->path));
        self::assertSame([$this->path], glob($this->directory.'/*'));
    }

    public function testReplacedContentDoesNotStayInTheFile(): void
    {
        $marker = 'テスト用の消える目印';
        $this->store->replace(FictionalOperation::snapshot(operations: [FictionalOperation::flight(freeText: $marker)]), self::now());

        $this->store->replace(FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:30:30+00:00'), self::now());
        $this->connection->close();

        self::assertStringNotContainsString($marker, (string) file_get_contents($this->path));
    }

    public function testKeepsTheLatestAttemptOfEachDirection(): void
    {
        $this->store->saveAttempt(new OperationAttempt(Direction::Departure, self::now(), OperationAttemptResult::Ok, 7));
        $latest = new OperationAttempt(Direction::Departure, self::now(), OperationAttemptResult::Invalid, 0, 'record 0 has an invalid dc:date', 2);
        $this->store->saveAttempt($latest);

        self::assertEquals($latest, $this->store->findAttempt(Direction::Departure));
        self::assertNull($this->store->findAttempt(Direction::Arrival));
    }

    public function testPruneDeletesFetchRecordsOfOtherDays(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        // 00:00 JST of the 16th, and the last second of the 15th.
        $this->store->saveAttempt(new OperationAttempt(Direction::Departure, new \DateTimeImmutable('2026-11-15T15:00:00+00:00'), OperationAttemptResult::Ok, 7));
        $this->store->saveAttempt(new OperationAttempt(Direction::Arrival, new \DateTimeImmutable('2026-11-15T14:59:59+00:00'), OperationAttemptResult::Ok, 7));

        $this->store->prune(self::today());

        self::assertNotNull($this->store->findAttempt(Direction::Departure));
        self::assertNull($this->store->findAttempt(Direction::Arrival));
    }

    public function testPurgeAllDeletesEveryRowWhateverItsDay(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        $this->store->replace(FictionalOperation::snapshot(Direction::Arrival), self::now());
        $this->store->saveAttempt(new OperationAttempt(Direction::Departure, self::now(), OperationAttemptResult::Ok, 1));
        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 1]);

        self::assertSame(['operation_snapshot' => 2, 'operation_attempt' => 1, 'operation_alert' => 1], $this->store->purgeAll());

        self::assertNull($this->store->find(Direction::Departure, self::today()));
        self::assertNull($this->store->findAttempt(Direction::Departure));
        self::assertStringNotContainsString('ZZ1001', (string) file_get_contents($this->path));
    }

    public function testAlertedCountsAreKeptPerDirectionAndDay(): void
    {
        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, self::today()));

        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 2]);
        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 2, 'indefinite' => 1]);

        self::assertSame(['cancelled' => 2, 'indefinite' => 1], $this->store->findAlertedCounts(Direction::Departure, self::today()));
        self::assertSame([], $this->store->findAlertedCounts(Direction::Arrival, self::today()));
        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, ServiceDate::fromString('2026-11-17')));
    }

    public function testSavingKeepsTheLargerCountOfEachStatus(): void
    {
        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 2, 'indefinite' => 1]);
        // A run that overlapped and read older counts cannot take any back.
        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 1, 'other' => 1]);

        self::assertSame(['cancelled' => 2, 'other' => 1, 'indefinite' => 1], $this->store->findAlertedCounts(Direction::Departure, self::today()));
    }

    public function testADamagedAlertRecordCountsAsNothingTold(): void
    {
        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 1]);

        foreach (['not json', '"text"', '{"cancelled":"many","x":0,"y":-1}', '[1,2]'] as $damaged) {
            $this->connection->executeStatement('UPDATE operation_alert SET counts = ?', [$damaged]);
            self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, self::today()), $damaged);
        }
    }

    public function testADatabaseMadeBeforeTheAlertTableStillWorks(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        $this->connection->executeStatement('DROP TABLE operation_alert');

        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, self::today()));
        self::assertSame(0, $this->store->prune(self::today()));

        $this->store->saveAlertedCounts(Direction::Departure, self::today(), ['cancelled' => 1]);
        self::assertSame(['cancelled' => 1], $this->store->findAlertedCounts(Direction::Departure, self::today()));

        $this->connection->executeStatement('DROP TABLE operation_alert');
        self::assertSame(['operation_snapshot' => 1, 'operation_attempt' => 0, 'operation_alert' => 0], $this->store->purgeAll());
    }

    public function testPruneDeletesTheAlertedCountsOfOtherDays(): void
    {
        $this->store->replace(FictionalOperation::snapshot(), self::now());
        $this->store->saveAlertedCounts(Direction::Departure, ServiceDate::fromString('2026-11-15'), ['cancelled' => 1]);
        $this->store->saveAlertedCounts(Direction::Arrival, self::today(), ['cancelled' => 1]);

        $this->store->prune(self::today());

        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, ServiceDate::fromString('2026-11-15')));
        self::assertSame(['cancelled' => 1], $this->store->findAlertedCounts(Direction::Arrival, self::today()));
    }

    public function testPurgeAllWithoutAFileCreatesNothing(): void
    {
        self::assertSame(['operation_snapshot' => 0, 'operation_attempt' => 0, 'operation_alert' => 0], $this->store->purgeAll());
        self::assertFileDoesNotExist($this->path);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    private static function today(): ServiceDate
    {
        return ServiceDate::fromString('2026-11-16');
    }
}
