<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\FlightOperation;
use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\AirportCode;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;

/**
 * TEST ONLY. Fictional mapped operation status.
 */
final class FictionalOperation
{
    /**
     * @param ?string      $otherAirport      the airport that is not Tokunoshima; null when the source omits it
     * @param list<string> $moreFlightNumbers code share numbers after the first
     */
    public static function flight(
        Direction $direction = Direction::Departure,
        string $flightNumber = 'ZZ1001',
        ?OperationStatus $status = OperationStatus::WeatherCheck,
        ?string $freeText = 'テスト用の自由記述',
        ?string $summary = null,
        ?string $otherAirport = 'ZZZ',
        array $moreFlightNumbers = [],
        ?string $scheduledTime = '09:00',
        ?string $estimatedTime = '09:10',
        string $generatedAt = '2026-11-16T08:29:00+09:00',
        string $validUntil = '2026-11-16T08:36:00+09:00',
    ): FlightOperation {
        $departure = Direction::Departure === $direction;
        $tokunoshima = AirportCode::fromString('TKN');
        $other = null === $otherAirport ? null : AirportCode::fromString($otherAirport);

        return new FlightOperation(
            $direction,
            array_map(FlightNumber::fromString(...), [$flightNumber, ...$moreFlightNumbers]),
            $departure ? $tokunoshima : $other,
            $departure ? $other : $tokunoshima,
            $status,
            $scheduledTime,
            $estimatedTime,
            $summary,
            $freeText,
            new \DateTimeImmutable($generatedAt),
            new \DateTimeImmutable($validUntil),
        );
    }

    /**
     * @param ?list<FlightOperation> $operations
     */
    public static function snapshot(
        Direction $direction = Direction::Departure,
        string $fetchedAt = '2026-11-15T23:29:30+00:00',
        ?array $operations = null,
    ): OperationSnapshot {
        $fetched = new \DateTimeImmutable($fetchedAt);

        return new OperationSnapshot(
            ServiceDate::fromInstant($fetched),
            $direction,
            $fetched,
            $operations ?? [self::flight($direction)],
        );
    }
}
