<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Port\OperationLockInterface;
use App\Application\Port\OperationStoreInterface;
use App\Application\Port\TimetableDataPurgerInterface;
use App\Application\Port\TimetableLockInterface;
use App\Application\Purge\PurgeReport;

/**
 * Deletes every stored timetable, gate row and operation status when the
 * licence ends (docs/data-source-verification.md §2 「許諾終了時の削除」,
 * FR-022). Takes the timetable lock and then the operation lock, so it never
 * runs while a sync or a gate command writes. Stopping the syncs first (cron,
 * ODPT_CONSUMER_KEY) is the operator's procedure; this does not store any
 * state that would stop them.
 */
final readonly class PurgeTimetableData
{
    public function __construct(
        private TimetableDataPurgerInterface $purger,
        private TimetableLockInterface $lock,
        private OperationStoreInterface $operationStore,
        private OperationLockInterface $operationLock,
    ) {
    }

    /**
     * A failure of one deletion does not stop the other; both are reported.
     *
     * @throws \App\Application\Port\TimetableLockUnavailable when a sync or another command holds the lock
     */
    public function execute(): PurgeReport
    {
        return $this->lock->runExclusively(function (): PurgeReport {
            $timetable = $timetableFailure = $operationRows = $operationFailure = null;

            try {
                $timetable = $this->purger->purgeAll();
            } catch (\Throwable $e) {
                $timetableFailure = $e;
            }

            try {
                $operationRows = $this->operationLock->runExclusively(fn (): array => $this->operationStore->purgeAll());
            } catch (\Throwable $e) {
                $operationFailure = $e;
            }

            return new PurgeReport($timetable, $timetableFailure, $operationRows, $operationFailure);
        });
    }
}
