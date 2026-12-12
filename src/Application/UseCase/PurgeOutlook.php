<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Port\OutlookRepositoryInterface;

/**
 * Deletes every stored count (specs/002-cancellation-outlook FR-009). It runs
 * whether the feature is on or not.
 */
final readonly class PurgeOutlook
{
    public function __construct(private OutlookRepositoryInterface $repository)
    {
    }

    /**
     * @return array<string, int> deleted rows by table
     */
    public function execute(): array
    {
        return $this->repository->purgeAll();
    }
}
