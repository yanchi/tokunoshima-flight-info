<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\DayWeather;
use App\Application\Port\WeatherFailure;
use App\Application\Port\WeatherFetchFailed;
use App\Application\Port\WeatherProviderInterface;
use App\Domain\Flight\ServiceDate;

/**
 * TEST ONLY. Answers with the days it was given, or fails. No test reaches the
 * real weather source.
 */
final class StubWeatherProvider implements WeatherProviderInterface
{
    /** @var list<DayWeather> */
    public array $days = [];
    public bool $fail = false;
    public int $calls = 0;
    /** @var list<array{int, int}> [past days, forecast days] of each call */
    public array $asked = [];
    /** Set it to find out whether a call is made while the operation lock is held. */
    public ?PassThroughOperationLock $lock = null;
    public int $callsUnderLock = 0;

    public function fetch(int $pastDays, int $forecastDays): array
    {
        ++$this->calls;
        $this->asked[] = [$pastDays, $forecastDays];
        if (true === $this->lock?->held) {
            ++$this->callsUnderLock;
        }
        if ($this->fail) {
            throw new WeatherFetchFailed(WeatherFailure::NoAnswer);
        }

        return $this->days;
    }

    public function give(string $day, float $gustKmh, float $visibilityMeters): void
    {
        $this->days[] = new DayWeather(ServiceDate::fromString($day), $gustKmh, $visibilityMeters);
    }
}
