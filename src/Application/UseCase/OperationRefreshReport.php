<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Flight\Direction;

final readonly class OperationRefreshReport
{
    /**
     * @param list<Direction> $notSaved directions without new data from this run
     */
    public function __construct(
        public bool $enabled,
        public array $notSaved = [],
        public bool $pruneFailed = false,
    ) {
    }

    public function isSuccessful(): bool
    {
        return [] === $this->notSaved && !$this->pruneFailed;
    }
}
