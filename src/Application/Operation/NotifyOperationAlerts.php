<?php

declare(strict_types=1);

namespace App\Application\Operation;

use App\Application\DTO\OperationAlert;
use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationAlertNotifierInterface;
use App\Application\Port\OperationAlertNotSent;
use App\Application\Port\OperationLockInterface;
use App\Application\Port\OperationStoreInterface;
use Psr\Log\LoggerInterface;

/**
 * Mails the operator when a fetch shows more flights with an alerting status
 * than the operator was already told about for that day and direction
 * (FR-028). One flight with a status is mailed once; a second one is mailed
 * again. The count told is kept in the day's operation database, so a new day
 * (or a rebuilt container) starts again.
 *
 * A mail that cannot be sent never makes the fetch fail: it is logged by
 * class and tried again at the next fetch, because the count told is saved
 * only after a send. Log lines carry the direction and counts, never flight
 * numbers, statuses or addresses (FR-018).
 */
final readonly class NotifyOperationAlerts
{
    public function __construct(
        private OperationAlertSwitch $switch,
        private OperationAlertPolicy $policy,
        private OperationAlertNotifierInterface $notifier,
        private OperationStoreInterface $store,
        private OperationLockInterface $lock,
        private LoggerInterface $logger,
    ) {
    }

    public function execute(OperationSnapshot $snapshot): void
    {
        if (!$this->switch->isEnabled()) {
            return;
        }

        $counts = $this->policy->count($snapshot);
        if ([] === $counts) {
            return;
        }

        $context = ['direction' => $snapshot->direction->value];
        if (!$this->notifier->isConfigured()) {
            $this->logger->warning('Operation alerts are enabled but the mail is not configured.', $context);

            return;
        }

        $told = $this->store->findAlertedCounts($snapshot->direction, $snapshot->serviceDate);
        $raised = [];
        foreach ($counts as $status => $number) {
            if ($number > ($told[$status] ?? 0)) {
                $raised[$status] = $number;
            }
        }
        if ([] === $raised) {
            return;
        }

        try {
            $this->notifier->notify(new OperationAlert($snapshot->serviceDate, $snapshot->direction, $snapshot->fetchedAt, $raised));
        } catch (OperationAlertNotSent) {
            $this->logger->error('Operation alert was not sent; it is tried again at the next fetch.', $context);

            return;
        }

        $this->logger->info('Operation alert sent ({statuses} statuses).', $context + ['statuses' => \count($raised)]);

        try {
            $this->lock->runExclusively(fn () => $this->store->saveAlertedCounts($snapshot->direction, $snapshot->serviceDate, $raised));
        } catch (\Throwable $e) {
            // The class only. The same alert may be mailed again at the next fetch.
            $this->logger->error('Operation alert record could not be saved ({exception}, code {code}).', $context + ['exception' => $e::class, 'code' => $e->getCode()]);
        }
    }
}
