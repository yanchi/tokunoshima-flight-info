<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Application\DTO\OperationSnapshot;
use App\Application\DTO\StageNote;
use App\Application\Port\OperationStoreInterface;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\ResetsDatabaseSchema;
use App\Tests\Support\ResetsOperationStore;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The prune command counts the days that are over before it deletes them,
 * and the two outlook commands. TEST ONLY data. "Now" is 00:00:02 JST on
 * 2026-11-16; the stored snapshots are of 2026-11-15.
 */
final class OutlookCommandsTest extends KernelTestCase
{
    use ResetsDatabaseSchema;
    use ResetsOperationStore;

    protected function setUp(): void
    {
        self::deleteOperationDatabase();
        Clock::set(new MockClock('2026-11-15T15:00:02+00:00'));
        self::setEnvironment('1', 'cancelled');
    }

    protected function tearDown(): void
    {
        self::setEnvironment('', '');
        self::setDailyRecord('');
        Clock::set(new NativeClock());
        parent::tearDown();
        self::deleteOperationDatabase();
    }

    public function testCountsTheFinishedDayAndThenDeletesIt(): void
    {
        $this->bootWithSchema();
        $this->storeDay();

        self::assertSame(Command::SUCCESS, $this->tester('app:operation:prune')->execute([]));

        $counts = self::repository()->monthlyCounts();
        self::assertCount(2, $counts);
        // Ordered by direction: arrival (on time) first, then departure (cancelled).
        self::assertSame([0, 1], [$counts[0]->cancelledFlights, $counts[0]->scheduledFlights]);
        self::assertSame([1, 1], [$counts[1]->cancelledFlights, $counts[1]->scheduledFlights]);
        self::assertSame([], self::store()->findClosedSnapshots(ServiceDate::fromString('2026-11-16')));
    }

    public function testTheSyncCountsTheFinishedDayBeforeItsOwnPruneDeletesIt(): void
    {
        // The sync prunes first, whichever of sync and prune starts at 00:00.
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '1';
        try {
            $this->bootWithSchema();
            $this->storeDay();

            // It fails to fetch (no key in tests), after the prune.
            $this->tester('app:operation:sync')->execute([]);

            self::assertCount(2, self::repository()->monthlyCounts());
            self::assertSame('2026-11-15', self::repository()->progress()->lastCountedDate?->toString());
            self::assertSame([], self::store()->findClosedSnapshots(ServiceDate::fromString('2026-11-16')));
        } finally {
            $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '';
        }
    }

    public function testTheStageNoteOfTheFinishedDayIsCountedBeforeItIsDeleted(): void
    {
        // The real container: the switch, the repository and the counting are wired together.
        foreach (['OUTLOOK_ACCURACY_ENABLED', 'OUTLOOK_WEATHER_ENABLED', 'OPERATION_STATUS_ENABLED'] as $name) {
            $_SERVER[$name] = $_ENV[$name] = '1';
        }
        try {
            $this->bootWithSchema();
            $this->storeDay();
            self::repository()->saveStageNote(new StageNote(ServiceDate::fromString('2026-11-15'), Direction::Departure, OutlookStage::Few, '40-55-5000', '0.02-0.05'));
            self::repository()->saveStageNote(new StageNote(ServiceDate::fromString('2026-11-10'), Direction::Arrival, OutlookStage::Many, '40-55-5000', '0.02-0.05'));

            self::assertSame(Command::SUCCESS, $this->tester('app:operation:prune')->execute([]));

            $counts = self::repository()->accuracyCounts();
            self::assertCount(1, $counts);
            self::assertSame([OutlookStage::Few, 1, 1, 1], [$counts[0]->stage, $counts[0]->scheduledFlights, $counts[0]->cancelledFlights, $counts[0]->countedDays]);
            // The counted day's note, and the note of a day that was never counted, are gone.
            self::assertSame(0, self::repository()->stageNoteCount());
        } finally {
            foreach (['OUTLOOK_ACCURACY_ENABLED', 'OUTLOOK_WEATHER_ENABLED', 'OPERATION_STATUS_ENABLED'] as $name) {
                $_SERVER[$name] = $_ENV[$name] = '';
            }
        }
    }

