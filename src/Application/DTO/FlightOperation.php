<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\AirportCode;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationStatus;

/**
 * Today's information on one flight from or to Tokunoshima
 * (specs/001-flight-operation-status/data-model.md). Actual times and the
 * operating airline are deliberately not held.
 */
final readonly class FlightOperation
{
    private const TIME_PATTERN = '/\A(?:[01]\d|2[0-3]):[0-5]\d\z/';

    /**
     * @param list<FlightNumber> $flightNumbers at least one
     * @param ?AirportCode       $origin        null only for an arrival that does not name it
     * @param ?AirportCode       $destination   null only for a departure that does not name it
     * @param ?OperationStatus   $status        null when the source gave no status
     * @param ?string            $scheduledTime "HH:MM" of the source, not of the timetable
     * @param ?string            $summaryJa     original Japanese free text
     */
    public function __construct(
        public Direction $direction,
        public array $flightNumbers,
        public ?AirportCode $origin,
        public ?AirportCode $destination,
        public ?OperationStatus $status,
        public ?string $scheduledTime,
        public ?string $estimatedTime,
        public ?string $summaryJa,
        public ?string $textJa,
        public \DateTimeImmutable $generatedAt,
        public \DateTimeImmutable $validUntil,
    ) {
        if ([] === $flightNumbers) {
            throw new \InvalidArgumentException('A flight operation needs a flight number.');
        }
        $tokunoshimaSide = Direction::Departure === $direction ? $origin : $destination;
        if ('TKN' !== $tokunoshimaSide?->value) {
            throw new \InvalidArgumentException('A flight operation must be from or to Tokunoshima.');
        }
        foreach ([$scheduledTime, $estimatedTime] as $time) {
            if (null !== $time && 1 !== preg_match(self::TIME_PATTERN, $time)) {
                throw new \InvalidArgumentException('A flight operation time must be HH:MM.');
            }
        }
    }
}
