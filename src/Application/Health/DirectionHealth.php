<?php

declare(strict_types=1);

namespace App\Application\Health;

final readonly class DirectionHealth
{
    /**
     * @param int|null $fetchAgeSeconds seconds since the stored fetch was requested;
     *                                  null when there is none or its time is in the future
     */
    public function __construct(
        public HealthStatus $status,
        public ?int $fetchAgeSeconds,
    ) {
    }
}
