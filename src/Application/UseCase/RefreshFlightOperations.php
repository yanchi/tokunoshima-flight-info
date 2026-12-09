<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\FlightOperation;
use App\Application\DTO\OperationAttempt;
use App\Application\DTO\OperationAttemptResult;
use App\Application\DTO\OperationSnapshot;
use App\Application\Operation\FreeTextPolicy;
use App\Application\Operation\NotifyOperationAlerts;
use App\Application\Operation\OperationSwitch;
use App\Application\Port\OperationFetchFailed;
use App\Application\Port\OperationLockInterface;
use App\Application\Port\OperationProviderInterface;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationFreshnessPolicy;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes past days, then fetches and replaces each direction on its own
 * (FR-015, FR-017). A failed or empty fetch leaves the stored data as it was
 * (FR-013); its expiry then takes it off the pages.
 *
 * Log lines carry the direction, the result, counts, exception classes with
 * their codes and the provider's fixed failure reasons: never flight numbers,
 * statuses, times or free text (FR-018).
 */
final readonly class RefreshFlightOperations
{
    public function __construct(
        private OperationSwitch $switch,
        private OperationFreshnessPolicy $freshnessPolicy,
        private OperationProviderInterface $provider,
        private OperationStoreInterface $store,
        private OperationLockInterface $lock,
        private PruneFlightOperations $prune,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private FreeTextPolicy $freeTextPolicy,
        private NotifyOperationAlerts $alerts,
    ) {
    }

    public function execute(): OperationRefreshReport
    {
        if (!$this->switch->isEnabled()) {
            return new OperationRefreshReport(false);
        }

        $pruneFailed = !$this->prune->execute();

        if (!$this->freshnessPolicy->isValid()) {
            $this->logger->error('Operation status settings are invalid; nothing is fetched.');
            // So that the last "ok" record does not stay as the latest one.
            foreach (Direction::cases() as $direction) {
                $this->record($direction, OperationAttemptResult::Failed, reason: 'settings are invalid');
            }

            return new OperationRefreshReport(true, Direction::cases(), $pruneFailed);
        }

        $notSaved = [];
        $saved = [];
        foreach (Direction::cases() as $direction) {
            if (!$this->refresh($direction, $saved)) {
                $notSaved[] = $direction;
            }
        }

        // After both directions are stored: a mail waits for the mail server,
        // and must not hold back the other direction's fetch (CLAUDE.md §8).
        foreach ($saved as $snapshot) {
            $this->alert($snapshot);
        }

        return new OperationRefreshReport(true, $notSaved, $pruneFailed);
    }

    /**
     * @param list<OperationSnapshot> $saved receives the snapshot when it was stored
     *
     * @return bool false when the direction got no new data because of a
     *              failure or an empty response
     */
    private function refresh(Direction $direction, array &$saved): bool
    {
        $context = ['direction' => $direction->value];

        try {
            $snapshot = $this->provider->fetch($direction);
        } catch (OperationFetchFailed $e) {
            $this->logger->error('Operation status fetch failed: {reason}', $context + ['reason' => $e->getMessage()]);
            $this->record($direction, $e->invalidResponse ? OperationAttemptResult::Invalid : OperationAttemptResult::Failed, reason: $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            // The class only: an unexpected message may quote anything.
            $this->logger->error('Operation status fetch failed ({exception}, code {code}).', $context + ['exception' => $e::class, 'code' => $e->getCode()]);
            $this->record($direction, OperationAttemptResult::Failed, reason: $e::class);

            return false;
        }

        if ([] === $snapshot->operations) {
            // Not read as "all cancelled" or "no flights".
            $this->logger->warning('Operation status response was empty; the stored data is kept.', $context);
            $this->record($direction, OperationAttemptResult::Empty);

            return false;
        }

        $count = \count($snapshot->operations);
        try {
            $replaced = $this->lock->runExclusively(fn (): bool => $this->store->replace($snapshot, $this->clock->now()));
        } catch (\Throwable $e) {
            $this->logger->error('Operation status save failed ({exception}, code {code}).', $context + ['exception' => $e::class, 'code' => $e->getCode()]);
            $this->record($direction, OperationAttemptResult::Failed, reason: $e::class);

            return false;
        }

        if (!$replaced) {
            // A later fetch is already stored, and so is its record.
            $this->logger->info('Operation status not replaced: the stored fetch started later.', $context);

            return true;
        }

        $this->logger->info('Operation status saved ({count} flights).', $context + ['count' => $count]);
        // Only the number is kept, never the text (FR-009).
        $omitted = \count(array_filter(
            $snapshot->operations,
            fn (FlightOperation $operation): bool => !$this->freeTextPolicy->allows($operation->summaryJa, $operation->textJa),
        ));
        $this->record($direction, OperationAttemptResult::Ok, $count, omittedFreeText: $omitted);
        $saved[] = $snapshot;

        return true;
    }

    private function alert(OperationSnapshot $snapshot): void
    {
        try {
            $this->alerts->execute($snapshot);
        } catch (\Throwable $e) {
            // The data is saved: a failed alert never fails the fetch (FR-028).
            $this->logger->error('Operation alert failed ({exception}, code {code}).', ['direction' => $snapshot->direction->value, 'exception' => $e::class, 'code' => $e->getCode()]);
        }
    }

    private function record(Direction $direction, OperationAttemptResult $result, int $count = 0, ?string $reason = null, int $omittedFreeText = 0): void
    {
        try {
            $this->lock->runExclusively(function () use ($direction, $result, $count, $reason, $omittedFreeText): void {
                $this->store->saveAttempt(new OperationAttempt($direction, $this->clock->now(), $result, $count, $reason, $omittedFreeText));
            });
        } catch (\Throwable $e) {
            $this->logger->error('Operation fetch record could not be saved ({exception}, code {code}).', ['direction' => $direction->value, 'exception' => $e::class, 'code' => $e->getCode()]);
        }
    }
}
