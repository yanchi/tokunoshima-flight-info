<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Provider\OpenMeteo;

use App\Application\Port\WeatherFetchFailed;
use App\Infrastructure\Provider\OpenMeteo\OpenMeteoWeatherProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * TEST ONLY answers, shaped like the documented hourly response
 * (https://open-meteo.com/en/docs). Nothing reaches the network.
 */
final class OpenMeteoWeatherProviderTest extends TestCase
{
    public function testTakesTheStrongestGustAndTheLowestVisibilityOfTheOperatingHours(): void
    {
        $provider = self::provider(self::answer(['2026-12-14' => [[6, 90.0, 100.0], [8, 30.0, 9000.0], [12, 45.0, 4000.0], [21, 20.0, 8000.0], [22, 99.0, 50.0]]]));

        $days = $provider->fetch(0, 7);

        // Hours outside 07:00-21:00 (06 and 22) are left out of both.
        self::assertCount(1, $days);
        self::assertSame('2026-12-14', $days[0]->day->toString());
        self::assertSame(45.0, $days[0]->maxGustKmh);
        self::assertSame(4000.0, $days[0]->minVisibilityMeters);
    }

    public function testADayWithAMissingHourIsLeftOut(): void
    {
        $answer = self::answer(['2026-12-14' => [[8, 30.0, 9000.0]], '2026-12-15' => [[8, 30.0, 9000.0]]]);
        // Index 8 is 08:00 of the first day, an operating hour.
        $answer['hourly']['visibility'][8] = null;

        $days = self::provider($answer)->fetch(0, 7);

        self::assertCount(1, $days);
        self::assertSame('2026-12-15', $days[0]->day->toString());
    }

    public function testAsksForTheAirportAndNothingElse(): void
    {
        $requested = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested = $url;

            return new MockResponse(json_encode(self::answer(['2026-12-14' => [[8, 1.0, 9000.0]]]), \JSON_THROW_ON_ERROR));
        });

        new OpenMeteoWeatherProvider($client, new MockClock())->fetch(2, 7);

        self::assertNotNull($requested);
        self::assertStringStartsWith('https://api.open-meteo.com/v1/forecast?', $requested);
        parse_str((string) parse_url($requested, \PHP_URL_QUERY), $query);
        self::assertSame('27.836', $query['latitude']);
        self::assertSame('128.881', $query['longitude']);
        self::assertSame('wind_gusts_10m,visibility', $query['hourly']);
        self::assertSame('2', $query['past_days']);
        self::assertSame('7', $query['forecast_days']);
        self::assertSame('Asia/Tokyo', $query['timezone']);
        // No key and no secret: only these parameters.
        self::assertEqualsCanonicalizing(['latitude', 'longitude', 'hourly', 'wind_speed_unit', 'timezone', 'past_days', 'forecast_days'], array_keys($query));
    }

    public function testAFailureIsNotQuoted(): void
    {
        $provider = new OpenMeteoWeatherProvider(new MockHttpClient(new MockResponse('ZZ internal error', ['http_code' => 500])), new MockClock());

        try {
            $provider->fetch(0, 7);
            self::fail('It should have failed.');
        } catch (WeatherFetchFailed $e) {
            self::assertStringNotContainsString('ZZ', $e->getMessage());
        }
    }

    public function testADayWhoseOperatingHourIsNotInTheAnswerIsLeftOut(): void
    {
        $answer = self::answer(['2026-12-14' => [[8, 30.0, 9000.0]]]);
        // Remove 14:00 altogether (not null: absent).
        foreach (['time', 'wind_gusts_10m', 'visibility'] as $key) {
            array_splice($answer['hourly'][$key], 14, 1);
        }

        self::assertSame([], self::provider($answer)->fetch(0, 7));
    }

    public function testTheBoundaryHoursAreCounted(): void
    {
        // 07:00 and 21:00 are the first and the last hour of the operating hours.
        $days = self::provider(self::answer(['2026-12-14' => [[7, 77.0, 100.0], [21, 20.0, 50.0]]]))->fetch(0, 7);

        self::assertSame(77.0, $days[0]->maxGustKmh);
        self::assertSame(50.0, $days[0]->minVisibilityMeters);
    }

    public function testAnAnswerThatIsNotJsonFails(): void
    {
        $provider = new OpenMeteoWeatherProvider(new MockHttpClient(new MockResponse('<html>maintenance</html>')), new MockClock());

        $this->expectException(WeatherFetchFailed::class);

        $provider->fetch(0, 7);
    }

    public function testTheRequestHasATimeoutAndAMaximumDuration(): void
    {
        $options = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $given) use (&$options): MockResponse {
            $options = $given;

            return new MockResponse(json_encode(self::answer(['2026-12-14' => [[8, 1.0, 9000.0]]]), \JSON_THROW_ON_ERROR));
        });

        new OpenMeteoWeatherProvider($client, new MockClock())->fetch(0, 7);

        self::assertIsArray($options);
        self::assertEquals(10, $options['timeout']);
        self::assertEquals(30, $options['max_duration']);
    }

    public function testATooLongRetryAfterIsNotWaitedFor(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 3600']]);
        });

        try {
            new OpenMeteoWeatherProvider($client, new MockClock())->fetch(0, 7);
            self::fail('It should have failed.');
        } catch (WeatherFetchFailed) {
        }

        self::assertSame(1, $calls, 'An hour is not waited for; it gives up at once.');
    }

    public function testAnAnswerThatIsNotInJapanTimeFails(): void
    {
        $answer = self::answer(['2026-12-14' => [[8, 1.0, 9000.0]]]);
        $answer['utc_offset_seconds'] = 0;

        $this->expectException(WeatherFetchFailed::class);

        self::provider($answer)->fetch(0, 7);
    }

    public function testAnUnexpectedShapeFails(): void
    {
        $this->expectException(WeatherFetchFailed::class);

        self::provider(['utc_offset_seconds' => 32400, 'hourly' => ['time' => ['2026-12-14T08:00'], 'wind_gusts_10m' => [1.0]]])->fetch(0, 7);
    }

    public function testAnUnexpectedTimeFails(): void
    {
        $this->expectException(WeatherFetchFailed::class);

        self::provider(['utc_offset_seconds' => 32400, 'hourly' => ['time' => ['soon'], 'wind_gusts_10m' => [1.0], 'visibility' => [9000.0]]])->fetch(0, 7);
    }

    /**
     * @param array<string, list<array{int, float, float}>> $days date => [hour, gust, visibility]
     *
     * @return array{utc_offset_seconds: int, hourly: array{time: list<string>, wind_gusts_10m: list<?float>, visibility: list<?float>}}
     */
    private static function answer(array $days): array
    {
        $times = $gusts = $visibilities = [];
        foreach ($days as $date => $hours) {
            // The given hours are placed; the rest are calm and clear.
            $given = [];
            foreach ($hours as [$hour, $gust, $visibility]) {
                $given[$hour] = [$gust, $visibility];
            }
            foreach (range(0, 23) as $hour) {
                $times[] = \sprintf('%sT%02d:00', $date, $hour);
                [$gust, $visibility] = $given[$hour] ?? [1.0, 20000.0];
                $gusts[] = $gust;
                $visibilities[] = $visibility;
            }
        }

        return ['utc_offset_seconds' => 32400, 'hourly' => ['time' => $times, 'wind_gusts_10m' => $gusts, 'visibility' => $visibilities]];
    }

    /**
     * @param array<mixed> $answer
     */
    private static function provider(array $answer): OpenMeteoWeatherProvider
    {
        return new OpenMeteoWeatherProvider(new MockHttpClient(new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR))), new MockClock());
    }
}
