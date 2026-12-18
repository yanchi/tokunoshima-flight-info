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
     * @param bool $weatherOnly only the counts by weather category, the accuracy
     *                          counts and the stage notes (the weather is the part
     *                          that may have to be stopped alone)
     *
     * @return array<string, int> deleted rows by table
     */
    public function execute(bool $weatherOnly = false): array
    {
        return $weatherOnly ? $this->repository->purgeWeather() : $this->repository->purgeAll();
    }
}
