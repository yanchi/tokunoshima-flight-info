<?php

declare(strict_types=1);

namespace App\Infrastructure\Provider\OpenMeteo;

use App\Application\DTO\DayWeather;
use App\Application\Port\WeatherFailure;
use App\Application\Port\WeatherFetchFailed;
use App\Application\Port\WeatherProviderInterface;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Http\BoundedRetryStrategy;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Open-Meteo forecast API (https://open-meteo.com/en/docs, read 2026-12-13).
 * Free for non-profit sites without ads or subscriptions; the data is CC BY
 * 4.0, so every page that uses it carries a credit with a link. The same
 * hourly variables serve the past (past_days) and the future (forecast_days),
 * which the Historical Weather API does not (it has no visibility).
 *
 * No key and no secret travel in the request: only the airport's coordinates.
 */
final readonly class OpenMeteoWeatherProvider implements WeatherProviderInterface
{
    private const ENDPOINT = 'https://api.open-meteo.com/v1/forecast';
    // Tokunoshima airport (docs/data-source-verification.md §11.7).
    private const LATITUDE = '27.836';
    private const LONGITUDE = '128.881';
    // Hours of the day (JST) that count: the airport's operating hours.
    public const FIRST_HOUR = 7;
    public const LAST_HOUR = 21;

    private HttpClientInterface $httpClient;

    public function __construct(HttpClientInterface $httpClient, ClockInterface $clock)
    {
        // Retries 429 and 5xx, and does not wait for a Retry-After that is too
        // long (the strategy of the ODPT clients, §8). Run by cron and never
        // while a page waits, so a few seconds of waiting do no harm.
        $this->httpClient = new RetryableHttpClient($httpClient, new BoundedRetryStrategy($clock), 2);
    }

    public function fetch(int $pastDays, int $forecastDays): array
    {
        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT, [
                'query' => [
                    'latitude' => self::LATITUDE,
                    'longitude' => self::LONGITUDE,
                    'hourly' => 'wind_gusts_10m,visibility',
                    'wind_speed_unit' => 'kmh',
                    'timezone' => 'Asia/Tokyo',
                    'past_days' => $pastDays,
                    'forecast_days' => $forecastDays,
                ],
                'headers' => ['Accept' => 'application/json'],
                'max_redirects' => 0,
                'timeout' => 10,
                'max_duration' => 30,
            ]);
            $data = $response->toArray();
        } catch (ExceptionInterface) {
            // Never the message: it may quote the request.
            throw new WeatherFetchFailed(WeatherFailure::NoAnswer);
        }

        return self::days($data);
    }

    /**
     * @return list<DayWeather>
     */
    private static function days(mixed $data): array
    {
        // The hours are read as JST: an answer in another zone would be 9 hours off.
        if (!\is_array($data) || 32400 !== ($data['utc_offset_seconds'] ?? null)) {
            throw new WeatherFetchFailed(WeatherFailure::NotJapanTime);
        }
        $hourly = $data['hourly'] ?? null;
        if (!\is_array($hourly) || !isset($hourly['time'], $hourly['wind_gusts_10m'], $hourly['visibility'])
            || !\is_array($hourly['time']) || !\is_array($hourly['wind_gusts_10m']) || !\is_array($hourly['visibility'])
            || \count($hourly['time']) !== \count($hourly['wind_gusts_10m']) || \count($hourly['time']) !== \count($hourly['visibility'])) {
            throw new WeatherFetchFailed(WeatherFailure::UnexpectedShape);
        }

        /** @var array<string, array{gust?: float, visibility?: float, hours?: int, broken?: true}> $perDay */
        $perDay = [];
        foreach ($hourly['time'] as $i => $time) {
            $gust = $hourly['wind_gusts_10m'][$i] ?? null;
            $visibility = $hourly['visibility'][$i] ?? null;
            if (!\is_string($time) || 1 !== preg_match('/\A(\d{4}-\d{2}-\d{2})T(\d{2}):00\z/', $time, $m)) {
                throw new WeatherFetchFailed(WeatherFailure::UnexpectedTime);
            }
            $hour = (int) $m[2];
            if ($hour < self::FIRST_HOUR || $hour > self::LAST_HOUR) {
                continue;
            }
            if (!\is_int($gust) && !\is_float($gust) || !\is_int($visibility) && !\is_float($visibility)) {
                // A missing hour makes the day unusable: it is left out.
                $perDay[$m[1]]['broken'] = true;
                continue;
            }
            $day = &$perDay[$m[1]];
            $day['gust'] = max($day['gust'] ?? 0.0, (float) $gust);
            $day['visibility'] = min($day['visibility'] ?? \INF, (float) $visibility);
            $day['hours'] = ($day['hours'] ?? 0) + 1;
            unset($day);
        }

        $days = [];
        foreach ($perDay as $date => $values) {
            if (isset($values['broken']) || ($values['hours'] ?? 0) !== self::LAST_HOUR - self::FIRST_HOUR + 1 || !isset($values['gust'], $values['visibility'])) {
                continue;
            }
            try {
                $days[] = new DayWeather(ServiceDate::fromString($date), $values['gust'], $values['visibility']);
            } catch (\InvalidArgumentException) {
                throw new WeatherFetchFailed(WeatherFailure::UnexpectedDate);
            }
        }

        return $days;
    }
}
