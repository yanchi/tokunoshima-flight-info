<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\AirportCode;
use App\Domain\Flight\FlightNumber;

/**
 * An operation record that is on no timetable row (FR-010).
 */
final readonly class UnlinkedOperationRow
{
    /**
     * @param list<FlightNumber> $flightNumbers at least one
     * @param ?AirportCode       $origin        null when the source does not name it
     * @param ?AirportCode       $destination   null when the source does not name it
     */
    public function __construct(
        public array $flightNumbers,
        public ?AirportCode $origin,
        public ?AirportCode $destination,
        public RowOperation $operation,
    ) {
    }
}
