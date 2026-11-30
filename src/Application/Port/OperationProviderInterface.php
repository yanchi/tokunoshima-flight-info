<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\Direction;

/**
 * Fetches today's departure or arrival information of Tokunoshima flights.
 */
interface OperationProviderInterface
{
    /**
     * @throws OperationFetchFailed when the fetch fails or any record is invalid
     */
    public function fetch(Direction $direction): OperationSnapshot;
}
