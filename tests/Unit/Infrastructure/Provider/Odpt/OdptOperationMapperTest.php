<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Provider\Odpt;

use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationFetchFailed;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\OperationStatus;
use App\Infrastructure\Provider\Odpt\OdptOperationMapper;
use App\Tests\Support\FictionalOdptOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY data (FictionalOdptOperation).
 */
final class OdptOperationMapperTest extends TestCase
{
    private const REQUESTED_AT = '2026-11-15T23:30:00+00:00';

    public function testMapsADeparture(): void
    {
        $snapshot = self::map(Direction::Departure, [FictionalOdptOperation::departure()]);

        self::assertSame('2026-11-16', $snapshot->serviceDate->toString());
        self::assertSame(Direction::Departure, $snapshot->direction);
        self::assertEquals(new \DateTimeImmutable(self::REQUESTED_AT), $snapshot->fetchedAt);
        self::assertCount(1, $snapshot->operations);
        $flight = $snapshot->operations[0];
        self::assertSame(['ZZ1001'], array_map(static fn (FlightNumber $n): string => $n->value, $flight->flightNumbers));
        self::assertSame('TKN', $flight->origin?->value);
        self::assertSame('ZZZ', $flight->destination?->value);
        self::assertSame(OperationStatus::EstimatedDeparture, $flight->status);
        self::assertSame('09:00', $flight->scheduledTime);
        self::assertSame('09:10', $flight->estimatedTime);
        self::assertSame('テスト用の概要', $flight->summaryJa);
        self::assertSame('テスト用の自由記述', $flight->textJa);
        self::assertEquals(new \DateTimeImmutable(FictionalOdptOperation::GENERATED_AT), $flight->generatedAt);
        self::assertEquals(new \DateTimeImmutable(FictionalOdptOperation::VALID_UNTIL), $flight->validUntil);
    }

    public function testMapsAnArrival(): void
    {
        $flight = self::map(Direction::Arrival, [FictionalOdptOperation::arrival()])->operations[0];

        self::assertSame('ZZZ', $flight->origin?->value);
        self::assertSame('TKN', $flight->destination?->value);
        self::assertSame('11:10', $flight->scheduledTime);
        self::assertSame('11:15', $flight->estimatedTime);
    }

    public function testKeepsSeveralFlightNumbers(): void
    {
        $flight = self::map(Direction::Departure, [FictionalOdptOperation::departure(['odpt:flightNumber' => ['ZZ1001', 'ZY2001']])])->operations[0];

        self::assertCount(2, $flight->flightNumbers);
    }

    public function testOptionalPropertiesMayBeAbsent(): void
    {
        $record = FictionalOdptOperation::without(
            FictionalOdptOperation::departure(),
            '@type',
            'odpt:flightStatus',
            'odpt:destinationAirport',
            'odpt:scheduledDepartureTime',
            'odpt:estimatedDepartureTime',
            'odpt:flightInformationSummary',
            'odpt:flightInformationText',
        );

        $flight = self::map(Direction::Departure, [$record])->operations[0];

        self::assertNull($flight->status);
        self::assertNull($flight->destination);
        self::assertNull($flight->scheduledTime);
        self::assertNull($flight->estimatedTime);
        self::assertNull($flight->summaryJa);
        self::assertNull($flight->textJa);
    }

    public function testFreeTextWithoutJapaneseIsDropped(): void
    {
        $flight = self::map(Direction::Departure, [FictionalOdptOperation::departure(['odpt:flightInformationText' => ['en' => 'Test only']])])->operations[0];

        self::assertNull($flight->textJa);
    }

