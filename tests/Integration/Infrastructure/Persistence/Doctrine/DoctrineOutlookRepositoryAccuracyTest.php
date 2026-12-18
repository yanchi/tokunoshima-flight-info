<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\StageNote;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\VisibilityBand;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WindBand;
use App\Tests\Support\ResetsDatabaseSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * TEST ONLY numbers (specs/004-outlook-accuracy).
 */
final class DoctrineOutlookRepositoryAccuracyTest extends KernelTestCase
{
    use ResetsDatabaseSchema;

    private const SCHEME = '45-60-5000';
    private const SCALE = '0.02-0.05';

    private OutlookRepositoryInterface $repository;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        self::resetDatabaseSchema(self::getContainer());
        /** @var OutlookRepositoryInterface $repository */
        $repository = self::getContainer()->get('test.outlook_repository');
        $this->repository = $repository;
        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->connection = $connection;
    }

    public function testAStageNoteIsAddedToTheCountsAndDeleted(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 10, 2)], null, false, true);

        $counts = $this->repository->accuracyCounts();
        self::assertCount(1, $counts);
        self::assertSame([self::SCHEME, self::SCALE, 2026, 12, Direction::Departure, OutlookStage::Some, 10, 2, 1], [
            $counts[0]->scheme, $counts[0]->scale, $counts[0]->year, $counts[0]->month, $counts[0]->direction, $counts[0]->stage,
            $counts[0]->scheduledFlights, $counts[0]->cancelledFlights, $counts[0]->countedDays,
        ]);
        self::assertSame(0, $this->repository->stageNoteCount());
    }

    public function testASameDayAndDirectionNoteIsOverwritten(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Few);
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Many);

        self::assertSame(1, $this->repository->stageNoteCount());
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 4, 4)], null, false, true);

        self::assertSame(OutlookStage::Many, $this->repository->accuracyCounts()[0]->stage);
    }

    public function testADirectionWithoutANoteAddsNothing(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Few);

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 0), new DayOutcome(Direction::Arrival, 5, 1)], null, false, true);

        $counts = $this->repository->accuracyCounts();
        self::assertCount(1, $counts);
        self::assertSame(Direction::Departure, $counts[0]->direction);
    }

    public function testADayWithoutAnyNoteAddsNothingAndStillCounts(): void
    {
        self::assertTrue($this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 0)], null, false, true));

        self::assertSame([], $this->repository->accuracyCounts());
        self::assertCount(1, $this->repository->monthlyCounts());
    }

    public function testTheNoteIsLeftAloneWhenTheAccuracyIsNotAsked(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Few);

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 0)]);

        self::assertSame([], $this->repository->accuracyCounts());
        self::assertSame(1, $this->repository->stageNoteCount());
    }

    public function testTheMonthIsThatOfTheTargetDay(): void
    {
        $this->note('2026-12-31', Direction::Departure, OutlookStage::Few);
        $this->note('2027-01-01', Direction::Departure, OutlookStage::Few);

        $this->repository->addDay(ServiceDate::fromString('2026-12-31'), [new DayOutcome(Direction::Departure, 3, 0)], null, false, true);
        $this->repository->addDay(ServiceDate::fromString('2027-01-01'), [new DayOutcome(Direction::Departure, 4, 1)], null, false, true);

        $months = array_map(static fn ($c): array => [$c->year, $c->month, $c->scheduledFlights], $this->repository->accuracyCounts());
        self::assertSame([[2026, 12, 3], [2027, 1, 4]], $months);
    }

    public function testRowsOfOtherSettingsAreNeverAddedTogether(): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-01'), Direction::Departure, OutlookStage::Few, self::SCHEME, self::SCALE));
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-02'), Direction::Departure, OutlookStage::Few, self::SCHEME, '0.03-0.06'));
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-03'), Direction::Departure, OutlookStage::Few, '30-45-3000', self::SCALE));

        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $day) {
            $this->repository->addDay(ServiceDate::fromString($day), [new DayOutcome(Direction::Departure, 5, 1)], null, false, true);
        }

        self::assertCount(3, $this->repository->accuracyCounts());
    }

    public function testDaysOfTheSameStageAndMonthAreAddedTogether(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-02', Direction::Departure, OutlookStage::Some);

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], null, false, true);
        $this->repository->addDay(ServiceDate::fromString('2026-12-02'), [new DayOutcome(Direction::Departure, 6, 0)], null, false, true);

        $counts = $this->repository->accuracyCounts();
        self::assertCount(1, $counts);
        self::assertSame([11, 1, 2], [$counts[0]->scheduledFlights, $counts[0]->cancelledFlights, $counts[0]->countedDays]);
    }

    public function testADayIsNeverAddedTwice(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], null, false, true);
        // The same day again, even with a new note: the day is not later than the last counted day.
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);

        self::assertFalse($this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 5, 1)], null, false, true));

        self::assertSame(1, $this->repository->accuracyCounts()[0]->countedDays);
    }

    public function testAFailureOfTheAccuracyStillCountsTheDay(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-01', Direction::Arrival, OutlookStage::Some);
        // The second direction fails, so the first one must be undone too.
        $this->connection->executeStatement('CREATE TRIGGER fail_accuracy BEFORE INSERT ON outlook_accuracy_count WHEN NEW.direction = \'arrival\' BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        $category = new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME);
        $added = $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1), new DayOutcome(Direction::Arrival, 3, 0)], $category, true, true);

        self::assertTrue($added);
        self::assertCount(2, $this->repository->monthlyCounts());
        self::assertCount(2, $this->repository->weatherCounts(self::SCHEME));
        self::assertSame('2026-12-01', $this->repository->progress()->lastCountedDate?->toString());
        self::assertSame([], $this->repository->accuracyCounts());
        // The notes stay, and the daily record (a savepoint of its own) is kept.
        self::assertSame(2, $this->repository->stageNoteCount());
        self::assertCount(2, $this->repository->dailyCounts());
    }

    public function testAFailureOfTheDailyRecordDoesNotUndoTheAccuracy(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->connection->executeStatement('CREATE TRIGGER fail_daily BEFORE INSERT ON outlook_daily_count BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        self::assertTrue($this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], null, true, true));

        self::assertCount(1, $this->repository->accuracyCounts());
        self::assertSame([], $this->repository->dailyCounts());
    }

    public function testNotesOfDaysThatAreOverAreFoundAndDeleted(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-02', Direction::Arrival, OutlookStage::Few);
        $today = ServiceDate::fromString('2026-12-02');

        self::assertTrue($this->repository->hasStageNotesBefore($today));
        self::assertSame(1, $this->repository->deleteStageNotesBefore($today));
        self::assertFalse($this->repository->hasStageNotesBefore($today));
        self::assertSame(0, $this->repository->deleteStageNotesBefore($today));
        self::assertSame(1, $this->repository->stageNoteCount());
    }

    public function testASingleNoteCanBeDeleted(): void
    {
        $this->note('2026-12-02', Direction::Arrival, OutlookStage::Few);

        $this->repository->deleteStageNote(ServiceDate::fromString('2026-12-02'), Direction::Departure);
        self::assertSame(1, $this->repository->stageNoteCount());
        $this->repository->deleteStageNote(ServiceDate::fromString('2026-12-02'), Direction::Arrival);
        self::assertSame(0, $this->repository->stageNoteCount());
    }

    public function testRecordsAreFoundByEitherTable(): void
    {
        self::assertFalse($this->repository->hasAccuracyRecords());

        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        self::assertTrue($this->repository->hasAccuracyRecords());

        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], null, false, true);
        self::assertSame(0, $this->repository->stageNoteCount());
        self::assertTrue($this->repository->hasAccuracyRecords());
    }

    public function testPurgingTheWeatherDeletesTheAccuracyAndTheNotesButNotTheMonthlyCounts(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-02', Direction::Departure, OutlookStage::Some);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], null, false, true);

        $deleted = $this->repository->purgeWeather();

        self::assertSame(['outlook_weather_count' => 0, 'outlook_accuracy_count' => 1, 'outlook_stage_note' => 1], $deleted);
        self::assertFalse($this->repository->hasAccuracyRecords());
        self::assertCount(1, $this->repository->monthlyCounts());
    }

    public function testPurgingAllDeletesTheAccuracyAndTheNotes(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-02', Direction::Departure, OutlookStage::Some);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], null, false, true);

        $deleted = $this->repository->purgeAll();

        self::assertSame(1, $deleted['outlook_accuracy_count']);
        self::assertSame(1, $deleted['outlook_stage_note']);
        self::assertFalse($this->repository->hasAccuracyRecords());
    }

    public function testThePurgeOfTheWeatherIsAllOrNothing(): void
    {
        $this->note('2026-12-01', Direction::Departure, OutlookStage::Some);
        $this->note('2026-12-02', Direction::Departure, OutlookStage::Some);
        $category = new DayCategory(new WeatherCategory(WindBand::Calm, VisibilityBand::Good), self::SCHEME);
        $this->repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 1)], $category, false, true);
        // The last table to be emptied fails: the first two must come back.
        $this->connection->executeStatement('CREATE TRIGGER fail_note_delete BEFORE DELETE ON outlook_stage_note BEGIN SELECT RAISE(ABORT, \'test failure\'); END');

        $failure = null;
        try {
            $this->repository->purgeWeather();
        } catch (\Throwable $e) {
            $failure = $e;
        }

        self::assertInstanceOf(DriverException::class, $failure, 'The purge should have failed.');

        self::assertCount(1, $this->repository->weatherCounts(self::SCHEME));
        self::assertCount(1, $this->repository->accuracyCounts());
        self::assertSame(1, $this->repository->stageNoteCount());
    }

    private function note(string $day, Direction $direction, OutlookStage $stage): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString($day), $direction, $stage, self::SCHEME, self::SCALE));
    }
}
