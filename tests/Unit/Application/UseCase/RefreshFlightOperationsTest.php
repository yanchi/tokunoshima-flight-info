<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\DTO\OperationAttemptResult;
use App\Application\Operation\FreeTextPolicy;
use App\Application\Operation\NotifyOperationAlerts;
use App\Application\Operation\OperationAlertPolicy;
use App\Application\Operation\OperationAlertSwitch;
use App\Application\Operation\OperationSwitch;
use App\Application\Port\OperationFetchFailed;
use App\Application\UseCase\OperationRefreshReport;
use App\Application\UseCase\PruneFlightOperations;
use App\Application\UseCase\RefreshFlightOperations;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\NoCounting;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\RecordingAlertNotifier;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubOperationProvider;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY data, with the production store on an in-memory database.
 */
final class RefreshFlightOperationsTest extends TestCase
{
    private SqliteOperationStore $store;
    private RecordingLogger $logger;
    private RecordingAlertNotifier $notifier;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->store = new SqliteOperationStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->logger = new RecordingLogger();
        $this->notifier = new RecordingAlertNotifier();
        $this->clock = new MockClock('2026-11-15T23:30:00+00:00');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disabledValues(): iterable
    {
        yield 'unset' => [''];
        yield 'zero' => ['0'];
        yield 'true' => ['true'];
        yield 'padded' => ['1 '];
    }

    #[DataProvider('disabledValues')]
    public function testDoesNothingUnlessTheSettingIsExactlyOne(string $value): void
    {
        $provider = self::provider();

        $report = $this->refresh($provider, $value);

        self::assertFalse($report->enabled);
        self::assertTrue($report->isSuccessful());
        self::assertSame([], $provider->requested);
        self::assertNull($this->store->findAttempt(Direction::Departure));
    }

    public function testSavesBothDirections(): void
    {
        $report = $this->refresh(self::provider());

        self::assertTrue($report->isSuccessful());
        foreach (Direction::cases() as $direction) {
            self::assertNotNull($this->store->find($direction, self::today()));
            $attempt = $this->store->findAttempt($direction);
            self::assertSame(OperationAttemptResult::Ok, $attempt?->result);
            self::assertSame(1, $attempt->count);
        }
    }

    public function testRecordsOnlyTheNumberOfFlightsWhoseFreeTextIsNotShown(): void
    {
        $named = FictionalOperation::snapshot(operations: [
            FictionalOperation::flight(freeText: 'テスト用のJALを含む文'),
            FictionalOperation::flight(flightNumber: 'ZZ1003'),
        ]);

        $this->refresh(new StubOperationProvider(['departure' => $named, 'arrival' => FictionalOperation::snapshot(Direction::Arrival)]));

        self::assertSame(1, $this->store->findAttempt(Direction::Departure)?->omittedFreeText);
        self::assertSame(0, $this->store->findAttempt(Direction::Arrival)?->omittedFreeText);
        self::assertStringNotContainsString('テスト用の', var_export($this->logger->records, true));
    }

    public function testDeletesThePastDayEvenWhenTheFetchFails(): void
    {
        $this->store->replace(FictionalOperation::snapshot(fetchedAt: '2026-11-14T23:00:00+00:00'), $this->clock->now());
        $failure = new OperationFetchFailed('ODPT operation request returned HTTP 503.');

        $report = $this->refresh(new StubOperationProvider(['departure' => $failure, 'arrival' => $failure]));

        self::assertSame(Direction::cases(), $report->notSaved);
        self::assertNull($this->store->find(Direction::Departure, ServiceDate::fromString('2026-11-15')));
    }

    public function testAFailedDirectionKeepsItsDataAndDoesNotStopTheOther(): void
    {
        $stored = FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:28:00+00:00');
        $this->store->replace($stored, $this->clock->now());

        $report = $this->refresh(new StubOperationProvider([
            'departure' => new OperationFetchFailed('record 0 has an invalid dc:date', true),
            'arrival' => FictionalOperation::snapshot(Direction::Arrival),
        ]));

        self::assertSame([Direction::Departure], $report->notSaved);
        self::assertFalse($report->isSuccessful());
        self::assertEquals($stored, $this->store->find(Direction::Departure, self::today()));
        self::assertNotNull($this->store->find(Direction::Arrival, self::today()));
        $attempt = $this->store->findAttempt(Direction::Departure);
        self::assertSame(OperationAttemptResult::Invalid, $attempt?->result);
        self::assertSame('record 0 has an invalid dc:date', $attempt->reason);
    }

    public function testAnEmptyResponseIsRecordedAndOverwritesNothing(): void
    {
        $stored = FictionalOperation::snapshot(fetchedAt: '2026-11-15T23:28:00+00:00');
        $this->store->replace($stored, $this->clock->now());

        $report = $this->refresh(new StubOperationProvider([
            'departure' => FictionalOperation::snapshot(operations: []),
            'arrival' => FictionalOperation::snapshot(Direction::Arrival),
        ]));

        self::assertSame([Direction::Departure], $report->notSaved);
        self::assertEquals($stored, $this->store->find(Direction::Departure, self::today()));
        self::assertSame(OperationAttemptResult::Empty, $this->store->findAttempt(Direction::Departure)?->result);
    }

