<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\Port\OperationStoreInterface;
use App\Application\UseCase\PruneFlightOperations;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY data.
 */
final class PruneFlightOperationsTest extends TestCase
{
    public function testDeletesOnceTheDateChangesInJst(): void
    {
        $store = new SqliteOperationStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $clock = new MockClock('2026-11-16T14:59:59+00:00');
        $store->replace(FictionalOperation::snapshot(), $clock->now());
        $prune = new PruneFlightOperations($store, new PassThroughOperationLock(), $clock, new RecordingLogger());
        $storedDay = ServiceDate::fromString('2026-11-16');

        self::assertTrue($prune->execute());
        self::assertNotNull($store->find(Direction::Departure, $storedDay));

        $clock->sleep(1);

        self::assertTrue($prune->execute());
        self::assertNull($store->find(Direction::Departure, $storedDay));
    }

    public function testAFailureIsReportedWithoutTheExceptionMessage(): void
    {
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('prune')->willThrowException(new \RuntimeException('ZZ1001 テスト用の自由記述', 8));
        $logger = new RecordingLogger();

        $result = new PruneFlightOperations($store, new PassThroughOperationLock(), new MockClock(), $logger)->execute();

        self::assertFalse($result);
        self::assertSame(['exception' => \RuntimeException::class, 'code' => 8], $logger->records[0]['context']);
        self::assertStringNotContainsString('ZZ1001', var_export($logger->records, true));
    }
}
