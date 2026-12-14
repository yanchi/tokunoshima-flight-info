<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\DailyCount;
use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\DTO\WeatherCount;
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
    /** @var list<WeatherCount> */
    public array $weather = [];
    /** @var list<string> the thresholds of each entry of, in order */
    public array $schemes = [];
    public bool $fail = false;
    /** @var list<DailyCount> */
    public array $daily = [];
    /** @var list<string> the days added, in order */
    public array $added = [];

    public function addDay(ServiceDate $day, array $outcomes, ?DayCategory $weather = null, bool $recordDay = false): bool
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
        if (null !== $weather) {
            foreach ($outcomes as $outcome) {
                $this->schemes[] = $weather->scheme;
                $this->weather[] = new WeatherCount((int) substr($day->toString(), 0, 4), (int) substr($day->toString(), 5, 2), $weather->category, $outcome->direction, $outcome->scheduledFlights, $outcome->cancelledFlights, 1);
            }
        }
        if ($recordDay) {
            $this->addDailyRecord($day, $outcomes);
        }
        $this->last = $day;
        $this->started ??= $day;
        $this->added[] = $day->toString();

        return true;
    }

    public function addDailyRecord(ServiceDate $day, array $outcomes): bool
    {
        foreach ($this->daily as $count) {
            if (0 === $count->date->compareTo($day)) {
                return false;
            }
        }
        foreach ($outcomes as $outcome) {
            $this->daily[] = new DailyCount($day, $outcome->direction, $outcome->scheduledFlights, $outcome->cancelledFlights);
        }

        return true;
    }

    public function dailyCounts(): array
    {
        return $this->daily;
    }

    public function hasDailyRecords(): bool
    {
        return [] !== $this->daily;
    }

    public function progress(): OutlookProgress
    {
        return new OutlookProgress($this->last, $this->started);
    }

    public function weatherCounts(string $scheme): array
    {
        return array_values(array_filter($this->weather, fn (int $i): bool => $this->schemes[$i] === $scheme, \ARRAY_FILTER_USE_KEY));
    }

    public function monthlyCounts(): array
    {
        return $this->counts;
    }

    public function purgeWeather(): array
    {
        $deleted = ['outlook_weather_count' => \count($this->weather)];
        $this->weather = [];
        $this->schemes = [];

        return $deleted;
    }

    public function purgeAll(): array
    {
        $deleted = ['outlook_monthly_count' => \count($this->counts)];
        $this->counts = [];
        $this->weather = [];
        $this->schemes = [];
        $this->daily = [];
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
