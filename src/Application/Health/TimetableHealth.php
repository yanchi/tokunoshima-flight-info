<?php

declare(strict_types=1);

namespace App\Application\Health;

final readonly class TimetableHealth
{
    /**
     * @param array<string, DirectionHealth> $directions keyed by direction value;
     *                                                   empty when nothing is published or read
     */
    public function __construct(
        public HealthStatus $status,
        public array $directions = [],
    ) {
    }
}
