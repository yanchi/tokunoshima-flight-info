<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\ServiceDate;

/**
 * TEST ONLY. Keeps the counts in memory.
 */
final class InMemoryOutlookRepository implements OutlookRepositoryInterface
{
    /** @var list<MonthlyCount> */
    public array $counts = [];
    public ?ServiceDate $last = null;
    public ?ServiceDate $started = null;
    public bool $fail = false;
    /** @var list<string> the days added, in order */
    public array $added = [];

    public function addDay(ServiceDate $day, array $outcomes): bool
    {
        if ($this->fail) {
            throw new \RuntimeException('ZZ1001 テスト用の失敗', 5);
        }
        if (null !== $this->last && $day->compareTo($this->last) <= 0) {
            return false;
        }
        foreach ($outcomes as $outcome) {
            $this->counts[] = $this->monthly($day, $outcome);
        }
        $this->last = $day;
        $this->started ??= $day;
        $this->added[] = $day->toString();

        return true;
    }

    public function progress(): OutlookProgress
    {
        return new OutlookProgress($this->last, $this->started);
    }

    public function monthlyCounts(): array
    {
        return $this->counts;
    }

    public function purgeAll(): array
    {
        $deleted = ['outlook_monthly_count' => \count($this->counts)];
        $this->counts = [];
        $this->last = $this->started = null;

        return $deleted;
    }

    public function seed(int $year, int $month, \App\Domain\Flight\Direction $direction, int $scheduled, int $cancelled, int $days): void
    {
        $this->counts[] = new MonthlyCount($year, $month, $direction, $scheduled, $cancelled, $days);
    }

    private function monthly(ServiceDate $day, DayOutcome $outcome): MonthlyCount
    {
        return new MonthlyCount((int) substr($day->toString(), 0, 4), (int) substr($day->toString(), 5, 2), $outcome->direction, $outcome->scheduledFlights, $outcome->cancelledFlights, 1);
    }
}
