<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use App\Application\DTO\DayOutcome;
use App\Application\Port\OperationStoreInterface;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Called by PruneFlightOperations, inside its lock and just before the days
 * that are over are deleted, whichever command (sync or prune) runs it:
 * adds each finished day to the counts (specs/002-cancellation-outlook
 * FR-005). It does nothing while the feature is off or while no cancellation
 * is defined, and it never throws, so the deletion goes on whatever happens
 * here (FR-014).
 *
 * The caller holds the operation lock, so that a sync cannot replace the
 * snapshots while they are read.
 */
final readonly class CountClosedDays
{
    public function __construct(
        private OutlookSwitch $switch,
        private CancellationDefinition $definition,
        private OperationStoreInterface $store,
        private OutlookRepositoryInterface $repository,
        private DayOutcomeCounter $counter,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false when a failure stopped the counting
     */
    public function execute(): bool
    {
        if (!$this->switch->isEnabled() || $this->definition->isEmpty()) {
            return true;
        }

        try {
            $this->count(ServiceDate::fromInstant($this->clock->now()));
        } catch (\Throwable $e) {
            // Never the message: it may quote the stored flights (FR-018).
            $this->logger->error('Finished days could not be counted ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);

            return false;
        }

        return true;
    }

    private function count(ServiceDate $today): void
    {
        $lastCounted = $this->repository->progress()->lastCountedDate;

        /** @var array<string, array{ServiceDate, non-empty-list<DayOutcome>}> $byDay */
        $byDay = [];
        /** @var array<string, int> $skipped reason => directions */
        $skipped = [];
        foreach ($this->store->findClosedSnapshots($today) as $snapshot) {
            if (null !== $lastCounted && $snapshot->serviceDate->compareTo($lastCounted) <= 0) {
                continue;
            }
            $outcome = $this->counter->count($snapshot, $today, $this->definition);
            if ($outcome instanceof SkipReason) {
                $skipped[$outcome->value] = ($skipped[$outcome->value] ?? 0) + 1;
                continue;
            }
            $key = $snapshot->serviceDate->toString();
            $byDay[$key] = [$snapshot->serviceDate, [...($byDay[$key][1] ?? []), $outcome]];
        }

        ksort($byDay);
        $counted = 0;
        foreach ($byDay as [$day, $outcomes]) {
            if ($this->repository->addDay($day, $outcomes)) {
                $counted += \count($outcomes);
            }
        }

        if ($counted > 0 || [] !== $skipped) {
            // Counts and the kinds of reasons only.
            $this->logger->info('Finished days counted ({counted} directions) or left out ({skipped}).', ['counted' => $counted, 'skipped' => json_encode($skipped, \JSON_THROW_ON_ERROR)]);
        }
    }
}
