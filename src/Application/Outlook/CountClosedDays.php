<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\Port\OperationStoreInterface;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\WeatherCategory;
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
        private ?DayWeatherCategorizer $weather = null,
        private ?DailyRecordSwitch $dailyRecord = null,
        private ?AccuracySwitch $accuracy = null,
    ) {
    }

    /**
     * Fetches the weather of the days that may be counted, BEFORE the lock is
     * taken: a request to another service never runs under it. With nothing to
     * count (the usual case: a finished day is there for one run a day) it
     * makes no request. Never throws.
     *
     * @return array<string, WeatherCategory> "YYYY-MM-DD" (JST) => category
     */
    public function prepareWeather(): array
    {
        if (null === $this->weather || !$this->weather->isActive() || !$this->switch->isEnabled() || $this->definition->isEmpty()) {
            return [];
        }

        try {
            $today = ServiceDate::fromInstant($this->clock->now());
            if ([] === $this->store->findClosedSnapshots($today)) {
                return [];
            }

            // Yesterday and the day before: the days that can be counted now.
            return $this->weather->categories(2, 0);
        } catch (\Throwable $e) {
            $this->logger->error('The weather for finished days could not be prepared ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);

            return [];
        }
    }

    /**
     * @param array<string, WeatherCategory> $weatherByDay from prepareWeather()
     *
     * @return bool false when a failure stopped the counting
     */
    public function execute(array $weatherByDay = []): bool
    {
        $today = ServiceDate::fromInstant($this->clock->now());
        $counted = true;

        if ($this->switch->isEnabled() && !$this->definition->isEmpty()) {
            try {
                $this->count($today, $weatherByDay);
            } catch (\Throwable $e) {
                // Never the message: it may quote the stored flights (FR-018).
                $this->logger->error('Finished days could not be counted ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);
                $counted = false;
            }
        }

        // After the counting, not before: a note is used by the counting. And
        // whether or not anything was counted, and while the feature is off,
        // so that no note outlives its day (specs/004 FR-002).
        $this->deleteOldNotes($today);

        return $counted;
    }

    /**
     * Never throws, and its result never changes the result of the counting.
     */
    private function deleteOldNotes(ServiceDate $today): void
    {
        try {
            if ($this->repository->hasStageNotesBefore($today)) {
                $this->repository->deleteStageNotesBefore($today);
            }
        } catch (\Throwable $e) {
            // The class and the code only.
            $this->logger->error('Old stage notes could not be deleted ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);
        }
    }

    /**
     * @param array<string, WeatherCategory> $weatherByDay
     */
    private function count(ServiceDate $today, array $weatherByDay): void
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
        $withoutWeather = 0;
        foreach ($byDay as [$day, $outcomes]) {
            $category = $weatherByDay[$day->toString()] ?? null;
            $scheme = $this->weather?->fingerprint();
            $dayCategory = null === $category || null === $scheme ? null : new DayCategory($category, $scheme);
            if ($this->repository->addDay($day, $outcomes, $dayCategory, true === $this->dailyRecord?->isEnabled(), true === $this->accuracy?->isEnabled())) {
                $counted += \count($outcomes);
                if (null === $category && true === $this->weather?->isActive()) {
                    ++$withoutWeather;
                }
            }
        }

        if ($counted > 0 || [] !== $skipped) {
            // Counts and the kinds of reasons only.
            $this->logger->info('Finished days counted ({counted} directions) or left out ({skipped}); {withoutWeather} days had no weather category.', ['counted' => $counted, 'skipped' => json_encode($skipped, \JSON_THROW_ON_ERROR), 'withoutWeather' => $withoutWeather]);
        }
    }
}