    /**
     * Every row of spec.md 「状態の対応表」, written out apart from the mapper.
     *
     * @return iterable<string, array{string, OperationStatus}>
     */
    public static function statuses(): iterable
    {
        yield 'Cancelled' => ['odpt.FlightStatus:Cancelled', OperationStatus::Cancelled];
        yield 'Delayed' => ['odpt.FlightStatus:Delayed', OperationStatus::Delayed];
        yield 'WeatherCheck' => ['odpt.FlightStatus:WeatherCheck', OperationStatus::WeatherCheck];
        yield 'NewTime' => ['odpt.FlightStatus:NewTime', OperationStatus::NewTime];
        yield 'Indefinite' => ['odpt.FlightStatus:Indefinite', OperationStatus::Indefinite];
        yield 'PostponedTomorrow' => ['odpt.FlightStatus:PostponedTomorrow', OperationStatus::PostponedTomorrow];
        yield 'Diverted' => ['odpt.FlightStatus:Diverted', OperationStatus::Diverted];
        yield 'DestinationChanged' => ['odpt.FlightStatus:DestinationChanged', OperationStatus::DestinationChanged];
        yield 'BadWeather' => ['odpt.FlightStatus:BadWeather', OperationStatus::BadWeather];
        yield 'Adjusting' => ['odpt.FlightStatus:Adjusting', OperationStatus::Adjusting];
        yield 'LateArrival' => ['odpt.FlightStatus:LateArrival', OperationStatus::LateArrival];
        yield 'Maintenance' => ['odpt.FlightStatus:Maintenance', OperationStatus::Maintenance];
        yield 'ExtraFlight' => ['odpt.FlightStatus:ExtraFlight', OperationStatus::ExtraFlight];
        yield 'OnTime' => ['odpt.FlightStatus:OnTime', OperationStatus::OnTime];
        yield 'EstimatedDeparture' => ['odpt.FlightStatus:EstimatedDeparture', OperationStatus::EstimatedDeparture];
        yield 'EstimatedArrival' => ['odpt.FlightStatus:EstimatedArrival', OperationStatus::EstimatedArrival];
        yield 'CheckIn' => ['odpt.FlightStatus:CheckIn', OperationStatus::CheckIn];
        yield 'StopCheckIn' => ['odpt.FlightStatus:StopCheckIn', OperationStatus::StopCheckIn];
        yield 'CheckInClose' => ['odpt.FlightStatus:CheckInClose', OperationStatus::CheckInClose];
        yield 'NowBoarding' => ['odpt.FlightStatus:NowBoarding', OperationStatus::NowBoarding];
        yield 'FinalCall' => ['odpt.FlightStatus:FinalCall', OperationStatus::FinalCall];
        yield 'BoardingComplete' => ['odpt.FlightStatus:BoardingComplete', OperationStatus::BoardingComplete];
        yield 'LeftGate' => ['odpt.FlightStatus:LeftGate', OperationStatus::LeftGate];
        yield 'Takeoff' => ['odpt.FlightStatus:Takeoff', OperationStatus::Takeoff];
        yield 'InAir' => ['odpt.FlightStatus:InAir', OperationStatus::InAir];
        yield 'Departed' => ['odpt.FlightStatus:Departed', OperationStatus::Departed];
        yield 'Landed' => ['odpt.FlightStatus:Landed', OperationStatus::Landed];
        yield 'Arrived' => ['odpt.FlightStatus:Arrived', OperationStatus::Arrived];
        yield 'BaggageAvailable' => ['odpt.FlightStatus:BaggageAvailable', OperationStatus::BaggageAvailable];
        yield 'Other' => ['odpt.FlightStatus:Other', OperationStatus::Other];
        yield 'Unknown' => ['odpt.FlightStatus:Unknown', OperationStatus::Unrecognised];
        yield 'Yesterday' => ['odpt.FlightStatus:Yesterday', OperationStatus::Unrecognised];
        yield 'a new value' => ['odpt.FlightStatus:SomethingNew', OperationStatus::Unrecognised];
        yield 'without the prefix' => ['Cancelled', OperationStatus::Unrecognised];
    }

    #[DataProvider('statuses')]
    public function testMapsStatusValues(string $value, OperationStatus $expected): void
    {
        $flight = self::map(Direction::Departure, [FictionalOdptOperation::departure(['odpt:flightStatus' => $value])])->operations[0];

        self::assertSame($expected, $flight->status);
    }

    public function testEveryStatusCaseHasARow(): void
    {
        $covered = array_unique(array_column([...self::statuses()], 1), \SORT_REGULAR);

        self::assertCount(\count(OperationStatus::cases()), $covered);
    }

