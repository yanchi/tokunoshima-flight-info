<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\Outlook\CountClosedDays;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\WeatherSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Application\UseCase\PruneFlightOperations;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\NoCounting;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubWeatherProvider;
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
        $prune = new PruneFlightOperations($store, new PassThroughOperationLock(), $clock, $logger = new RecordingLogger(), NoCounting::for($store, $clock, $logger));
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

        $clock = new MockClock();
        $result = new PruneFlightOperations($store, new PassThroughOperationLock(), $clock, $logger, NoCounting::for($store, $clock, $logger))->execute();

        self::assertFalse($result);
        self::assertSame(['exception' => \RuntimeException::class, 'code' => 8], $logger->records[0]['context']);
        self::assertStringNotContainsString('ZZ1001', var_export($logger->records, true));
    }

    public function testCountsUnderTheLockBeforeDeletingAndDeletesEvenWhenCountingFails(): void
    {
        $lock = new PassThroughOperationLock();
        $order = [];
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturnCallback(function () use ($lock, &$order): array {
            $order[] = $lock->held ? 'count under lock' : 'count WITHOUT lock';
            throw new \RuntimeException('ZZ1001 テスト用の失敗', 3);
        });
        $store->method('prune')->willReturnCallback(function () use ($lock, &$order): int {
            $order[] = $lock->held ? 'prune under lock' : 'prune WITHOUT lock';

            return 1;
        });
        $clock = new MockClock('2026-11-15T15:00:02+00:00');
        $logger = new RecordingLogger();
        $counting = new CountClosedDays(new OutlookSwitch('1'), new CancellationDefinition('cancelled'), $store, new InMemoryOutlookRepository(), new DayOutcomeCounter(), $clock, $logger);

        $result = new PruneFlightOperations($store, $lock, $clock, $logger, $counting)->execute();

        self::assertTrue($result, 'A failure to count must not fail the prune.');
        self::assertSame(['count under lock', 'prune under lock'], $order);
        self::assertTrue($logger->has('error', 'could not be counted'));
        self::assertStringNotContainsString('ZZ1001', var_export($logger->records, true));
    }

    public function testTheWeatherIsAskedBeforeTheLockAndNeverUnderIt(): void
    {
        $lock = new PassThroughOperationLock();
        $provider = new StubWeatherProvider();
        $provider->lock = $lock;
        $provider->give('2026-11-15', 60.0, 2000.0);
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn([
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
        ]);
        $store->method('prune')->willReturn(1);
        $clock = new MockClock('2026-11-15T15:00:02+00:00');
        $logger = new RecordingLogger();
        $repository = new InMemoryOutlookRepository();
        $counting = new CountClosedDays(
            new OutlookSwitch('1'),
            new CancellationDefinition('cancelled'),
            $store,
            $repository,
            new DayOutcomeCounter(),
            $clock,
            $logger,
            new DayWeatherCategorizer(new WeatherSwitch('1'), new WeatherCategoryScheme('40', '55', '5000'), $provider, $logger),
        );

        new PruneFlightOperations($store, $lock, $clock, $logger, $counting)->execute();

        self::assertSame(1, $provider->calls, 'The weather is asked once.');
        self::assertSame(0, $provider->callsUnderLock, 'A request to another service never runs under the operation lock.');
        self::assertCount(1, $repository->weather, 'The day is counted under its weather category.');
    }

    public function testNothingIsAskedWhenThereIsNoFinishedDay(): void
    {
        $provider = new StubWeatherProvider();
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn([]);
        $clock = new MockClock('2026-11-15T15:00:02+00:00');
        $logger = new RecordingLogger();
        $counting = new CountClosedDays(
            new OutlookSwitch('1'),
            new CancellationDefinition('cancelled'),
            $store,
            new InMemoryOutlookRepository(),
            new DayOutcomeCounter(),
            $clock,
            $logger,
            new DayWeatherCategorizer(new WeatherSwitch('1'), new WeatherCategoryScheme('40', '55', '5000'), $provider, $logger),
        );

        // The sync prunes every two minutes: it must not call the source each time.
        new PruneFlightOperations($store, new PassThroughOperationLock(), $clock, $logger, $counting)->execute();

        self::assertSame(0, $provider->calls);
    }
}
