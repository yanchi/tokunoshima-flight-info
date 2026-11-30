<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationProviderInterface;
use App\Domain\Flight\Direction;

/**
 * TEST ONLY. Returns or throws what was prepared per direction.
 */
final class StubOperationProvider implements OperationProviderInterface
{
    /** @var list<Direction> */
    public array $requested = [];

    /**
     * @param array<string, OperationSnapshot|\Throwable> $results keyed by direction value
     */
    public function __construct(private array $results)
    {
    }

    public function fetch(Direction $direction): OperationSnapshot
    {
        $this->requested[] = $direction;
        $result = $this->results[$direction->value];

        return $result instanceof \Throwable ? throw $result : $result;
    }
}