    public function testAnArrivalElsewhereFails(): void
    {
        $this->expectException(OperationFetchFailed::class);
        $this->expectExceptionMessage('odpt:arrivalAirport');

        self::map(Direction::Arrival, [FictionalOdptOperation::arrival(['odpt:arrivalAirport' => 'odpt.Airport:ZZZ'])]);
    }

    public function testAnEmptyResponseGivesAnEmptySnapshot(): void
    {
        self::assertSame([], self::map(Direction::Departure, [])->operations);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidBodies(): iterable
    {
        $record = FictionalOdptOperation::departure();

        yield 'not a list' => [['secret' => 'SECRET'], 'not a JSON array'];
        yield 'record not an object' => [['SECRET'], 'record 0 is not an object'];
        yield 'wrong type' => [[['@type' => 'SECRET'] + $record], '@type'];
        yield 'wrong operator' => [[['odpt:operator' => 'SECRET'] + $record], 'odpt:operator'];
        yield 'no flight number' => [[FictionalOdptOperation::without($record, 'odpt:flightNumber')], 'odpt:flightNumber'];
        yield 'empty flight numbers' => [[['odpt:flightNumber' => []] + $record], 'odpt:flightNumber'];
        yield 'bad flight number' => [[['odpt:flightNumber' => ['SECRET']] + $record], 'odpt:flightNumber'];
        yield 'not from Tokunoshima' => [[['odpt:departureAirport' => 'odpt.Airport:ZZZ'] + $record], 'odpt:departureAirport'];
        yield 'no Tokunoshima side' => [[FictionalOdptOperation::without($record, 'odpt:departureAirport')], 'odpt:departureAirport'];
        yield 'bad other airport' => [[['odpt:destinationAirport' => 'SECRET'] + $record], 'odpt:destinationAirport'];
        yield 'status not a string' => [[['odpt:flightStatus' => ['SECRET']] + $record], 'odpt:flightStatus'];
        yield 'bad scheduled time' => [[['odpt:scheduledDepartureTime' => '9:00'] + $record], 'odpt:scheduledDepartureTime'];
        yield 'bad estimated time' => [[['odpt:estimatedDepartureTime' => '24:00'] + $record], 'odpt:estimatedDepartureTime'];
        yield 'free text not an object' => [[['odpt:flightInformationText' => 'SECRET'] + $record], 'odpt:flightInformationText'];
        yield 'no dc:date' => [[FictionalOdptOperation::without($record, 'dc:date')], 'dc:date'];
        yield 'no dct:valid' => [[FictionalOdptOperation::without($record, 'dct:valid')], 'dct:valid'];
        yield 'dc:date without offset' => [[['dc:date' => '2026-11-16T08:29:00'] + $record], 'dc:date'];
        yield 'overflowing date' => [[['dct:valid' => '2026-11-31T08:29:00+09:00'] + $record], 'dct:valid'];
        yield 'dc:date of another day' => [[['dc:date' => '2026-11-15T23:59:00+09:00'] + $record], 'another day'];
        yield 'dc:date in the future' => [[['dc:date' => '2026-11-16T08:32:00+09:00'] + $record], 'in the future'];
        yield 'one bad record among good ones' => [[$record, ['odpt:operator' => 'SECRET'] + $record], 'record 1'];
    }

    #[DataProvider('invalidBodies')]
    public function testOneInvalidRecordFailsTheDirectionWithoutQuotingValues(mixed $body, string $reason): void
    {
        try {
            self::map(Direction::Departure, $body);
            self::fail('Expected OperationFetchFailed.');
        } catch (OperationFetchFailed $e) {
            self::assertTrue($e->invalidResponse);
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertStringNotContainsString('SECRET', $e->getMessage());
            self::assertStringNotContainsString('ZZ1001', $e->getMessage());
        }
    }

    private static function map(Direction $direction, mixed $body): OperationSnapshot
    {
        $at = new \DateTimeImmutable(self::REQUESTED_AT);

        return new OdptOperationMapper(new OperationFreshnessPolicy('420', '60'))->map($direction, $body, $at, $at);
    }
}
