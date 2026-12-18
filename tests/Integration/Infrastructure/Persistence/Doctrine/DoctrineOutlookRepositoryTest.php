<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\VisibilityBand;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WindBand;
use App\Tests\Support\ResetsDatabaseSchema;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TEST ONLY numbers.
 */
final class DoctrineOutlookRepositoryTest extends KernelTestCase
{
    use ResetsDatabaseSchema;

    private const SCHEME = '40-55-5000';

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

    public function testTheWeatherCategoryOfTheDayIsAddedInTheSameWay(): void
    {
        $windyPoor = new DayCategory(new WeatherCategory(WindBand::Windy, VisibilityBand::Poor), self::SCHEME);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 10, 3), new DayOutcome(Direction::Arrival, 9, 1)], $windyPoor);
        $this->repository->addDay(ServiceDate::fromString('2026-12-02'), [new DayOutcome(Direction::Departure, 8, 0)], $windyPoor);
        // A day whose weather is unknown is counted by month only.
        $this->repository->addDay(ServiceDate::fromString('2026-12-03'), [new DayOutcome(Direction::Departure, 7, 7)]);

        $counts = $this->repository->weatherCounts(self::SCHEME);

        self::assertCount(2, $counts);
        self::assertSame([2026, 12, 'windy_poor', Direction::Arrival, 9, 1, 1], [$counts[0]->year, $counts[0]->month, $counts[0]->category->key(), $counts[0]->direction, $counts[0]->scheduledFlights, $counts[0]->cancelledFlights, $counts[0]->countedDays]);
        self::assertSame([2026, 12, 'windy_poor', Direction::Departure, 18, 3, 2], [$counts[1]->year, $counts[1]->month, $counts[1]->category->key(), $counts[1]->direction, $counts[1]->scheduledFlights, $counts[1]->cancelledFlights, $counts[1]->countedDays]);
        // The monthly counts took all three days.
        self::assertSame(25, $this->repository->monthlyCounts()[1]->scheduledFlights);
    }

    public function testTheWeatherCountsAreKeptPerMonth(): void
    {
        $category = new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME);
        $this->repository->addDay(ServiceDate::fromString('2026-12-31'), [new DayOutcome(Direction::Departure, 5, 1)], $category);
        $this->repository->addDay(ServiceDate::fromString('2027-01-01'), [new DayOutcome(Direction::Departure, 6, 2)], $category);

        $counts = $this->repository->weatherCounts(self::SCHEME);

        self::assertSame([[2026, 12, 5], [2027, 1, 6]], array_map(static fn ($c): array => [$c->year, $c->month, $c->scheduledFlights], $counts));
    }

    public function testCountsMadeWithOtherThresholdsAreNeverAddedTogether(): void
    {
        $category = new WeatherCategory(WindBand::Calm, VisibilityBand::Good);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], new DayCategory($category, self::SCHEME));
        $this->repository->addDay(ServiceDate::fromString('2026-12-02'), [new DayOutcome(Direction::Departure, 7, 0)], new DayCategory($category, '30-45-3000'));

        self::assertSame([5], array_map(static fn ($c): int => $c->scheduledFlights, $this->repository->weatherCounts(self::SCHEME)));
        self::assertSame([7], array_map(static fn ($c): int => $c->scheduledFlights, $this->repository->weatherCounts('30-45-3000')));
        // Deleting the weather counts takes every threshold's rows.
        self::assertSame(['outlook_weather_count' => 2, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0], $this->repository->purgeWeather());
    }

    public function testTheWeatherPurgeDoesNotRunInsideATransaction(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->repository->purgeWeather();
        } finally {
            $connection->rollBack();
        }
    }

    public function testPurgingTheWeatherLeavesTheMonthlyCountsAndTheDates(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME));

        self::assertSame(['outlook_weather_count' => 1, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0], $this->repository->purgeWeather());
        self::assertSame(['outlook_weather_count' => 0, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0], $this->repository->purgeWeather());

        self::assertSame([], $this->repository->weatherCounts(self::SCHEME));
        self::assertCount(1, $this->repository->monthlyCounts());
        self::assertSame('2026-12-01', $this->repository->progress()->lastCountedDate?->toString());
    }

    public function testADayAddedTwiceIsNotAddedToTheWeatherCountsEither(): void
    {
        $category = new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], $category);

        self::assertFalse($this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], $category));

        self::assertSame(5, $this->repository->weatherCounts(self::SCHEME)[0]->scheduledFlights);
    }

    public function testNothingOfTheWeatherIsKeptWhenTheAdditionFails(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        // The month counts are written first; the state row fails last.
        $connection->executeStatement('CREATE TRIGGER fail_state BEFORE INSERT ON outlook_state BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        try {
            $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME));
            self::fail('The addition should have failed.');
        } catch (\Throwable) {
        }
        $connection->executeStatement('DROP TRIGGER fail_state');

        self::assertSame([], $this->repository->weatherCounts(self::SCHEME));
        self::assertSame([], $this->repository->monthlyCounts());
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

        self::assertSame(['outlook_monthly_count' => 1, 'outlook_weather_count' => 0, 'outlook_daily_count' => 0, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0, 'outlook_state' => 1], $this->repository->purgeAll());
        self::assertSame(['outlook_monthly_count' => 0, 'outlook_weather_count' => 0, 'outlook_daily_count' => 0, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0, 'outlook_state' => 0], $this->repository->purgeAll());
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

    public function testKeepsTheDayOnlyWhenAskedTo(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)]);
        $this->repository->addDay(ServiceDate::fromString('2026-12-02'), [new DayOutcome(Direction::Departure, 4, 2)], null, true);

        $counts = $this->repository->dailyCounts();
        self::assertCount(1, $counts);
        self::assertSame('2026-12-02', $counts[0]->date->toString());
        self::assertSame([Direction::Departure, 4, 2], [$counts[0]->direction, $counts[0]->scheduledFlights, $counts[0]->cancelledFlights]);
    }

    public function testAFailureToKeepTheDayStillCountsIt(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        // The second direction fails, so the first row of the day must go too.
        $connection->executeStatement('CREATE TRIGGER fail_daily BEFORE INSERT ON outlook_daily_count WHEN NEW.direction = \'arrival\' BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        $added = $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1), new DayOutcome(Direction::Arrival, 3, 0)], null, true);

        self::assertTrue($added);
        self::assertCount(2, $this->repository->monthlyCounts());
        self::assertSame('2026-12-01', $this->repository->progress()->lastCountedDate?->toString());
        self::assertSame([], $this->repository->dailyCounts());
    }

    public function testADayRecordedByHandIsNotOverwritten(): void
    {
        $day = ServiceDate::fromString('2026-12-01');

        self::assertTrue($this->repository->addDailyRecord($day, [new DayOutcome(Direction::Departure, 3, 1)]));
        self::assertFalse($this->repository->addDailyRecord($day, [new DayOutcome(Direction::Arrival, 9, 9)]));

        self::assertCount(1, $this->repository->dailyCounts());
    }

    public function testPurgingTheWeatherKeepsTheDaysAndPurgingAllDeletesThem(): void
    {
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], null, true);

        $this->repository->purgeWeather();
        self::assertCount(1, $this->repository->dailyCounts());

        self::assertSame(1, $this->repository->purgeAll()['outlook_daily_count']);
        self::assertSame([], $this->repository->dailyCounts());
    }

    public function testNoColumnHoldsAFlightOrAStatus(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $columns = [];
        foreach (['outlook_monthly_count', 'outlook_weather_count', 'outlook_daily_count', 'outlook_stage_note', 'outlook_accuracy_count', 'outlook_state'] as $table) {
            foreach ($connection->fetchAllAssociative('PRAGMA table_info('.$table.')') as $column) {
                $columns[] = \sprintf('%s.%s', $table, \is_string($column['name']) ? $column['name'] : '?');
            }
        }

        self::assertEqualsCanonicalizing([
            'outlook_monthly_count.year_month', 'outlook_monthly_count.direction', 'outlook_monthly_count.scheduled_flights',
            'outlook_monthly_count.cancelled_flights', 'outlook_monthly_count.counted_days',
            'outlook_weather_count.scheme', 'outlook_weather_count.year_month', 'outlook_weather_count.category', 'outlook_weather_count.direction', 'outlook_weather_count.scheduled_flights',
            'outlook_weather_count.cancelled_flights', 'outlook_weather_count.counted_days',
            'outlook_state.id', 'outlook_state.last_counted_date', 'outlook_state.started_on',
            'outlook_stage_note.service_date', 'outlook_stage_note.direction', 'outlook_stage_note.stage', 'outlook_stage_note.scheme', 'outlook_stage_note.scale',
            'outlook_accuracy_count.scheme', 'outlook_accuracy_count.scale', 'outlook_accuracy_count.year_month', 'outlook_accuracy_count.direction', 'outlook_accuracy_count.stage',
            'outlook_accuracy_count.scheduled_flights', 'outlook_accuracy_count.cancelled_flights', 'outlook_accuracy_count.counted_days',
            'outlook_daily_count.service_date', 'outlook_daily_count.direction', 'outlook_daily_count.scheduled_flights', 'outlook_daily_count.cancelled_flights',
        ], $columns);
    }
}
