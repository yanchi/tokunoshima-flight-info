<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\DTO\OperationSnapshot;
use App\Application\DTO\StageNote;
use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\CountClosedDays;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Outlook\WeatherSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY data (specs/004-outlook-accuracy). "Now" is 00:00:02 JST on
 * 2026-11-16, the snapshots and the stage notes are of 2026-11-15.
 */
final class CountClosedDaysAccuracyTest extends TestCase
{
    private InMemoryOutlookRepository $repository;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
        $this->logger = new RecordingLogger();
    }

    public function testTheNoteOfTheFinishedDayIsAddedToTheCountsAndThenDeleted(): void
    {
        $this->note('2026-11-15', Direction::Departure, OutlookStage::Some);

        self::assertTrue($this->use()->execute());

        self::assertCount(1, $this->repository->accuracy);
        $count = $this->repository->accuracy[0];
        self::assertSame([OutlookStage::Some, 1, 1, 1], [$count->stage, $count->scheduledFlights, $count->cancelledFlights, $count->countedDays]);
        self::assertSame([], $this->repository->notes);
    }

    public function testTheCountingAsksForTheAccuracyOnlyWhileEnabled(): void
    {
        $this->note('2026-11-15', Direction::Departure, OutlookStage::Some);

        $this->use(accuracy: '')->execute();

        self::assertSame([], $this->repository->accuracy);
        // A note left after the switch was turned off is deleted, not counted.
        self::assertSame([], $this->repository->notes);
        self::assertCount(1, $this->repository->counts);
    }

    public function testNotesOfDaysThatAreOverAreDeletedWhenCountingFails(): void
    {
        $this->note('2026-11-15', Direction::Departure, OutlookStage::Some);
        $this->repository->fail = true;

        self::assertFalse($this->use()->execute());

        self::assertSame([], $this->repository->notes);
    }

    public function testNotesOfDaysThatAreOverAreDeletedWhileTheOutlookIsOff(): void
    {
        $this->note('2026-11-14', Direction::Departure, OutlookStage::Some);

        self::assertTrue($this->use(outlook: '')->execute());

        self::assertSame([], $this->repository->notes);
    }

    public function testNotesOfDaysThatAreOverAreDeletedWithoutADefinition(): void
    {
        $this->note('2026-11-14', Direction::Departure, OutlookStage::Some);

        self::assertTrue($this->use(definition: '')->execute());

        self::assertSame([], $this->repository->notes);
    }

    public function testTheNoteOfADirectionThatWasNotCountedIsDeleted(): void
    {
        $this->note('2026-11-15', Direction::Departure, OutlookStage::Few);
        $this->note('2026-11-15', Direction::Arrival, OutlookStage::Many);
        // Only the departure has flights: the arrival is left out (no_flights).
        $store = $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
            FictionalOperation::snapshot(Direction::Arrival, '2026-11-15T14:30:00+00:00', []),
        );

        $this->use(store: $store)->execute();

        self::assertCount(1, $this->repository->accuracy);
        self::assertSame(Direction::Departure, $this->repository->accuracy[0]->direction);
        self::assertSame([], $this->repository->notes);
    }

    public function testNotesOfTodayAndLaterAreKept(): void
    {
        $this->note('2026-11-16', Direction::Departure, OutlookStage::Some);
        $this->note('2026-11-17', Direction::Departure, OutlookStage::Some);

        $this->use()->execute();

        self::assertCount(2, $this->repository->notes);
    }

    public function testNothingIsWrittenWhenThereIsNothingToDelete(): void
    {
        $this->note('2026-11-17', Direction::Departure, OutlookStage::Some);
        $before = $this->repository->noteWrites;

        $this->use(store: $this->storeWith())->execute();

        self::assertSame($before, $this->repository->noteWrites);
    }

    public function testAFailureToDeleteIsLoggedWithoutValuesAndDoesNotStopTheCounting(): void
    {
        $this->note('2026-11-14', Direction::Departure, OutlookStage::Some);
        $this->repository->failNoteDeletion = true;

        self::assertTrue($this->use()->execute());

        self::assertCount(1, $this->repository->counts);
        $errors = array_values(array_filter($this->logger->records, static fn (array $r): bool => 'error' === $r['level']));
        self::assertCount(1, $errors);
        self::assertSame(['exception', 'code'], array_keys($errors[0]['context']));
        self::assertSame(\RuntimeException::class, $errors[0]['context']['exception']);
        self::assertSame(6, $errors[0]['context']['code']);
        self::assertStringNotContainsString('ZZ1002', json_encode($errors[0], \JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testTheLogNamesNeitherAStageNorANumberOfTheAccuracy(): void
    {
        $this->note('2026-11-15', Direction::Departure, OutlookStage::Many);

        $this->use()->execute();

        $log = json_encode($this->logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('many', $log);
        self::assertStringNotContainsString('accuracy', strtolower($log));
    }

    private function note(string $day, Direction $direction, OutlookStage $stage): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString($day), $direction, $stage, '40-55-5000', '0.02-0.05'));
    }

    private function use(string $accuracy = '1', string $outlook = '1', string $definition = 'cancelled', ?OperationStoreInterface $store = null): CountClosedDays
    {
        $scale = new OutlookStageScale('200', '0.02', '0.05');
        $visibility = new OutlookVisibility(new OutlookSwitch($outlook), new OperationSwitch('1'), $scale, new CancellationDefinition('cancelled'), new CountingStaleness('7'));
        $store ??= $this->storeWith(
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
        );

        return new CountClosedDays(
            new OutlookSwitch($outlook),
            new CancellationDefinition($definition),
            $store,
            $this->repository,
            new DayOutcomeCounter(),
            new MockClock('2026-11-15T15:00:02+00:00'),
            $this->logger,
            null,
            null,
            new AccuracySwitch($accuracy, $visibility, new WeatherSwitch('1')),
        );
    }

    private function storeWith(OperationSnapshot ...$snapshots): OperationStoreInterface
    {
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn(array_values($snapshots));

        return $store;
    }
}
