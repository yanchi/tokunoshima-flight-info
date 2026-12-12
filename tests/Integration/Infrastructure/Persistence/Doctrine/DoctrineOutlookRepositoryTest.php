<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Application\DTO\DayOutcome;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Tests\Support\ResetsDatabaseSchema;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TEST ONLY numbers.
 */
final class DoctrineOutlookRepositoryTest extends KernelTestCase
{
    use ResetsDatabaseSchema;

    private OutlookRepositoryInterface $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        self::resetDatabaseSchema(self::getContainer());
        /** @var OutlookRepositoryInterface $repository */
        $repository = self::getContainer()->get('test.outlook_repository');
        $this->repository = $repository;
    }

    public function testAddsDaysOfTheSameMonthTogether(): void
    {
        self::assertTrue($this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 10, 1), new DayOutcome(Direction::Arrival, 9, 0)]));
        self::assertTrue($this->repository->addDay(ServiceDate::fromString('2026-12-02'), [new DayOutcome(Direction::Departure, 8, 2)]));

        $counts = $this->repository->monthlyCounts();

        self::assertCount(2, $counts);
        self::assertSame([Direction::Arrival, 9, 0, 1], [$counts[0]->direction, $counts[0]->scheduledFlights, $counts[0]->cancelledFlights, $counts[0]->countedDays]);
        self::assertSame([Direction::Departure, 18, 3, 2], [$counts[1]->direction, $counts[1]->scheduledFlights, $counts[1]->cancelledFlights, $counts[1]->countedDays]);
        self::assertSame([2026, 12], [$counts[1]->year, $counts[1]->month]);
    }

    public function testTheLastAndTheFirstDayCountedAreKept(): void
    {
        self::assertNull($this->repository->progress()->lastCountedDate);

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 1, 0)]);
        $this->repository->addDay(ServiceDate::fromString('2026-12-05'), [new DayOutcome(Direction::Departure, 1, 0)]);

        $progress = $this->repository->progress();
        self::assertSame('2026-12-05', $progress->lastCountedDate?->toString());
        self::assertSame('2026-12-01', $progress->startedOn?->toString());
    }

    public function testADayIsNotCountedTwiceAndAnOlderDayIsNotCountedAtAll(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-05'), [new DayOutcome(Direction::Departure, 5, 1)]);

        self::assertFalse($this->repository->addDay(ServiceDate::fromString('2026-12-05'), [new DayOutcome(Direction::Departure, 5, 1)]));
        self::assertFalse($this->repository->addDay(ServiceDate::fromString('2026-12-04'), [new DayOutcome(Direction::Departure, 5, 1)]));

        self::assertSame(5, $this->repository->monthlyCounts()[0]->scheduledFlights);
        self::assertSame(1, $this->repository->monthlyCounts()[0]->countedDays);
    }

    public function testMoreCancelledThanScheduledIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DayOutcome(Direction::Departure, 2, 3);
    }

    public function testAFailureWhileAddingLeavesNothingBehind(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        // The second direction cannot be written: its table is gone after the first row.
        $connection->executeStatement('CREATE TRIGGER fail_arrival BEFORE INSERT ON outlook_monthly_count WHEN NEW.direction = \'arrival\' BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        try {
            $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1), new DayOutcome(Direction::Arrival, 3, 1)]);
            self::fail('The addition should have failed.');
        } catch (\Throwable) {
        }
        $connection->executeStatement('DROP TRIGGER fail_arrival');

        self::assertSame([], $this->repository->monthlyCounts());
        self::assertNull($this->repository->progress()->lastCountedDate);
    }

    public function testPurgeDeletesEverythingAndMayBeRepeated(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)]);

        self::assertSame(['outlook_monthly_count' => 1, 'outlook_state' => 1], $this->repository->purgeAll());
        self::assertSame(['outlook_monthly_count' => 0, 'outlook_state' => 0], $this->repository->purgeAll());
        self::assertSame([], $this->repository->monthlyCounts());
        self::assertNull($this->repository->progress()->startedOn);
    }

    public function testPurgeRefusesToRunInsideATransaction(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)]);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->beginTransaction();
        $this->expectException(\LogicException::class);

        try {
            $this->repository->purgeAll();
        } finally {
            // Nothing was deleted: the guard throws before any DELETE.
            $connection->rollBack();
        }
    }

    public function testNoColumnHoldsAFlightOrAStatus(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $columns = [];
        foreach (['outlook_monthly_count', 'outlook_state'] as $table) {
            foreach ($connection->fetchAllAssociative('PRAGMA table_info('.$table.')') as $column) {
                $columns[] = \sprintf('%s.%s', $table, \is_string($column['name']) ? $column['name'] : '?');
            }
        }

        self::assertEqualsCanonicalizing([
            'outlook_monthly_count.year_month', 'outlook_monthly_count.direction', 'outlook_monthly_count.scheduled_flights',
            'outlook_monthly_count.cancelled_flights', 'outlook_monthly_count.counted_days',
            'outlook_state.id', 'outlook_state.last_counted_date', 'outlook_state.started_on',
        ], $columns);
    }
}
