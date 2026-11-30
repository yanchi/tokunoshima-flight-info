<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\AirportCode;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\FlightStatus;

/**
 * One line of the departure or arrival board.
 *
 * The time is the departure time on the departure board and the arrival
 * time on the arrival board. It is the timetable's time; the times of the
 * operation data are kept apart in $operation and never replace it.
 */
final readonly class FlightRow
{
    public function __construct(
        public FlightNumber $flightNumber,
        public AirportCode $origin,
        public AirportCode $destination,
        public \DateTimeImmutable $scheduledAt,
        public FlightStatus $status,
        public ?RowOperation $operation = null,
    ) {
    }

    public function withOperation(RowOperation $operation): self
    {
        return new self($this->flightNumber, $this->origin, $this->destination, $this->scheduledAt, $this->status, $operation);
    }
}
