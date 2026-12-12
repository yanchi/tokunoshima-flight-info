<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Operation;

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
final class SqliteOperationStoreClosedTest extends TestCase
{
    private string $directory;
    private Connection $connection;
    private SqliteOperationStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/tkn-closed-'.bin2hex(random_bytes(6));
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->directory.'/operation.db']);
        $this->store = new SqliteOperationStore($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        @unlink($this->directory.'/operation.db');
        @rmdir($this->directory);
    }

    public function testReadingBeforeAnyWriteCreatesNothing(): void
    {
        self::assertSame([], $this->store->findClosedSnapshots(ServiceDate::fromString('2026-11-16')));
        self::assertFileDoesNotExist($this->directory.'/operation.db');
    }

    public function testReturnsOnlySnapshotsOfDaysBeforeToday(): void
    {
        $this->store->replace(FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00'), new \DateTimeImmutable('2026-11-15T14:31:00+00:00'));
        $this->store->replace(FictionalOperation::snapshot(Direction::Arrival, '2026-11-16T01:00:00+00:00'), new \DateTimeImmutable('2026-11-16T01:01:00+00:00'));

        $closed = $this->store->findClosedSnapshots(ServiceDate::fromString('2026-11-16'));

        self::assertCount(1, $closed);
        self::assertSame(Direction::Departure, $closed[0]->direction);
        self::assertSame('2026-11-15', $closed[0]->serviceDate->toString());
        self::assertCount(1, $closed[0]->operations);
    }

    public function testReadsWithoutWritingAnything(): void
    {
        $this->store->replace(FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00'), new \DateTimeImmutable('2026-11-15T14:31:00+00:00'));
        $before = $this->connection->fetchAllAssociative('SELECT * FROM operation_snapshot');

        $this->store->findClosedSnapshots(ServiceDate::fromString('2026-11-16'));
        $this->store->findClosedSnapshots(ServiceDate::fromString('2026-11-16'));

        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM operation_snapshot'));
    }
}
