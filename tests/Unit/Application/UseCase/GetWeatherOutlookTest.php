<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Outlook\WeatherSwitch;
use App\Application\UseCase\GetWeatherOutlook;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubWeatherProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY numbers. "Today" is 2026-12-14 (JST). The page only reads what
 * the cron command kept: the weather source is never asked here.
 */
final class GetWeatherOutlookTest extends TestCase
{
    private InMemoryOutlookRepository $repository;
    private StubWeatherProvider $provider;
    private WeatherForecastStore $store;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
        $this->provider = new StubWeatherProvider();
        $this->store = new WeatherForecastStore(new ArrayAdapter(), new MockClock('2026-12-14T09:00:00+09:00'), '43200');
        // November and December of 2026 are over: the last day counted is in January.
        $this->repository->last = ServiceDate::fromString('2027-01-05');
    }

    public function testNullWhileTheWeatherIsOff(): void
    {
        self::assertNull($this->use('')->execute());
    }

    public function testNullWithInvalidThresholds(): void
    {
        $scheme = new WeatherCategoryScheme('70', '55', '5000');
        $use = new GetWeatherOutlook(
            new DayWeatherCategorizer(new WeatherSwitch('1'), $scheme, $this->provider, new RecordingLogger()),
            $this->repository,
            new OutlookStageScale('200', '0.02', '0.05'),
            $this->store,
            $scheme,
            new MockClock('2026-12-14T09:00:00+09:00'),
        );

        self::assertNull($use->execute());
    }

    public function testThePageNeverAsksTheWeatherSource(): void
    {
        $this->keep(['2026-12-14' => 'calm_good']);

        $this->use('1')->execute();

        self::assertSame(0, $this->provider->calls);
    }

    public function testTheStageOfTheCategoryOfEachComingDay(): void
    {
        $this->keep(['2026-12-14' => 'calm_good', '2026-12-15' => 'strong_poor']);
        $this->addCount('2026-11-01', 'calm_good', Direction::Departure, 1000, 5);
        $this->addCount('2026-11-02', 'calm_good', Direction::Arrival, 1000, 5);
        $this->addCount('2026-11-03', 'strong_poor', Direction::Departure, 400, 100);
        $this->addCount('2026-11-04', 'strong_poor', Direction::Arrival, 300, 9);

        $view = $this->use('1')->execute();

        self::assertNotNull($view);
        self::assertTrue($view->available);
        self::assertCount(2, $view->days);
        self::assertSame(['2026-12-14', OutlookStage::Few, OutlookStage::Few], [$view->days[0]->day->toString(), $view->days[0]->departure, $view->days[0]->arrival]);
        // 100 of 400 departures: many. 9 of 300 arrivals (3%): some.
        self::assertSame(['2026-12-15', OutlookStage::Many, OutlookStage::Some], [$view->days[1]->day->toString(), $view->days[1]->departure, $view->days[1]->arrival]);
        self::assertNotNull($view->fetchedAt);
    }

    public function testTheMonthsOfTheSameCategoryAreAddedTogether(): void
    {
        $this->keep(['2026-12-14' => 'calm_good']);
        $this->addCount('2026-10-01', 'calm_good', Direction::Departure, 150, 3);
        $this->addCount('2026-11-01', 'calm_good', Direction::Departure, 150, 3);

        self::assertSame(OutlookStage::Some, $this->use('1')->execute()?->days[0]->departure);
    }

    public function testTheMonthThatIsStillRunningIsNotUsed(): void
    {
        // The day-by-day change of a running month would show one day's counts.
        $this->repository->last = ServiceDate::fromString('2026-12-13');
        $this->keep(['2026-12-14' => 'calm_good']);
        $this->addCount('2026-12-01', 'calm_good', Direction::Departure, 1000, 500);

        self::assertNull($this->use('1')->execute()?->days[0]->departure);
    }

    public function testNothingIsUsedBeforeAnyDayIsCounted(): void
    {
        $this->repository->last = null;
        $this->keep(['2026-12-14' => 'calm_good']);
        $this->addCount('2026-11-01', 'calm_good', Direction::Departure, 1000, 500);

        self::assertNull($this->use('1')->execute()?->days[0]->departure);
    }

    public function testTooFewCountsGiveNoStage(): void
    {
        $this->keep(['2026-12-14' => 'strong_poor']);
        $this->addCount('2026-11-01', 'strong_poor', Direction::Departure, 199, 100);

        $day = $this->use('1')->execute()?->days[0];

        self::assertNotNull($day);
        self::assertNull($day->departure, 'Under the minimum of flights: no stage.');
        self::assertNull($day->arrival, 'A category never counted: no stage.');
    }

    public function testOnlyTheComingSevenDaysAreShown(): void
    {
        $this->keep(['2026-12-13' => 'calm_good', '2026-12-14' => 'calm_good', '2026-12-20' => 'calm_good', '2026-12-21' => 'calm_good']);

        $view = $this->use('1')->execute();
        self::assertNotNull($view);

        // Yesterday (13th) and the 8th day (21st) are out; today and the 7th day (20th) are in.
        self::assertSame(['2026-12-14', '2026-12-20'], array_map(static fn ($d): string => $d->day->toString(), $view->days));
    }

    public function testNothingKeptMeansUnavailable(): void
    {
        $view = $this->use('1')->execute();

        self::assertNotNull($view);
        self::assertFalse($view->available);
        self::assertSame([], $view->days);
    }

    public function testAForecastMadeWithOtherThresholdsIsNotUsed(): void
    {
        $this->store->save(['2026-12-14' => 'calm_good'], new \DateTimeImmutable('2026-12-14T00:00:00+00:00'), '30-45-3000');

        self::assertFalse($this->use('1')->execute()?->available);
    }

    public function testCountsMadeWithOtherThresholdsAreNotUsed(): void
    {
        $this->keep(['2026-12-14' => 'calm_good']);
        $this->addCount('2026-11-01', 'calm_good', Direction::Departure, 1000, 500, '30-45-3000');

        self::assertNull($this->use('1')->execute()?->days[0]->departure);
    }

    public function testAnUnknownKeptCategoryIsNotShownAsTooFewCounts(): void
    {
        $this->keep(['2026-12-14' => 'no_such_category', '2026-12-15' => 'calm_good']);

        $view = $this->use('1')->execute();
        self::assertNotNull($view);

        self::assertSame(['2026-12-15'], array_map(static fn ($d): string => $d->day->toString(), $view->days));
    }

    public function testAKeptForecastWithNoDayOfTheComingWeekIsUnavailable(): void
    {
        $this->keep(['2026-12-01' => 'calm_good']);

        self::assertFalse($this->use('1')->execute()?->available);
    }

    /**
     * @param array<string, string> $categories
     */
    private function keep(array $categories): void
    {
        $this->store->save($categories, new \DateTimeImmutable('2026-12-14T00:00:00+00:00'), '40-55-5000');
    }

    private function addCount(string $day, string $category, Direction $direction, int $scheduled, int $cancelled, string $scheme = '40-55-5000'): void
    {
        $category = WeatherCategory::fromKey($category) ?? throw new \LogicException('A test category.');
        $date = ServiceDate::fromString($day);
        $last = $this->repository->last;
        $this->repository->last = null;
        $this->repository->addDay($date, [new DayOutcome($direction, $scheduled, $cancelled)], new DayCategory($category, $scheme));
        $this->repository->last = $last;
    }

    private function use(string $enabled): GetWeatherOutlook
    {
        $scheme = new WeatherCategoryScheme('40', '55', '5000');

        return new GetWeatherOutlook(
            new DayWeatherCategorizer(new WeatherSwitch($enabled), $scheme, $this->provider, new RecordingLogger()),
            $this->repository,
            new OutlookStageScale('200', '0.02', '0.05'),
            $this->store,
            $scheme,
            new MockClock('2026-12-14T09:00:00+09:00'),
        );
    }
}
