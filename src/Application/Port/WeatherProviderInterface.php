<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\DayWeather;

/**
 * Weather at the airport, by day. A day with an incomplete answer is left out
 * rather than guessed.
 */
interface WeatherProviderInterface
{
    /**
     * @param int<0, 92> $pastDays     days before today (JST), today included in the forecast
     * @param int<1, 16> $forecastDays days from today on
     *
     * @return list<DayWeather> ordered by day
     *
     * @throws WeatherFetchFailed
     */
    public function fetch(int $pastDays, int $forecastDays): array;
}
