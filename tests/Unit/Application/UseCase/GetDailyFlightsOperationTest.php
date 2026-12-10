<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\DTO\BoardState;
use App\Application\DTO\DailyFlightBoard;
use App\Application\DTO\FlightOperation;
use App\Application\DTO\OperationBoardState;
use App\Application\DTO\TimetableEntry;
use App\Application\DTO\UnlinkedOperationRow;
use App\Application\Gate\TimetablePublication;
use App\Application\Operation\AttachTodayOperations;
use App\Application\Operation\FreeTextPolicy;
use App\Application\Operation\JudgeOperationSnapshot;
use App\Application\Operation\OperationSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Application\UseCase\GetDailyFlights;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Flight\TimetableFreshnessPolicy;
use App\Domain\Flight\Weekday;
use App\Infrastructure\Persistence\Operation\SqliteOperationStore;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\FictionalTimetable;
use App\Tests\Support\InMemoryTimetableGateRepository;
use App\Tests\Support\InMemoryTimetableRepository;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY data, with the production operation store on an in-memory
 * database.
 */
final class GetDailyFlightsOperationTest extends TestCase
{
    /** 2026-11-16 08:30 JST, a Monday. */
    private const NOW = '2026-11-15T23:30:00+00:00';

    private MockClock $clock;
    private InMemoryTimetableRepository $timetable;
    private InMemoryTimetableGateRepository $gate;
    private SqliteOperationStore $store;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::NOW);
        $this->timetable = new InMemoryTimetableRepository($this->clock);
        $this->gate = new InMemoryTimetableGateRepository();
        $this->store = new SqliteOperationStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->logger = new RecordingLogger();
    }

    public function testLinksByAnyFlightNumberAndRouteWithoutUsingTheTime(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([FictionalOperation::flight(flightNumber: 'ZZ9001', moreFlightNumbers: ['ZZ1001'], scheduledTime: '13:00', estimatedTime: null)]);

        $board = $this->today();

        self::assertSame(OperationBoardState::Available, $board->operation->state);
        $row = $board->flights[0];
        self::assertSame(OperationStatus::WeatherCheck, $row->operation?->status);
        self::assertSame('13:00', $row->operation->scheduledTime);
        self::assertNull($row->operation->estimatedTime);
        self::assertSame('09:00', $row->scheduledAt->format('H:i'));
        self::assertSame([], $board->operation->unlinked);
    }

    /**
     * @return iterable<string, array{list<TimetableEntry>, list<FlightOperation>}>
     */
    public static function notOneToOne(): iterable
    {
        $row = FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00');

        yield 'two records for one flight' => [[$row], [FictionalOperation::flight(), FictionalOperation::flight(status: OperationStatus::Cancelled)]];
        yield 'one record for two flights' => [
            [$row, FictionalTimetable::departure('ZZ1003', Weekday::Monday, '15:00')],
            [FictionalOperation::flight(moreFlightNumbers: ['ZZ1003'])],
        ];
        yield 'one record for a flight and a noted flight' => [
            [$row, FictionalTimetable::departure('ZZ1001', Weekday::Monday, '15:00', 'テスト用の備考')],
            [FictionalOperation::flight()],
        ];
        yield 'another route' => [[$row], [FictionalOperation::flight(otherAirport: 'YYY')]];
        yield 'no other airport' => [[$row], [FictionalOperation::flight(otherAirport: null)]];
        yield 'another number' => [[$row], [FictionalOperation::flight(flightNumber: 'ZZ9001')]];
    }

    /**
     * @param list<TimetableEntry>  $entries
     * @param list<FlightOperation> $operations
     */
    #[DataProvider('notOneToOne')]
    public function testLinksNothingUnlessOneToOne(array $entries, array $operations): void
    {
        $this->publishDepartures($entries);
        $this->save($operations);

        $board = $this->today();

        foreach ([...$board->flights, ...$board->notedFlights] as $row) {
            self::assertNull($row->operation);
        }
        self::assertCount(\count($operations), $board->operation->unlinked);
    }

    public function testLinksANotedFlight(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00', 'テスト用の備考')]);
        $this->save([FictionalOperation::flight()]);

        $board = $this->today();

        self::assertSame(OperationStatus::WeatherCheck, $board->notedFlights[0]->operation?->status);
        self::assertSame([], $board->operation->unlinked);
    }

    public function testRecordsOnlyInTheOperationDataAreListedApartInTimeOrder(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([
            FictionalOperation::flight(flightNumber: 'ZZ9003', scheduledTime: null),
            FictionalOperation::flight(flightNumber: 'ZZ9002', scheduledTime: '15:00'),
            FictionalOperation::flight(flightNumber: 'ZZ9001', scheduledTime: '10:00'),
        ]);

        $board = $this->today();

        self::assertNull($board->flights[0]->operation);
        self::assertSame(['ZZ9001', 'ZZ9002', 'ZZ9003'], array_map(
            static fn (UnlinkedOperationRow $row): string => implode(',', array_map(static fn (FlightNumber $n): string => $n->value, $row->flightNumbers)),
            $board->operation->unlinked,
        ));
    }

    public function testArrivalRouteIsCompared(): void
    {
        $this->timetable->store(FictionalTimetable::fetch(Direction::Arrival, '2026-11-15T20:00:00Z', [FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '11:00')]));
        $this->publish();
        $this->store->replace(FictionalOperation::snapshot(Direction::Arrival, operations: [FictionalOperation::flight(Direction::Arrival, 'ZZ1002')]), $this->clock->now());

        $board = $this->useCase()->today(Direction::Arrival);

        self::assertSame(OperationStatus::WeatherCheck, $board->flights[0]->operation?->status);
    }

    public function testUsesTheEarliestExpiryAndTheOldestGenerationTime(): void
    {
        $this->save([
            FictionalOperation::flight(flightNumber: 'ZZ9001', generatedAt: '2026-11-16T08:29:30+09:00', validUntil: '2026-11-16T08:33:00+09:00'),
            FictionalOperation::flight(flightNumber: 'ZZ9002', generatedAt: '2026-11-16T08:28:00+09:00', validUntil: '2026-11-16T09:00:00+09:00'),
        ]);

        $operation = $this->today()->operation;

        self::assertEquals(new \DateTimeImmutable('2026-11-16T08:28:00+09:00'), $operation->generatedAt);
        self::assertEquals(new \DateTimeImmutable('2026-11-16T08:33:00+09:00'), $operation->expiresAt);
        self::assertEquals(new \DateTimeImmutable('2026-11-15T23:29:30+00:00'), $operation->fetchedAt);
        self::assertSame(180, $operation->expiresInSeconds);
        self::assertSame('テスト用の運航情報の取得元', $operation->sourceName);
    }

    public function testTheMaximumAgeCapsTheExpiry(): void
    {
        $this->save([FictionalOperation::flight(validUntil: '2026-11-16T09:00:00+09:00')]);

        self::assertEquals(new \DateTimeImmutable('2026-11-16T08:36:00+09:00'), $this->today()->operation->expiresAt);
    }

    public function testShowsNothingOnceOneRecordIsPastItsExpiry(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([
            FictionalOperation::flight(),
            FictionalOperation::flight(flightNumber: 'ZZ9001', validUntil: '2026-11-16T08:29:59+09:00'),
        ]);

        $board = $this->today();

        self::assertSame(OperationBoardState::Expired, $board->operation->state);
        self::assertNull($board->flights[0]->operation);
        self::assertSame([], $board->operation->unlinked);
    }

    public function testTheExpiryInstantIsStillShown(): void
    {
        $this->save([FictionalOperation::flight(validUntil: '2026-11-16T08:30:00+09:00')]);

        self::assertSame(OperationBoardState::Available, $this->today()->operation->state);
    }

    public function testNothingStoredForTodayIsNone(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);

        self::assertSame(OperationBoardState::None, $this->today()->operation->state);

        // Yesterday's service date, even with a validity still in the future.
        $this->store->replace(FictionalOperation::snapshot(fetchedAt: '2026-11-15T14:59:00+00:00', operations: [
            FictionalOperation::flight(validUntil: '2026-11-17T00:00:00+09:00'),
        ]), $this->clock->now());

        self::assertSame(OperationBoardState::None, $this->today()->operation->state);
    }

    /**
     * @return iterable<string, array{string, string}> fetchedAt, generatedAt
     */
    public static function futureTimes(): iterable
    {
        yield 'generated in the future' => ['2026-11-15T23:29:30+00:00', '2026-11-16T08:31:01+09:00'];
        yield 'fetched in the future' => ['2026-11-15T23:31:01+00:00', '2026-11-16T08:29:00+09:00'];
    }

    #[DataProvider('futureTimes')]
    public function testDataFromTheFutureIsNotShown(string $fetchedAt, string $generatedAt): void
    {
        $this->store->replace(FictionalOperation::snapshot(fetchedAt: $fetchedAt, operations: [
            FictionalOperation::flight(generatedAt: $generatedAt),
        ]), $this->clock->now());

        self::assertSame(OperationBoardState::None, $this->today()->operation->state);
    }

    public function testInvalidSettingsShowNothing(): void
    {
        $this->save([FictionalOperation::flight()]);

        $board = $this->useCase(policy: new OperationFreshnessPolicy('', '60'))->today(Direction::Departure);

        self::assertSame(OperationBoardState::None, $board->operation->state);
    }

    public function testOtherDaysCarryNoOperationStatus(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Tuesday, '09:00')]);
        $this->save([FictionalOperation::flight()]);

        $board = $this->useCase()->execute(ServiceDate::fromString('2026-11-17'), Direction::Departure);

        self::assertSame(OperationBoardState::Disabled, $board->operation->state);
        self::assertNull($board->flights[0]->operation);
    }

    public function testDisabledReadsNothing(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([FictionalOperation::flight()]);

        $board = $this->useCase(enabled: '')->today(Direction::Departure);

        self::assertSame(OperationBoardState::Disabled, $board->operation->state);
        self::assertNull($board->flights[0]->operation);
    }

    public function testListsOperationsWhenTheTimetableCannotBeShown(): void
    {
        $this->save([FictionalOperation::flight()]);

        $board = $this->today();

        self::assertSame(BoardState::NeverFetched, $board->state);
        self::assertSame(OperationBoardState::Available, $board->operation->state);
        self::assertCount(1, $board->operation->unlinked);
    }

    public function testAReadFailureKeepsTheTimetableAndLogsNoContents(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('find')->willThrowException(new \RuntimeException('ZZ1001 テスト用の自由記述', 5));

        $board = $this->useCase(store: $store)->today(Direction::Departure);

        self::assertSame(BoardState::Published, $board->state);
        self::assertCount(1, $board->flights);
        self::assertSame(OperationBoardState::None, $board->operation->state);
        self::assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        self::assertSame(\RuntimeException::class, $record['context']['exception']);
        self::assertSame(5, $record['context']['code']);
        self::assertStringNotContainsString('ZZ1001', var_export($record, true));
    }

    public function testFreeTextNamingAnAirlineIsOmittedAsAWhole(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([FictionalOperation::flight(freeText: 'テスト用の文', summary: 'テスト用のJALを含む概要')]);

        $operation = $this->today()->flights[0]->operation;

        self::assertSame([], $operation?->freeTexts);
        self::assertTrue($operation->freeTextOmitted);
        self::assertSame(OperationStatus::WeatherCheck, $operation->status);
    }

    public function testFreeTextIsKeptAsItIs(): void
    {
        $this->publishDepartures([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->save([FictionalOperation::flight(freeText: "テスト用の文\n2行目", summary: 'テスト用の概要')]);

        $operation = $this->today()->flights[0]->operation;

        self::assertSame(['テスト用の概要', "テスト用の文\n2行目"], $operation?->freeTexts);
        self::assertFalse($operation->freeTextOmitted);
    }

    /**
     * @param list<FlightOperation> $operations
     */
    private function save(array $operations): void
    {
        $this->store->replace(FictionalOperation::snapshot(operations: $operations), $this->clock->now());
    }

    /**
     * @param list<TimetableEntry> $entries
     */
    private function publishDepartures(array $entries): void
    {
        $this->timetable->store(FictionalTimetable::fetch(Direction::Departure, '2026-11-15T20:00:00Z', $entries));
        $this->publish();
    }

    private function publish(): void
    {
        $this->gate->addVersion(FictionalTimetable::settings('2026-11-09', '2026-11-30'), new \DateTimeImmutable('2026-11-09T00:00:00Z'));
    }

    private function today(): DailyFlightBoard
    {
        return $this->useCase()->today(Direction::Departure);
    }

    private function useCase(string $enabled = '1', ?OperationFreshnessPolicy $policy = null, ?OperationStoreInterface $store = null): GetDailyFlights
    {
        return new GetDailyFlights(
            $this->timetable,
            $this->gate,
            new TimetableFreshnessPolicy('259200', '604800'),
            $this->clock,
            'テスト用の取得元',
            $this->logger,
            new AttachTodayOperations(
                new OperationSwitch($enabled),
                new JudgeOperationSnapshot($policy ?? new OperationFreshnessPolicy('420', '60')),
                $store ?? $this->store,
                new FreeTextPolicy(),
                'テスト用の運航情報の取得元',
                $this->logger,
            ),
            new TimetablePublication(''),
        );
    }
}