    public function testCountingFailureDoesNotStopTheDeletionOrTheExitCode(): void
    {
        $this->bootWithSchema();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement('DROP TABLE outlook_monthly_count');
        $this->storeDay();

        self::assertSame(Command::SUCCESS, $this->tester('app:operation:prune')->execute([]));

        self::assertSame([], self::store()->findClosedSnapshots(ServiceDate::fromString('2026-11-16')));
    }

    public function testNothingIsCountedWhileDisabledOrUndefined(): void
    {
        foreach ([['', 'cancelled'], ['1', '']] as [$enabled, $definition]) {
            self::ensureKernelShutdown();
            self::deleteOperationDatabase();
            self::setEnvironment($enabled, $definition);
            $this->bootWithSchema();
            $this->storeDay();

            self::assertSame(Command::SUCCESS, $this->tester('app:operation:prune')->execute([]));

            self::assertSame([], self::repository()->monthlyCounts());
            self::assertSame([], self::store()->findClosedSnapshots(ServiceDate::fromString('2026-11-16')));
        }
    }

    public function testTheSameDayIsNotCountedTwice(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        // The same day comes back, as if the deletion had failed the first time.
        $this->storeDay();

        $this->tester('app:operation:prune')->execute([]);

        self::assertSame(1, self::repository()->monthlyCounts()[0]->countedDays);
    }

    public function testStatusShowsCountsButNoFlight(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);

