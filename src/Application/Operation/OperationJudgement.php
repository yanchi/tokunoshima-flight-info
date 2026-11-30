<?php

declare(strict_types=1);

namespace App\Application\Operation;

use App\Application\DTO\OperationBoardState;

/**
 * Whether one direction's stored status may be shown now.
 */
final readonly class OperationJudgement
{
    /**
     * @param ?\DateTimeImmutable $generatedAt the oldest dc:date; set only while available
     * @param ?\DateTimeImmutable $expiresAt   the earliest expiry; set only while available
     */
    public function __construct(
        public OperationBoardState $state,
        public ?\DateTimeImmutable $generatedAt = null,
        public ?\DateTimeImmutable $expiresAt = null,
    ) {
    }
}
