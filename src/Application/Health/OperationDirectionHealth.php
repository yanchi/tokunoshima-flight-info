<?php

declare(strict_types=1);

namespace App\Application\Health;

final readonly class OperationDirectionHealth
{
    /**
     * @param int|null $fetchAgeSeconds seconds since today's stored fetch was requested;
     *                                  null when there is none or its time is in the future
     */
    public function __construct(
        public OperationHealthStatus $status,
        public ?int $fetchAgeSeconds,
    ) {
    }
}
