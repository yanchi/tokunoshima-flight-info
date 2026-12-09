<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;

/**
 * What the operator is told: the day, the direction and how many flights have
 * each alerting status. It holds no flight number, time or free text (FR-028):
 * a mail stays outside the deletion of the day's data (FR-020).
 */
final readonly class OperationAlert
{
    /**
     * @param \DateTimeImmutable $observedAt when the fetch that showed the statuses started
     * @param array<string, int> $counts     status value => number of flights (at least one entry)
     */
    public function __construct(
        public ServiceDate $serviceDate,
        public Direction $direction,
        public \DateTimeImmutable $observedAt,
        public array $counts,
    ) {
        if ([] === $counts) {
            throw new \InvalidArgumentException('An operation alert needs at least one status.');
        }
    }
}
