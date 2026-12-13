<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\OutlookView;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CalendarMonthSummary;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\MonthClosure;
use App\Domain\Outlook\OutlookStageScale;
use Psr\Clock\ClockInterface;

/**
 * Adds the same calendar month of every year together and decides what may be
 * shown (specs/002-cancellation-outlook FR-006, SC-003). Under the minimum
 * of flights neither the numbers nor a stage are returned.
 *
 * Only months that are over are added in: a month once the last day counted
 * is on or after its last day. The month that is running changes every day,
 * and the difference between two visits would be the counts of one day; going
 * by the calendar instead would show a month before its last day is counted
 * (FR-006a, FR-002, FR-003).
 */
final readonly class GetOutlook
{
    public function __construct(
        private OutlookVisibility $visibility,
        private OutlookRepositoryInterface $repository,
        private OutlookStageScale $scale,
        private CountingStaleness $staleness,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return ?OutlookView null while it is not shown (OutlookVisibility)
     */
    public function execute(): ?OutlookView
    {
        if (!$this->visibility->isVisible()) {
            return null;
        }

        $progress = $this->repository->progress();
        $latest = null;

        /** @var array<int, array<string, array{years: non-empty-list<int>, scheduled: int, cancelled: int, days: int}>> $sums */
        $sums = [];
        foreach ($this->repository->monthlyCounts() as $count) {
            if (!MonthClosure::isOver($count->year, $count->month, $progress->lastCountedDate)) {
                continue;
            }
            $latest = max($latest ?? '', \sprintf('%04d-%02d', $count->year, $count->month));
            $cell = $sums[$count->month][$count->direction->value] ?? null;
            $sums[$count->month][$count->direction->value] = [
                'years' => [...($cell['years'] ?? []), $count->year],
                'scheduled' => ($cell['scheduled'] ?? 0) + $count->scheduledFlights,
                'cancelled' => ($cell['cancelled'] ?? 0) + $count->cancelledFlights,
                'days' => ($cell['days'] ?? 0) + $count->countedDays,
            ];
        }
        ksort($sums);

        $months = [];
        foreach ($sums as $month => $directions) {
            foreach (Direction::cases() as $direction) {
                if (!isset($directions[$direction->value])) {
                    continue;
                }
                $sum = $directions[$direction->value];
                $stage = $this->scale->stageFor($sum['scheduled'], $sum['cancelled']);
                $months[$month][$direction->value] = new CalendarMonthSummary(
                    $month,
                    $direction,
                    $sum['years'],
                    $sum['days'],
                    null === $stage ? null : $sum['scheduled'],
                    null === $stage ? null : $sum['cancelled'],
                    $stage,
                );
            }
        }

        return new OutlookView($months, $this->scale->minFlights() ?? 0, $progress->startedOn, null === $latest ? null : (int) substr($latest, 0, 4), null === $latest ? null : (int) substr($latest, 5, 2), $this->staleness->isStale($progress->lastCountedDate, ServiceDate::fromInstant($this->clock->now())));
    }
}