    public function testInvalidSettingsFetchNothing(): void
    {
        $provider = self::provider();

        $report = $this->refresh($provider, '1', '');

        self::assertFalse($report->isSuccessful());
        self::assertSame([], $provider->requested);
        foreach (Direction::cases() as $direction) {
            $attempt = $this->store->findAttempt($direction);
            self::assertSame(OperationAttemptResult::Failed, $attempt?->result);
            self::assertSame('settings are invalid', $attempt->reason);
        }
    }

    public function testNeitherLogsNorRecordsTheContentOfFlightsOrExceptionMessages(): void
    {
        $unexpected = new \RuntimeException('ZZ1001 WeatherCheck 09:10 テスト用の自由記述');
        $this->refresh(new StubOperationProvider(['departure' => $unexpected, 'arrival' => FictionalOperation::snapshot(Direction::Arrival)]));

        $written = var_export($this->logger->records, true).var_export($this->store->findAttempt(Direction::Departure), true);

        foreach (['ZZ1001', 'WeatherCheck', 'weather_check', '09:10', '09:00', 'テスト用の自由記述'] as $content) {
            self::assertStringNotContainsString($content, $written);
        }
        self::assertSame('RuntimeException', $this->store->findAttempt(Direction::Departure)?->reason);
    }

    public function testACancellationIsMailedAfterTheSnapshotIsSaved(): void
    {
        $report = $this->refresh(self::cancelledProvider(), alertEnabled: '1');

        self::assertSame([], $report->notSaved);
        self::assertCount(2, $this->notifier->sent);
        self::assertNotNull($this->store->find(Direction::Departure, self::today()));
    }

    public function testNothingIsMailedUnlessTheAlertSettingIsOn(): void
    {
        $this->refresh(self::cancelledProvider());

        self::assertSame([], $this->notifier->sent);
    }

    public function testAFailedMailDoesNotFailTheFetch(): void
    {
        $this->notifier->failing = true;

        $report = $this->refresh(self::cancelledProvider(), alertEnabled: '1');

        self::assertSame([], $report->notSaved);
        self::assertNotNull($this->store->find(Direction::Departure, self::today()));
        self::assertSame(OperationAttemptResult::Ok, $this->store->findAttempt(Direction::Departure)?->result);
    }

    public function testMailsAreSentOnlyAfterBothDirectionsAreStored(): void
    {
        $arrivalStoredAtTheFirstMail = null;
        $this->notifier->onNotify = function () use (&$arrivalStoredAtTheFirstMail): void {
            $arrivalStoredAtTheFirstMail ??= null !== $this->store->find(Direction::Arrival, self::today());
        };

        $this->refresh(self::cancelledProvider(), alertEnabled: '1');

        // A slow mail server must not hold back the other direction's fetch.
        self::assertTrue($arrivalStoredAtTheFirstMail);
    }

    public function testAnUnexpectedErrorOfTheAlertIsLoggedByClassAndDoesNotFailTheFetch(): void
    {
        $this->notifier->crashing = true;

        $report = $this->refresh(self::cancelledProvider(), alertEnabled: '1');

        self::assertSame([], $report->notSaved);
        self::assertSame(OperationAttemptResult::Ok, $this->store->findAttempt(Direction::Departure)?->result);
        self::assertTrue($this->logger->has('error', 'Operation alert failed', 'departure'));
        self::assertStringNotContainsString('secret detail', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    private static function cancelledProvider(): StubOperationProvider
    {
        return new StubOperationProvider([
            'departure' => FictionalOperation::snapshot(operations: [FictionalOperation::flight(status: OperationStatus::Cancelled)]),
            'arrival' => FictionalOperation::snapshot(Direction::Arrival, operations: [FictionalOperation::flight(Direction::Arrival, status: OperationStatus::Cancelled)]),
        ]);
    }

    private function refresh(StubOperationProvider $provider, string $enabled = '1', string $maxAge = '420', string $alertEnabled = ''): OperationRefreshReport
    {
        $lock = new PassThroughOperationLock();

        return new RefreshFlightOperations(
            new OperationSwitch($enabled),
            new OperationFreshnessPolicy($maxAge, '60'),
            $provider,
            $this->store,
            $lock,
            new PruneFlightOperations($this->store, $lock, $this->clock, $this->logger, NoCounting::for($this->store, $this->clock, $this->logger)),
            $this->clock,
            $this->logger,
            new FreeTextPolicy(),
            new NotifyOperationAlerts(new OperationAlertSwitch($alertEnabled), new OperationAlertPolicy(), $this->notifier, $this->store, $lock, $this->logger),
        )->execute();
    }

    private static function provider(): StubOperationProvider
    {
        return new StubOperationProvider([
            'departure' => FictionalOperation::snapshot(),
            'arrival' => FictionalOperation::snapshot(Direction::Arrival),
        ]);
    }

    private static function today(): ServiceDate
    {
        return ServiceDate::fromString('2026-11-16');
    }
}
