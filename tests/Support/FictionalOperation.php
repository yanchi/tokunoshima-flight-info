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
    public static function flight(
        Direction $direction = Direction::Departure,
        string $flightNumber = 'ZZ1001',
        ?OperationStatus $status = OperationStatus::WeatherCheck,
        string $freeText = 'テスト用の自由記述',
    ): FlightOperation {
        $departure = Direction::Departure === $direction;

        return new FlightOperation(
            $direction,
            [FlightNumber::fromString($flightNumber)],
            AirportCode::fromString($departure ? 'TKN' : 'ZZZ'),
            AirportCode::fromString($departure ? 'ZZZ' : 'TKN'),
            $status,
            '09:00',
            '09:10',
            null,
            $freeText,
            new \DateTimeImmutable('2026-11-16T08:29:00+09:00'),
            new \DateTimeImmutable('2026-11-16T08:36:00+09:00'),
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
