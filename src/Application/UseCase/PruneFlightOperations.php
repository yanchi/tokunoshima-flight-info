<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Port\OperationLockInterface;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\ServiceDate;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes operation status that is not of today in JST (FR-020). It does not
 * depend on any fetch, and runs even while the feature is off.
 */
final readonly class PruneFlightOperations
{
    public function __construct(
        private OperationStoreInterface $store,
        private OperationLockInterface $lock,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false when nothing could be deleted because of a failure
     */
    public function execute(): bool
    {
        try {
            // The date is read inside the lock, after any wait for it.
            $deleted = $this->lock->runExclusively(
                fn (): int => $this->store->prune(ServiceDate::fromInstant($this->clock->now())),
            );
        } catch (\Throwable $e) {
            // Never the message: it may quote the stored flights (FR-018).
            $this->logger->error('Operation status could not be pruned ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);

            return false;
        }

        if ($deleted > 0) {
            $this->logger->info('Old operation status deleted ({count} directions).', ['count' => $deleted]);
        }

        return true;
    }
}
