<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;

/**
 * Everything one fetch returned for one direction. It replaces the stored
 * one; no history is kept (FR-021).
 */
final readonly class OperationSnapshot
{
    /**
     * @param ServiceDate           $serviceDate JST date when the fetch started
     * @param \DateTimeImmutable    $fetchedAt   when the first request started
     * @param list<FlightOperation> $operations  empty when the source returned nothing
     */
    public function __construct(
        public ServiceDate $serviceDate,
        public Direction $direction,
        public \DateTimeImmutable $fetchedAt,
        public array $operations,
    ) {
    }
}
