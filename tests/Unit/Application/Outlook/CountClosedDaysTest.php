<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\Outlook\CountClosedDays;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY data. "Now" is 00:00:02 JST on 2026-11-16, the snapshots are of
 * 2026-11-15.
 */
final class CountClosedDaysTest extends TestCase
{
    private InMemoryOutlookRepository $repository;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
        $this->logger = new RecordingLogger();
    }

    public function testDoesNothingWhileDisabled(): void
    {
        $store = $this->createMock(OperationStoreInterface::class);
        $store->expects(self::never())->method('findClosedSnapshots');

        self::assertTrue($this->use('', 'cancelled', $store)->execute());
        self::assertSame([], $this->repository->counts);
    }

    public function testDoesNothingWithoutADefinition(): void
    {
        $store = $this->createMock(OperationStoreInterface::class);
        $store->expects(self::never())->method('findClosedSnapshots');

        self::assertTrue($this->use('1', '', $store)->execute());
    }

    public function testAddsTheFinishedDayOfEachDirection(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
            FictionalOperation::snapshot(Direction::Arrival, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(Direction::Arrival, status: OperationStatus::OnTime, scheduledTime: '10:00')]),
        );

        self::assertTrue($this->use('1', 'cancelled', $store)->execute());

        self::assertSame(['2026-11-15'], $this->repository->added);
        self::assertCount(2, $this->repository->counts);
        self::assertSame(1, $this->repository->counts[0]->cancelledFlights);
        self::assertSame(0, $this->repository->counts[1]->cancelledFlights);
    }

    public function testTheSameDayIsNotAddedTwice(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(scheduledTime: '09:00')]),
        );
        $count = $this->use('1', 'cancelled', $store);

        $count->execute();
        $count->execute();

        self::assertSame(['2026-11-15'], $this->repository->added);
        self::assertCount(1, $this->repository->counts);
    }

    public function testAFailureIsLoggedWithoutItsMessageAndReturnsFalse(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(scheduledTime: '09:00')]),
        );
        $this->repository->fail = true;

        self::assertFalse($this->use('1', 'cancelled', $store)->execute());

        self::assertTrue($this->logger->has('error', 'could not be counted'));
        self::assertStringNotContainsString('ZZ1001', json_encode($this->logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        self::assertSame(\RuntimeException::class, $this->logger->records[0]['context']['exception']);
        self::assertSame(5, $this->logger->records[0]['context']['code']);
    }

    public function testLogsNoFlightContent(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
        );

        $this->use('1', 'cancelled', $store)->execute();

        $log = json_encode($this->logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('ZZ1001', $log);
        self::assertStringNotContainsString('cancelled', $log);
    }

    public function testTheYearEndDayIsAddedToDecemberOfThatYear(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-12-31T14:30:00+00:00', [FictionalOperation::flight(scheduledTime: '09:00')]),
        );

        // 00:00:02 JST on 2027-01-01.
        $this->use('1', 'cancelled', $store, '2026-12-31T15:00:02+00:00')->execute();

        self::assertSame(['2026-12-31'], $this->repository->added);
        self::assertSame([2026, 12], [$this->repository->counts[0]->year, $this->repository->counts[0]->month]);
    }

    public function testTwoDirectionsOfDifferentDaysAreAddedInDateOrder(): void
    {
        $store = $this->storeWith(
            // Departure of the 14th, arrival of the 15th: listed in the wrong order on purpose.
            FictionalOperation::snapshot(Direction::Arrival, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(Direction::Arrival, scheduledTime: '10:00')]),
            FictionalOperation::snapshot(Direction::Departure, '2026-11-14T14:30:00+00:00', [FictionalOperation::flight(scheduledTime: '09:00')]),
        );

        $this->use('1', 'cancelled', $store)->execute();

        self::assertSame(['2026-11-14', '2026-11-15'], $this->repository->added);
        self::assertCount(2, $this->repository->counts);
    }

    public function testADirectionThatArrivesLateForAnAlreadyCountedDayIsNotCounted(): void
    {
        $this->repository->last = ServiceDate::fromString('2026-11-15');
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Arrival, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(Direction::Arrival, scheduledTime: '10:00')]),
        );

        $this->use('1', 'cancelled', $store)->execute();

        self::assertSame([], $this->repository->counts);
    }

    public function testLogsOnlyTheKindsOfReasonsAndTheirCounts(): void
    {
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T10:00:00+00:00', [FictionalOperation::flight(scheduledTime: '21:00', freeText: 'ZZ9999 自由記述')]),
            FictionalOperation::snapshot(Direction::Arrival, '2026-11-15T14:30:00+00:00', []),
        );

        $this->use('1', 'cancelled', $store)->execute();

        $log = json_encode($this->logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('fetch_stopped_early', $log);
        self::assertStringContainsString('no_flights', $log);
        self::assertStringNotContainsString('ZZ', $log);
    }

    private function use(string $enabled, string $definition, OperationStoreInterface $store, string $now = '2026-11-15T15:00:02+00:00'): CountClosedDays
    {
        return new CountClosedDays(
            new OutlookSwitch($enabled),
            new CancellationDefinition($definition),
            $store,
            $this->repository,
            new DayOutcomeCounter(),
            new MockClock($now),
            $this->logger,
        );
    }

    private function storeWith(\App\Application\DTO\OperationSnapshot ...$snapshots): OperationStoreInterface
    {
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn(array_values($snapshots));

        return $store;
    }
}