        $tester = $this->tester('app:outlook:status');

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('2026-11-15', $display);
        self::assertStringContainsString('2026-11', $display);
        self::assertStringNotContainsString('ZZ1001', $display);
    }

    public function testStatusWorksBeforeAnythingWasCounted(): void
    {
        $this->bootWithSchema();

        $tester = $this->tester('app:outlook:status');

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Enabled', $tester->getDisplay());
    }

    public function testPurgeDeletesTheCountsEvenWhileDisabledAndMayBeRepeated(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        self::ensureKernelShutdown();
        self::setEnvironment('', '');
        self::bootKernel();

        $tester = $this->tester('app:outlook:purge');
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('2 rows deleted', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertSame([], self::repository()->monthlyCounts());
        self::assertNull(self::repository()->progress()->lastCountedDate);
    }

    public function testTheWeatherOnlyPurgeAlsoListsTheAccuracyCountsAndTheStageNotes(): void
    {
        $this->bootWithSchema();

        $tester = $this->tester('app:outlook:purge');
        self::assertSame(Command::SUCCESS, $tester->execute(['--weather-only' => true]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('outlook_weather_count', $display);
        self::assertStringContainsString('outlook_accuracy_count', $display);
        self::assertStringContainsString('outlook_stage_note', $display);
        self::assertStringNotContainsString('outlook_monthly_count', $display);
    }

    public function testTheLicenceEndPurgeDeletesTheCountsToo(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        self::assertNotSame([], self::repository()->monthlyCounts());

        self::assertSame(Command::SUCCESS, $this->tester('app:timetable:purge')->execute(['--confirm' => true]));

        self::assertSame([], self::repository()->monthlyCounts());
        self::assertNull(self::repository()->progress()->lastCountedDate);
    }

    public function testRecordsTheFinishedDayOnlyWhileTheDailyRecordIsOn(): void
    {
        self::setDailyRecord('1');
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);

        $export = $this->tester('app:outlook:daily-export');

        self::assertSame(Command::SUCCESS, $export->execute([]));
        self::assertSame(
            "service_date,direction,scheduled_flights,cancelled_flights\n2026-11-15,arrival,1,0\n2026-11-15,departure,1,1\n",
            $export->getDisplay(true),
        );
        $status = $this->tester('app:outlook:status');
        $status->execute([]);
        self::assertMatchesRegularExpression('/Days recorded\s+1/', $status->getDisplay());
    }

    public function testNoDayIsRecordedByDefault(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);

        self::assertCount(2, self::repository()->monthlyCounts());
        self::assertSame([], self::repository()->dailyCounts());
    }

    public function testADayCountedBeforeTheRecordWasOnCanBeAddedOnce(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        self::ensureKernelShutdown();
        self::setDailyRecord('1');
        self::bootKernel();
        $tester = $this->tester('app:outlook:daily-add');
        $input = ['date' => '2026-11-15', '--departure' => '7:1', '--arrival' => '7:0'];

        self::assertSame(Command::SUCCESS, $tester->execute($input));
        self::assertSame(Command::FAILURE, $tester->execute($input));

        self::assertCount(2, self::repository()->dailyCounts());
        // The monthly counts are not touched.
        self::assertSame(1, self::repository()->monthlyCounts()[0]->countedDays);
    }

    public function testADayIsNotAddedWhenTheInputOrTheSettingIsWrong(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        $off = $this->tester('app:outlook:daily-add');
        self::assertSame(Command::FAILURE, $off->execute(['date' => '2026-11-15', '--departure' => '7:1']));
        self::ensureKernelShutdown();
        self::setDailyRecord('1');
        self::bootKernel();
        $tester = $this->tester('app:outlook:daily-add');

        self::assertSame(Command::INVALID, $tester->execute(['date' => '2026-11-15', '--departure' => '1:2']));
        self::assertSame(Command::INVALID, $tester->execute(['date' => '2026-11-15', '--departure' => '0:0']));
        self::assertSame(Command::INVALID, $tester->execute(['date' => '2026-11-15']));
        self::assertSame(Command::INVALID, $tester->execute(['date' => 'yesterday', '--departure' => '7:1']));
        self::assertSame(Command::FAILURE, $tester->execute(['date' => '2026-11-14', '--departure' => '7:1']));
        self::assertSame(Command::FAILURE, $tester->execute(['date' => '2026-11-16', '--departure' => '7:1']));

        self::assertSame([], self::repository()->dailyCounts());
    }

    public function testADayIsNotAddedWhileTheCountsAreOff(): void
    {
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        self::ensureKernelShutdown();
        self::setEnvironment('', 'cancelled');
        self::setDailyRecord('1');
        self::bootKernel();

        $tester = $this->tester('app:outlook:daily-add');

        self::assertSame(Command::FAILURE, $tester->execute(['date' => '2026-11-15', '--departure' => '7:1']));
        self::assertSame([], self::repository()->dailyCounts());
    }

    public function testTheLicenceEndPurgeDeletesTheRecordedDaysToo(): void
    {
        self::setDailyRecord('1');
        $this->bootWithSchema();
        $this->storeDay();
        $this->tester('app:operation:prune')->execute([]);
        self::assertNotSame([], self::repository()->dailyCounts());

        self::assertSame(Command::SUCCESS, $this->tester('app:timetable:purge')->execute(['--confirm' => true]));

        self::assertSame([], self::repository()->dailyCounts());
    }

    private static function setDailyRecord(string $enabled): void
    {
        $_SERVER['OUTLOOK_DAILY_RECORD_ENABLED'] = $_ENV['OUTLOOK_DAILY_RECORD_ENABLED'] = $enabled;
    }

    private function bootWithSchema(): void
    {
        self::bootKernel();
        self::resetDatabaseSchema(self::getContainer());
    }

    /**
     * A cancelled and an on-time flight, due at 09:00 and 21:00, fetched at 23:30 JST.
     */
    private function storeDay(): void
    {
        $store = self::store();
        $snapshot = new OperationSnapshot(ServiceDate::fromString('2026-11-15'), Direction::Departure, new \DateTimeImmutable('2026-11-15T14:30:00+00:00'), [
            FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00'),
        ]);
        $store->replace($snapshot, new \DateTimeImmutable('2026-11-15T14:31:00+00:00'));
        $store->replace(new OperationSnapshot(ServiceDate::fromString('2026-11-15'), Direction::Arrival, new \DateTimeImmutable('2026-11-15T14:30:00+00:00'), [
            FictionalOperation::flight(Direction::Arrival, status: OperationStatus::OnTime, scheduledTime: '21:00'),
        ]), new \DateTimeImmutable('2026-11-15T14:31:00+00:00'));
    }

    private function tester(string $command): CommandTester
    {
        return new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find($command));
    }

    private static function setEnvironment(string $enabled, string $definition): void
    {
        $_SERVER['OUTLOOK_ENABLED'] = $_ENV['OUTLOOK_ENABLED'] = $enabled;
        $_SERVER['OUTLOOK_CANCELLED_STATUSES'] = $_ENV['OUTLOOK_CANCELLED_STATUSES'] = $definition;
    }

    private static function store(): OperationStoreInterface
    {
        $store = self::getContainer()->get('test.operation_store');

        return $store;
    }

    private static function repository(): OutlookRepositoryInterface
    {
        $repository = self::getContainer()->get('test.outlook_repository');

        return $repository;
    }
}
