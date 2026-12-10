<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\TimetableFetchResult;
use App\Application\Gate\TimetableGateState;
use App\Application\Gate\TimetablePublication;
use App\Application\Health\DirectionHealth;
use App\Application\Health\HealthStatus;
use App\Application\Health\TimetableHealth;
use App\Application\Port\TimetableGateRepositoryInterface;
use App\Application\Port\TimetableRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Flight\TimetableFreshness;
use App\Domain\Flight\TimetableFreshnessPolicy;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Lets an external monitor see what the sync log alone would hide: a sync
 * that stopped, a direction no longer shown, and a compared period running
 * out (docs/data-source-verification.md §10). Uses the same freshness and
 * gate rules as the board. Writes nothing.
 */
final readonly class CheckTimetableHealth
{
    /** Days before the compared period ends from which it is reported (operator decision, 2026-11-30). */
    private const EXPIRY_NOTICE_DAYS = 14;

    public function __construct(
        private TimetableRepositoryInterface $timetableRepository,
        private TimetableGateRepositoryInterface $gateRepository,
        private TimetableFreshnessPolicy $freshnessPolicy,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private TimetablePublication $publication,
    ) {
    }

    public function execute(): TimetableHealth
    {
        $now = $this->clock->now();

        try {
            /** @var array{?TimetableGateState, array<string, ?TimetableFetchResult>} $read */
            $read = $this->gateRepository->transactional(function (): array {
                $fetches = [];
                foreach (Direction::cases() as $direction) {
                    $fetches[$direction->value] = $this->timetableRepository->findLatest($direction);
                }

                return [$this->gateRepository->findCurrentState(), $fetches];
            });
        } catch (\Throwable $e) {
            $this->logger->error('The health check could not read the stored timetable.', ['exception' => $e]);

            return new TimetableHealth(HealthStatus::Error);
        }
        [$gate, $fetches] = $read;

        if (null === $gate && !$this->publication->isAutomatic()) {
            return new TimetableHealth(HealthStatus::NotPublished);
        }

        $directions = [];
        $statuses = [];
        foreach (Direction::cases() as $direction) {
            $health = $this->judge($direction, $fetches[$direction->value], $gate, $now);
            $directions[$direction->value] = $health;
            $statuses[] = $health->status;
        }

        return new TimetableHealth(HealthStatus::worst($statuses), $directions);
    }

    private function judge(Direction $direction, ?TimetableFetchResult $fetch, ?TimetableGateState $gate, \DateTimeImmutable $now): DirectionHealth
    {
        if (null === $fetch) {
            return new DirectionHealth(HealthStatus::Suspended, null);
        }

        $fetchedAt = $fetch->requestStartedAt;
        // As on the board, a future time is not trusted whatever the thresholds say.
        if ($fetchedAt > $now) {
            return new DirectionHealth(HealthStatus::Suspended, null);
        }
        $age = $now->getTimestamp() - $fetchedAt->getTimestamp();
        $freshness = $this->freshnessPolicy->judge($fetchedAt, $now);
        $today = ServiceDate::fromInstant($now);
        $period = $this->publication->period($gate, $direction, $fetch, $today);
        // A period that has ended shows nothing on the board either.
        if (!$freshness->isPublishable() || null === $period || $period->to->compareTo($today) < 0) {
            return new DirectionHealth(HealthStatus::Suspended, $age);
        }
        if (TimetableFreshness::Warning === $freshness) {
            return new DirectionHealth(HealthStatus::Stale, $age);
        }

        $expiring = $period->to->addDays(-self::EXPIRY_NOTICE_DAYS)->compareTo($today) <= 0;

        return new DirectionHealth($expiring ? HealthStatus::Expiring : HealthStatus::Ok, $age);
    }
}
