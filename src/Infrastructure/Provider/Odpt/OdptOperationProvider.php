<?php

declare(strict_types=1);

namespace App\Infrastructure\Provider\Odpt;

use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationProviderInterface;
use App\Domain\Flight\Direction;
use Psr\Clock\ClockInterface;

final readonly class OdptOperationProvider implements OperationProviderInterface
{
    public function __construct(
        private OdptOperationClient $client,
        private OdptOperationMapper $mapper,
        private ClockInterface $clock,
    ) {
    }

    public function fetch(Direction $direction): OperationSnapshot
    {
        // Taken before the first attempt, so retries never make the data
        // look newer than it is.
        $requestStartedAt = $this->clock->now();
        $body = $this->client->fetch($direction);

        return $this->mapper->map($direction, $body, $requestStartedAt, $this->clock->now());
    }
}
