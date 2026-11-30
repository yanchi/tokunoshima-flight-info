<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\OperationBoardState;
use App\Application\Health\OperationDirectionHealth;
use App\Application\Health\OperationHealth;
use App\Application\Health\OperationHealthStatus;
use App\Application\Operation\JudgeOperationSnapshot;
use App\Application\Operation\OperationSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Lets an external monitor tell that operation status is not being shown,
 * apart from the timetable's health (FR-026). Writes nothing.
 */
final readonly class CheckOperationHealth
{
    public function __construct(
        private OperationSwitch $switch,
        private JudgeOperationSnapshot $judge,
        private OperationStoreInterface $store,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function execute(): OperationHealth
    {
        if (!$this->switch->isEnabled()) {
            return new OperationHealth(OperationHealthStatus::Disabled);
        }

        $now = $this->clock->now();
        $overall = OperationHealthStatus::Ok;
        $directions = [];
        foreach (Direction::cases() as $direction) {
            $health = $this->check($direction, $now);
            $directions[$direction->value] = $health;
            if (!$health->status->isHealthy()) {
                $overall = OperationHealthStatus::Stale;
            }
        }

        return new OperationHealth($overall, $directions);
    }

    private function check(Direction $direction, \DateTimeImmutable $now): OperationDirectionHealth
    {
        try {
            $snapshot = $this->store->find($direction, ServiceDate::fromInstant($now));
        } catch (\Throwable $e) {
            // Never the message: it may quote the stored flights (FR-018).
            $this->logger->error('The health check could not read the operation status ({exception}, code {code}).', [
                'direction' => $direction->value,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return new OperationDirectionHealth(OperationHealthStatus::Stale, null);
        }

        $age = null === $snapshot || $snapshot->fetchedAt > $now ? null : $now->getTimestamp() - $snapshot->fetchedAt->getTimestamp();
        $usable = OperationBoardState::Available === $this->judge->judge($snapshot, $now)->state;

        return new OperationDirectionHealth($usable ? OperationHealthStatus::Ok : OperationHealthStatus::Stale, $age);
    }
}
