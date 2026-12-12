<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\Outlook\CountClosedDays;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\WeatherSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubWeatherProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Counting with the weather category of the day. TEST ONLY data. "Now" is
 * 00:00:02 JST on 2026-11-16; the stored snapshots are of 2026-11-15.
 */
final class CountClosedDaysWeatherTest extends TestCase
{
    private InMemoryOutlookRepository $repository;
    private StubWeatherProvider $provider;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
        $this->provider = new StubWeatherProvider();
        $this->logger = new RecordingLogger();
    }

    public function testTheDayIsCountedUnderTheCategoryOfItsWeather(): void
    {
        $this->provider->give('2026-11-15', 60.0, 2000.0);
        $count = $this->counting('1', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertSame(['2026-11-15'], $this->repository->added);
        self::assertCount(1, $this->repository->weather);
        self::assertSame('strong_poor', $this->repository->weather[0]->category->key());
        self::assertSame([2026, 11], [$this->repository->weather[0]->year, $this->repository->weather[0]->month]);
        self::assertSame([1, 1], [$this->repository->weather[0]->scheduledFlights, $this->repository->weather[0]->cancelledFlights]);
        self::assertSame(['40-55-5000'], $this->repository->schemes);
        // The two days before today, and no forecast day.
        self::assertSame([[2, 1]], $this->provider->asked);
    }

    public function testWithTheWeatherOffNothingIsAskedAndNoCategoryIsCounted(): void
    {
        $count = $this->counting('', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertSame(0, $this->provider->calls);
        self::assertSame([], $this->repository->weather);
        self::assertSame(['2026-11-15'], $this->repository->added);
    }

    public function testNothingIsAskedWhenThereIsNoFinishedDay(): void
    {
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn([]);
        $count = $this->counting('1', $store);

        self::assertSame([], $count->prepareWeather());
        self::assertSame(0, $this->provider->calls, 'The usual run has no finished day and makes no request.');
    }

    public function testAFailedWeatherStillCountsTheDayByMonth(): void
    {
        $this->provider->fail = true;
        $count = $this->counting('1', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertSame(['2026-11-15'], $this->repository->added);
        self::assertSame([], $this->repository->weather);
        self::assertTrue($this->logger->has('error', 'weather could not be fetched'));
        self::assertStringContainsString('"reason":"no_answer"', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    public function testAnAnswerWithNoUsableDayIsSaidInTheLog(): void
    {
        $count = $this->counting('1', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertTrue($this->logger->has('warning', 'no usable day'));
    }

    public function testADayWithoutWeatherInTheAnswerIsCountedByMonthOnly(): void
    {
        // The source answers for another day only.
        $this->provider->give('2026-11-14', 10.0, 20000.0);
        $count = $this->counting('1', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertSame(['2026-11-15'], $this->repository->added);
        self::assertSame([], $this->repository->weather);
    }

    public function testADayCountedWithoutItsWeatherIsSaidInTheLog(): void
    {
        $this->provider->fail = true;
        $count = $this->counting('1', $this->closedDay());

        $count->execute($count->prepareWeather());

        self::assertTrue($this->logger->has('info', 'days had no weather category'));
        $withoutWeather = array_values(array_filter($this->logger->records, static fn (array $r): bool => isset($r['context']['withoutWeather'])));
        self::assertCount(1, $withoutWeather);
        self::assertSame(1, $withoutWeather[0]['context']['withoutWeather']);
    }

    private function closedDay(): OperationStoreInterface
    {
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('findClosedSnapshots')->willReturn([
            FictionalOperation::snapshot(Direction::Departure, '2026-11-15T14:30:00+00:00', [FictionalOperation::flight(status: OperationStatus::Cancelled, scheduledTime: '09:00')]),
        ]);

        return $store;
    }

    private function counting(string $weatherEnabled, OperationStoreInterface $store): CountClosedDays
    {
        $clock = new MockClock('2026-11-15T15:00:02+00:00');

        return new CountClosedDays(
            new OutlookSwitch('1'),
            new CancellationDefinition('cancelled'),
            $store,
            $this->repository,
            new DayOutcomeCounter(),
            $clock,
            $this->logger,
            new DayWeatherCategorizer(new WeatherSwitch($weatherEnabled), new WeatherCategoryScheme('40', '55', '5000'), $this->provider, $this->logger),
        );
    }
}
