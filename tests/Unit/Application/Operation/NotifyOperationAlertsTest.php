<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Operation;

use App\Application\Operation\NotifyOperationAlerts;
use App\Application\Operation\OperationAlertPolicy;
use App\Application\Operation\OperationAlertSwitch;
use App\Application\Port\OperationLockInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\RecordingAlertNotifier;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY data, with the production store on an in-memory database.
 */
final class NotifyOperationAlertsTest extends TestCase
{
    private SqliteOperationStore $store;
    private RecordingAlertNotifier $notifier;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store = new SqliteOperationStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->notifier = new RecordingAlertNotifier();
        $this->logger = new RecordingLogger();
    }

    public function testDoesNothingUnlessTheSettingIsExactlyOne(): void
    {
        foreach (['', '0', 'true', '1 '] as $value) {
            $this->notify($this->cancelled(1), enabled: $value);
        }

        self::assertSame([], $this->notifier->sent);
        self::assertSame([], $this->logger->records);
    }

    public function testNothingIsSentWithoutAnAlertingStatus(): void
    {
        $this->notify(FictionalOperation::snapshot(operations: [FictionalOperation::flight(status: OperationStatus::Delayed)]));

        self::assertSame([], $this->notifier->sent);
    }

    public function testFirstCancellationIsSentOnceWithCountsOnly(): void
    {
        $this->notify($this->cancelled(1));

        self::assertCount(1, $this->notifier->sent);
        self::assertSame(['cancelled' => 1], $this->notifier->sent[0]->counts);
        self::assertSame(Direction::Departure, $this->notifier->sent[0]->direction);
        // The time of the fetch that showed it, not the time of sending.
        self::assertEquals(new \DateTimeImmutable('2026-11-15T23:29:30+00:00'), $this->notifier->sent[0]->observedAt);
        self::assertSame(['cancelled' => 1], $this->store->findAlertedCounts(Direction::Departure, self::today()));
    }

    public function testTheSameCountAtTheNextFetchIsNotSentAgain(): void
    {
        $this->notify($this->cancelled(1));
        $this->notify($this->cancelled(1));

        self::assertCount(1, $this->notifier->sent);
    }

    public function testAnotherFlightWithTheStatusIsSentAgain(): void
    {
        $this->notify($this->cancelled(1));
        $this->notify($this->cancelled(2));

        self::assertCount(2, $this->notifier->sent);
        self::assertSame(['cancelled' => 2], $this->notifier->sent[1]->counts);
        self::assertSame(['cancelled' => 2], $this->store->findAlertedCounts(Direction::Departure, self::today()));
    }

    public function testAFallingCountIsNotForgotten(): void
    {
        $this->notify($this->cancelled(2));
        $this->notify($this->cancelled(1));
        $this->notify($this->cancelled(2));

        // The operator was told about two already: going 2, 1, 2 is not news.
        self::assertCount(1, $this->notifier->sent);
        self::assertSame(['cancelled' => 2], $this->store->findAlertedCounts(Direction::Departure, self::today()));
    }

    public function testOnlyTheRaisedStatusesAreSentAndTheOthersAreKept(): void
    {
        $this->notify($this->cancelled(1));
        $this->notify(FictionalOperation::snapshot(operations: [
            FictionalOperation::flight(flightNumber: 'ZZ1001', status: OperationStatus::Cancelled),
            FictionalOperation::flight(flightNumber: 'ZZ1002', status: OperationStatus::Indefinite),
        ]));

        self::assertCount(2, $this->notifier->sent);
        self::assertSame(['indefinite' => 1], $this->notifier->sent[1]->counts);
        self::assertSame(['indefinite' => 1, 'cancelled' => 1], $this->store->findAlertedCounts(Direction::Departure, self::today()));
    }

    public function testDirectionsAreSeparate(): void
    {
        $this->notify($this->cancelled(1));
        $this->notify(FictionalOperation::snapshot(Direction::Arrival, operations: [FictionalOperation::flight(Direction::Arrival, status: OperationStatus::Cancelled)]));

        self::assertCount(2, $this->notifier->sent);
        self::assertSame(Direction::Arrival, $this->notifier->sent[1]->direction);
    }

    public function testANewDayStartsAgain(): void
    {
        $this->notify($this->cancelled(1));
        $this->notify(FictionalOperation::snapshot(
            fetchedAt: '2026-11-16T23:29:30+00:00',
            operations: [FictionalOperation::flight(status: OperationStatus::Cancelled)],
        ));

        self::assertCount(2, $this->notifier->sent);
    }

    public function testAFailedSendIsLoggedAndTriedAgainWithoutRecordingIt(): void
    {
        $this->notifier->failing = true;
        $this->notify($this->cancelled(1));

        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, self::today()));
        self::assertTrue($this->logger->has('error', 'Operation alert was not sent', 'departure'));

        $this->notifier->failing = false;
        $this->notify($this->cancelled(1));

        self::assertCount(1, $this->notifier->sent);
    }

    public function testAMailThatIsNotConfiguredIsWarnedAboutAndNotRecorded(): void
    {
        $this->notifier->configured = false;
        $this->notify($this->cancelled(1));

        self::assertSame([], $this->notifier->sent);
        self::assertSame([], $this->store->findAlertedCounts(Direction::Departure, self::today()));
        self::assertTrue($this->logger->has('warning', 'mail is not configured', 'departure'));
    }

    public function testARecordThatCannotBeSavedIsLoggedByClassAndDoesNotThrow(): void
    {
        $lock = new class implements OperationLockInterface {
            public function runExclusively(callable $callback): mixed
            {
                throw new \RuntimeException('secret detail that must not be logged');
            }
        };

        $this->notify($this->cancelled(1), lock: $lock);

        self::assertCount(1, $this->notifier->sent);
        self::assertTrue($this->logger->has('error', 'could not be saved'));
        self::assertStringNotContainsString('secret detail', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    public function testAfterARecordFailureTheNextFetchSendsAgain(): void
    {
        $failing = new class implements OperationLockInterface {
            public function runExclusively(callable $callback): mixed
            {
                throw new \RuntimeException('record failure');
            }
        };

        $this->notify($this->cancelled(1), lock: $failing);
        $this->notify($this->cancelled(1));
        $this->notify($this->cancelled(1));

        // Sent, not recorded, so sent again; then recorded, so not a third time.
        self::assertCount(2, $this->notifier->sent);
    }

    public function testTheLogNeverHoldsAFlightNumberOrAStatus(): void
    {
        $this->notify($this->cancelled(1));
        $this->notifier->failing = true;
        $this->notify($this->cancelled(2));

        $logged = json_encode($this->logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        foreach (['ZZ1001', 'ZZ1002', 'cancelled', 'Cancelled', 'テスト用の自由記述'] as $content) {
            self::assertStringNotContainsString($content, $logged);
        }
    }

    private function cancelled(int $number): \App\Application\DTO\OperationSnapshot
    {
        $flights = [];
        for ($i = 1; $i <= $number; ++$i) {
            $flights[] = FictionalOperation::flight(flightNumber: 'ZZ100'.$i, status: OperationStatus::Cancelled);
        }

        return FictionalOperation::snapshot(operations: $flights);
    }

    private function notify(\App\Application\DTO\OperationSnapshot $snapshot, string $enabled = '1', ?OperationLockInterface $lock = null): void
    {
        new NotifyOperationAlerts(
            new OperationAlertSwitch($enabled),
            new OperationAlertPolicy(),
            $this->notifier,
            $this->store,
            $lock ?? new PassThroughOperationLock(),
            $this->logger,
        )->execute($snapshot);
    }

    private static function today(): ServiceDate
    {
        return ServiceDate::fromString('2026-11-16');
    }
}
