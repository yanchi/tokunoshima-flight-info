<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\WeatherOutlookDay;
use App\Application\DTO\WeatherOutlookView;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\MonthClosure;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WeatherCategoryScheme;
use Psr\Clock\ClockInterface;

/**
 * The coming days: the kept forecast of each day is a weather category, and
 * the past counts of that category give the stage. Only the stage is
 * returned, never the forecast. Only the months that are over count, as in
 * GetOutlook, so that two visits never show one day's counts (FR-002). A
 * category with too few counts gives no stage (null), which is the case for
 * a long time after the weather is switched on.
 *
 * It only reads: the forecast is fetched by RefreshWeatherForecast (cron).
 */
final readonly class GetWeatherOutlook
{
    public const DAYS = 7;

    public function __construct(
        private DayWeatherCategorizer $categorizer,
        private OutlookRepositoryInterface $repository,
        private OutlookStageScale $scale,
        private WeatherForecastStore $store,
        private WeatherCategoryScheme $scheme,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return ?WeatherOutlookView null while the weather is not in use
     */
    public function execute(): ?WeatherOutlookView
    {
        if (!$this->categorizer->isActive() || !$this->scale->isValid()) {
            return null;
        }

        $minFlights = $this->scale->minFlights() ?? 0;
        $kept = $this->store->read();
        // A forecast made with other thresholds means another thing.
        $scheme = $this->scheme->fingerprint();
        if (null === $kept || null === $scheme || $kept['scheme'] !== $scheme) {
            return new WeatherOutlookView(false, [], $minFlights);
        }

        $lastCounted = $this->repository->progress()->lastCountedDate;
        /** @var array<string, array<string, array{int, int}>> $byCategory category => direction => [scheduled, cancelled] */
        $byCategory = [];
        foreach ($this->repository->weatherCounts($scheme) as $count) {
            if (!MonthClosure::isOver($count->year, $count->month, $lastCounted)) {
                continue;
            }
            $key = $count->category->key();
            $before = $byCategory[$key][$count->direction->value] ?? [0, 0];
            $byCategory[$key][$count->direction->value] = [$before[0] + $count->scheduledFlights, $before[1] + $count->cancelledFlights];
        }

        $today = ServiceDate::fromInstant($this->clock->now());
        $days = [];
        for ($i = 0; $i < self::DAYS; ++$i) {
            $day = $today->addDays($i);
            $key = $kept['categories'][$day->toString()] ?? null;
            // An unknown kept value is no category: not "too few counts".
            if (null === $key || null === WeatherCategory::fromKey($key)) {
                continue;
            }
            $days[] = new WeatherOutlookDay(
                $day,
                $this->stage($byCategory[$key][Direction::Departure->value] ?? null),
                $this->stage($byCategory[$key][Direction::Arrival->value] ?? null),
            );
        }

        return new WeatherOutlookView([] !== $days, $days, $minFlights, $kept['fetchedAt']);
    }

    /**
     * @param ?array{int, int} $counts
     */
    private function stage(?array $counts): ?OutlookStage
    {
        return null === $counts ? null : $this->scale->stageFor($counts[0], $counts[1]);
    }
}
