<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Outlook\WeatherSwitch;
use App\Application\UseCase\RefreshWeatherForecast;
use App\Command\RefreshWeatherForecastCommand;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubWeatherProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * TEST ONLY data. The cron command keeps the categories of the coming days;
 * a failure keeps what was kept before.
 */
final class RefreshWeatherForecastTest extends TestCase
{
    private StubWeatherProvider $provider;
    private WeatherForecastStore $store;

    protected function setUp(): void
    {
        $this->provider = new StubWeatherProvider();
        $this->store = new WeatherForecastStore(new ArrayAdapter(), new MockClock('2026-12-14T09:00:00+09:00'), '43200');
    }

    public function testKeepsTheCategoriesOfTheDays(): void
    {
        $this->provider->give('2026-12-14', 10.0, 20000.0);
        $this->provider->give('2026-12-15', 60.0, 1000.0);

        self::assertSame(2, $this->refresh('1')->execute());

        $kept = $this->store->read();
        self::assertNotNull($kept);
        self::assertSame(['2026-12-14' => 'calm_good', '2026-12-15' => 'strong_poor'], $kept['categories']);
        self::assertSame('40-55-5000', $kept['scheme']);
        self::assertSame('2026-12-14T00:00:00+00:00', $kept['fetchedAt']->format('c'));
    }

    public function testAFailureKeepsWhatWasKeptBefore(): void
    {
        $this->provider->give('2026-12-14', 10.0, 20000.0);
        $this->refresh('1')->execute();
        $this->provider->fail = true;

        self::assertNull($this->refresh('1')->execute());

        self::assertSame(['2026-12-14' => 'calm_good'], $this->store->read()['categories'] ?? null);
    }

    public function testAnAnswerWithNoUsableDayIsNotKept(): void
    {
        self::assertNull($this->refresh('1')->execute());
        self::assertNull($this->store->read());
    }

    public function testAsksForTheComingSevenDaysAndNoPastDay(): void
    {
        $this->refresh('1')->execute();

        self::assertSame([[0, 7]], $this->provider->asked);
    }

    public function testAKeptForecastExpires(): void
    {
        $cache = new ArrayAdapter();
        $at = new \DateTimeImmutable('2026-12-14T00:00:00+00:00');
        new WeatherForecastStore($cache, new MockClock($at), '43200')->save(['2026-12-14' => 'calm_good'], $at, '40-55-5000');

        self::assertNotNull(new WeatherForecastStore($cache, new MockClock($at->modify('+43199 seconds')), '43200')->read());
        self::assertNull(new WeatherForecastStore($cache, new MockClock($at->modify('+43200 seconds')), '43200')->read());
        // A shorter setting applies to what is already kept.
        self::assertNull(new WeatherForecastStore($cache, new MockClock($at->modify('+3600 seconds')), '3600')->read());
    }

    public function testNothingIsKeptOrReadWithAnInvalidMaximumAge(): void
    {
        foreach (['', '0', '-1', '1.5', 'x', '86401'] as $setting) {
            $store = new WeatherForecastStore(new ArrayAdapter(), new MockClock(), $setting);
            self::assertFalse($store->isValid(), $setting);
            self::assertFalse($store->save(['2026-12-14' => 'calm_good'], new \DateTimeImmutable(), '40-55-5000'), $setting);
            self::assertNull($store->read(), $setting);
        }
    }

    public function testABrokenKeptValueIsReadAsNothing(): void
    {
        $cache = new ArrayAdapter();
        $item = $cache->getItem('outlook_weather_forecast_v2');
        $item->set(['fetchedAt' => 'yesterday', 'scheme' => '40-55-5000', 'categories' => []]);
        $cache->save($item);

        self::assertNull(new WeatherForecastStore($cache, new MockClock(), '43200')->read());
    }

    public function testAForecastThatCannotBeKeptIsAFailure(): void
    {
        $item = new ArrayAdapter()->getItem('x');
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->method('save')->willReturn(false);
        $this->store = new WeatherForecastStore($cache, new MockClock(), '43200');
        $this->provider->give('2026-12-14', 10.0, 20000.0);

        self::assertNull($this->refresh('1')->execute());
    }

    public function testOnlyExactlyOneSwitchesTheWeatherOn(): void
    {
        foreach (['', '0', 'true', 'on', ' 1', '1 ', '11'] as $value) {
            self::assertFalse(new WeatherSwitch($value)->isEnabled(), \sprintf('"%s"', $value));
        }
        self::assertTrue(new WeatherSwitch('1')->isEnabled());
    }

    public function testNothingIsAskedWhileTheWeatherIsOff(): void
    {
        self::assertNull($this->refresh('')->execute());
        self::assertSame(0, $this->provider->calls);
    }

    public function testTheCommandSaysWhatHappenedWithoutQuotingTheSource(): void
    {
        $command = new RefreshWeatherForecastCommand($this->refresh('1'), $this->categorizer('1'));
        $tester = new CommandTester($command);

        $this->provider->fail = true;
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringNotContainsString('TEST ONLY', $tester->getDisplay());

        $this->provider->fail = false;
        $this->provider->give('2026-12-14', 10.0, 20000.0);
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 days', $tester->getDisplay());
    }

    public function testTheCommandDoesNothingWhileTheWeatherIsOff(): void
    {
        $tester = new CommandTester(new RefreshWeatherForecastCommand($this->refresh(''), $this->categorizer('')));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(0, $this->provider->calls);
    }

    private function categorizer(string $enabled): DayWeatherCategorizer
    {
        return new DayWeatherCategorizer(new WeatherSwitch($enabled), new WeatherCategoryScheme('40', '55', '5000'), $this->provider, new RecordingLogger());
    }

    private function refresh(string $enabled): RefreshWeatherForecast
    {
        return new RefreshWeatherForecast($this->categorizer($enabled), $this->store, new WeatherCategoryScheme('40', '55', '5000'), new MockClock('2026-12-14T09:00:00+09:00'), new RecordingLogger());
    }
}
