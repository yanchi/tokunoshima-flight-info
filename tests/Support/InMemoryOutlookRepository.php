<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\AccuracyCount;
use App\Application\DTO\DailyCount;
use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\MonthlyCount;
use App\Application\DTO\OutlookProgress;
use App\Application\DTO\StageNote;
use App\Application\DTO\WeatherCount;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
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
    /** @var list<StageNote> */
    public array $notes = [];
    /** @var list<AccuracyCount> */
    public array $accuracy = [];
    /** @var int how many times a stage note was written or deleted (one per note, but one per call of deleteStageNotesBefore) */
    public int $noteWrites = 0;
    /** @var bool a failure of the accuracy part of addDay alone (the counts are still added) */
    public bool $failAccuracy = false;
    /** @var bool a failure of deleting the notes of the days that are over */
    public bool $failNoteDeletion = false;
    public bool $failNoteSave = false;
    public bool $failAccuracyRead = false;

    public function addDay(ServiceDate $day, array $outcomes, ?DayCategory $weather = null, bool $recordDay = false, bool $recordAccuracy = false): bool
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
        if ($recordAccuracy && !$this->failAccuracy) {
            $this->addAccuracy($day, $outcomes);
        }
        $this->last = $day;
        $this->started ??= $day;
        $this->added[] = $day->toString();

        return true;
    }

    /**
     * @param non-empty-list<DayOutcome> $outcomes
     */
    private function addAccuracy(ServiceDate $day, array $outcomes): void
    {
        foreach ($outcomes as $outcome) {
            foreach ($this->notes as $i => $note) {
                if (0 !== $note->day->compareTo($day) || $note->direction !== $outcome->direction) {
                    continue;
                }
                $year = (int) substr($day->toString(), 0, 4);
                $month = (int) substr($day->toString(), 5, 2);
                $found = false;
                foreach ($this->accuracy as $j => $count) {
                    if ($count->scheme === $note->scheme && $count->scale === $note->scale && $count->year === $year && $count->month === $month && $count->direction === $note->direction && $count->stage === $note->stage) {
                        $this->accuracy[$j] = new AccuracyCount($count->scheme, $count->scale, $year, $month, $count->direction, $count->stage, $count->scheduledFlights + $outcome->scheduledFlights, $count->cancelledFlights + $outcome->cancelledFlights, $count->countedDays + 1);
                        $found = true;
                    }
                }
                if (!$found) {
                    $this->accuracy[] = new AccuracyCount($note->scheme, $note->scale, $year, $month, $note->direction, $note->stage, $outcome->scheduledFlights, $outcome->cancelledFlights, 1);
                }
                array_splice($this->notes, $i, 1);
                ++$this->noteWrites;
                // One note per day and direction.
                break;
            }
        }
    }

    public function saveStageNote(StageNote $note): void
    {
        if ($this->failNoteSave) {
            throw new \RuntimeException('ZZ1003 テスト用の失敗', 8);
        }
        $this->removeNote($note->day, $note->direction);
        $this->notes[] = $note;
        ++$this->noteWrites;
    }

    public function deleteStageNote(ServiceDate $day, Direction $direction): void
    {
        // Counted only when there was a row to delete (a real DELETE of no row still takes the
        // write lock; the count is of changes, which is what the tests look at).
        if ($this->removeNote($day, $direction)) {
            ++$this->noteWrites;
        }
    }

    private function removeNote(ServiceDate $day, Direction $direction): bool
    {
        $before = \count($this->notes);
        $this->notes = array_values(array_filter($this->notes, static fn (StageNote $n): bool => 0 !== $n->day->compareTo($day) || $n->direction !== $direction));

        return \count($this->notes) < $before;
    }

    public function hasStageNotesBefore(ServiceDate $today): bool
    {
        foreach ($this->notes as $note) {
            if ($note->day->compareTo($today) < 0) {
                return true;
            }
        }

        return false;
    }

    public function deleteStageNotesBefore(ServiceDate $today): int
    {
        if ($this->failNoteDeletion) {
            throw new \RuntimeException('ZZ1002 テスト用の失敗', 6);
        }
        $before = \count($this->notes);
        $this->notes = array_values(array_filter($this->notes, static fn (StageNote $n): bool => $n->day->compareTo($today) >= 0));
        $deleted = $before - \count($this->notes);
        $this->noteWrites += $deleted > 0 ? 1 : 0;

        return $deleted;
    }

    public function stageNoteCount(): int
    {
        if ($this->failAccuracyRead) {
            throw new \RuntimeException('ZZ1004 テスト用の失敗', 9);
        }

        return \count($this->notes);
    }

    public function accuracyCounts(): array
    {
        return $this->accuracy;
    }

    public function hasAccuracyRecords(): bool
    {
        return [] !== $this->accuracy || [] !== $this->notes;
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
        $deleted = ['outlook_weather_count' => \count($this->weather), 'outlook_accuracy_count' => \count($this->accuracy), 'outlook_stage_note' => \count($this->notes)];
        $this->weather = [];
        $this->schemes = [];
        $this->accuracy = [];
        $this->notes = [];

        return $deleted;
    }

    public function purgeAll(): array
    {
        $deleted = ['outlook_monthly_count' => \count($this->counts)];
        $this->counts = [];
        $this->weather = [];
        $this->schemes = [];
        $this->daily = [];
        $this->accuracy = [];
        $this->notes = [];
        $this->last = $this->started = null;

        return $deleted;
    }

    public function seed(int $year, int $month, Direction $direction, int $scheduled, int $cancelled, int $days): void
    {
        $this->counts[] = new MonthlyCount($year, $month, $direction, $scheduled, $cancelled, $days);
    }

    private function monthly(ServiceDate $day, DayOutcome $outcome): MonthlyCount
    {
        return new MonthlyCount((int) substr($day->toString(), 0, 4), (int) substr($day->toString(), 5, 2), $outcome->direction, $outcome->scheduledFlights, $outcome->cancelledFlights, 1);
    }
}
