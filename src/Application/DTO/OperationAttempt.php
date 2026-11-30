<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;

/**
 * Outcome of the latest fetch of one direction. It holds no flight data
 * (FR-018): the reason names a record position and a field, never a value.
 */
final readonly class OperationAttempt
{
    public function __construct(
        public Direction $direction,
        public \DateTimeImmutable $finishedAt,
        public OperationAttemptResult $result,
        public int $count = 0,
        public ?string $reason = null,
        public int $omittedFreeText = 0,
    ) {
    }
}
