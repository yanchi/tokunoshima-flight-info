<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\DTO\DayOutcome;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\SkipReason;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Tests\Support\FictionalOperation;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY data. The snapshot is of 2026-11-15 (JST).
 */
final class DayOutcomeCounterTest extends TestCase
{
    // 23:30 JST on 2026-11-15, after the last flight (21:00).
    private const LATE = '2026-11-15T14:30:00+00:00';
    private const TODAY = '2026-11-16';

    public function testCountsFlightsAndCancellations(): void
    {
        $outcome = $this->countDay([
            FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00'),
            FictionalOperation::flight(flightNumber: 'ZZ1002', status: OperationStatus::OnTime, scheduledTime: '12:00'),
            FictionalOperation::flight(flightNumber: 'ZZ1003', status: null, scheduledTime: '21:00'),
        ]);

        self::assertSame(3, $outcome instanceof DayOutcome ? $outcome->scheduledFlights : null);
        self::assertInstanceOf(DayOutcome::class, $outcome);
        self::assertSame(1, $outcome->cancelledFlights);
    }

    public function testCodeShareNumbersAreOneFlight(): void
    {
        $outcome = $this->countDay([FictionalOperation::flight(moreFlightNumbers: ['ZZ2001', 'ZZ3001'], scheduledTime: '10:00')]);

        self::assertSame(1, $outcome instanceof DayOutcome ? $outcome->scheduledFlights : null);
    }

    public function testNothingIsCountedWithoutADefinition(): void
    {
        self::assertSame(SkipReason::NoDefinition, $this->countDay([FictionalOperation::flight()], definition: ''));
    }

    public function testADayThatIsNotOverIsNotCounted(): void
    {
        self::assertSame(SkipReason::NotOver, $this->countDay([FictionalOperation::flight()], today: '2026-11-15'));
    }

    public function testAnEmptyResponseIsNotCounted(): void
    {
        self::assertSame(SkipReason::NoFlights, $this->countDay([]));
    }

    public function testStoppedBeforeTheLastFlightIsNotCounted(): void
    {
        // 19:00 JST, the last flight is due at 21:00.
        $outcome = $this->countDay([FictionalOperation::flight(scheduledTime: '21:00')], fetchedAt: '2026-11-15T10:00:00+00:00');

        self::assertSame(SkipReason::FetchStoppedEarly, $outcome);
    }

    public function testFetchedExactlyWhenTheLastFlightWasDueIsCounted(): void
    {
        $outcome = $this->countDay([FictionalOperation::flight(scheduledTime: '21:00')], fetchedAt: '2026-11-15T12:00:00+00:00');

        self::assertSame(1, $outcome instanceof DayOutcome ? $outcome->scheduledFlights : null);
    }

    public function testFlightsWithoutATimeAreLeftOutOfTheTimeCheckButStillCounted(): void
    {
        $outcome = $this->countDay([
            FictionalOperation::flight(scheduledTime: null),
            FictionalOperation::flight(flightNumber: 'ZZ1002', scheduledTime: '10:00'),
        ]);

        self::assertSame(2, $outcome instanceof DayOutcome ? $outcome->scheduledFlights : null);
    }

    public function testWithNoTimeAtAllTheLastStateCannotBeProven(): void
    {
        self::assertSame(SkipReason::NoScheduledTime, $this->countDay([FictionalOperation::flight(scheduledTime: null)]));
    }

    public function testEachDirectionIsJudgedOnItsOwn(): void
    {
        $arrival = $this->countDay([FictionalOperation::flight(Direction::Arrival, scheduledTime: '10:00')], Direction::Arrival);

        self::assertSame(Direction::Arrival, $arrival instanceof DayOutcome ? $arrival->direction : null);
    }

    /**
     * @param list<\App\Application\DTO\FlightOperation> $operations
     */
    private function countDay(array $operations, Direction $direction = Direction::Departure, string $definition = 'cancelled', string $today = self::TODAY, string $fetchedAt = self::LATE): DayOutcome|SkipReason
    {
        return new DayOutcomeCounter()->count(
            FictionalOperation::snapshot($direction, $fetchedAt, $operations),
            ServiceDate::fromString($today),
            new CancellationDefinition($definition),
        );
    }
}
