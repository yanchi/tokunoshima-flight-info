<?php

declare(strict_types=1);

namespace App\Application\Health;

final readonly class OperationHealth
{
    /**
     * @param array<string, OperationDirectionHealth> $directions keyed by direction value;
     *                                                            empty while switched off
     */
    public function __construct(
        public OperationHealthStatus $status,
        public array $directions = [],
    ) {
    }
}
