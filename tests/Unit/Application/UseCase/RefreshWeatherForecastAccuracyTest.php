<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\DTO\DayCategory;
use App\Application\DTO\DayOutcome;
use App\Application\DTO\StageNote;
use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Outlook\WeatherSwitch;
use App\Application\Port\OperationLockInterface;
use App\Application\UseCase\GetWeatherOutlook;
use App\Application\UseCase\RefreshWeatherForecast;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Tests\Support\InMemoryOutlookRepository;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StubWeatherProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY numbers (specs/004-outlook-accuracy). "Now" is 2026-12-14 09:00
 * JST, so the day to note is 2026-12-15. calm_good has counts for a "few"
 * departure stage and a "some" arrival stage; strong_poor has too few counts.
 */
final class RefreshWeatherForecastAccuracyTest extends TestCase
{
    private const NOW = '2026-12-14T09:00:00+09:00';

    private InMemoryOutlookRepository $repository;
    private StubWeatherProvider $provider;
    private WeatherForecastStore $store;
    private PassThroughOperationLock $lock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
        $this->provider = new StubWeatherProvider();
        $this->lock = new PassThroughOperationLock();
        $this->provider->lock = $this->lock;
        $this->logger = new RecordingLogger();
        $this->store = new WeatherForecastStore(new ArrayAdapter(), new MockClock(self::NOW), '43200');
        $this->repository->last = ServiceDate::fromString('2027-01-05');
        $this->addCounts('2026-11-01', Direction::Departure, 1000, 5);
        $this->addCounts('2026-11-02', Direction::Arrival, 1000, 30);
    }

    public function testNotesTheStagesOfTomorrowWhenEnabled(): void
    {
        $this->giveCalmDays();

        self::assertSame(2, $this->refresh()->execute());

        self::assertEqualsCanonicalizing(
            ['2026-12-15 departure few 40-55-5000 0.02-0.05', '2026-12-15 arrival some 40-55-5000 0.02-0.05'],
            $this->notes(),
        );
    }

    public function testNothingIsNotedOrDeletedWhileDisabled(): void
    {
        $this->giveCalmDays();
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Arrival, OutlookStage::Many, '40-55-5000', '0.02-0.05'));
        $writes = $this->repository->noteWrites;

        $this->refresh(accuracy: '')->execute();

        // The note that was there stays (specs/004 (c)): nothing is written or deleted.
        self::assertSame(['2026-12-15 arrival many 40-55-5000 0.02-0.05'], $this->notes());
        self::assertSame($writes, $this->repository->noteWrites);
    }

    public function testNothingIsNotedWhenTheOutlookPageIsNotShown(): void
    {
        $this->giveCalmDays();

        $this->refresh(outlook: '')->execute();

        self::assertSame([], $this->notes());
    }

    public function testNothingIsNotedWhenTheWeatherIsOff(): void
    {
        $this->giveCalmDays();

        $this->refresh(weather: '')->execute();

        self::assertSame([], $this->notes());
    }

    public function testADirectionWithoutAStageIsNotNotedAndItsOldNoteIsDeleted(): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Departure, OutlookStage::Many, '40-55-5000', '0.02-0.05'));
        // strong_poor has no counts: no stage for either direction.
        $this->provider->give('2026-12-14', 60.0, 1000.0);
        $this->provider->give('2026-12-15', 60.0, 1000.0);

        $this->refresh()->execute();

        self::assertSame([], $this->notes());
    }

    public function testADayMissingFromTheForecastIsNotNotedAndItsOldNoteIsDeleted(): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Arrival, OutlookStage::Many, '40-55-5000', '0.02-0.05'));
        $this->provider->give('2026-12-14', 10.0, 20000.0);

        $this->refresh()->execute();

        self::assertSame([], $this->notes());
    }

    public function testAFailureToFetchTheWeatherKeepsTheNotes(): void
    {
        $this->giveCalmDays();
        $this->refresh()->execute();
        $before = $this->notes();
        $this->provider->fail = true;

        self::assertNull($this->refresh()->execute());

        self::assertSame($before, $this->notes());
    }

    public function testANewUpdateOverwritesTheNoteOfTheSameDayAndDirection(): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Departure, OutlookStage::Many, '40-55-5000', '0.02-0.05'));
        $this->giveCalmDays();

        $this->refresh()->execute();

        // The old "many" is replaced by "few", and the arrival is added.
        self::assertEqualsCanonicalizing(
            ['2026-12-15 departure few 40-55-5000 0.02-0.05', '2026-12-15 arrival some 40-55-5000 0.02-0.05'],
            $this->notes(),
        );
    }

    public function testAnUpdateWithoutAStageDeletesTheOldNotes(): void
    {
        $this->giveCalmDays();
        $this->refresh()->execute();
        // The next update says strong_poor for tomorrow: too few counts, so no stage.
        $this->provider->days = [];
        $this->provider->give('2026-12-14', 10.0, 20000.0);
        $this->provider->give('2026-12-15', 60.0, 1000.0);

        $this->refresh()->execute();

        self::assertSame([], $this->notes());
    }

    public function testAForecastThatCannotBeKeptLeavesTheNotes(): void
    {
        $this->giveCalmDays();
        $this->refresh()->execute();
        $before = $this->notes();
        $item = new ArrayAdapter()->getItem('x');
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->method('save')->willReturn(false);
        $this->store = new WeatherForecastStore($cache, new MockClock(self::NOW), '43200');

        self::assertNull($this->refresh()->execute());

        self::assertSame($before, $this->notes());
    }

    public function testAForecastThatCannotBeReadBackRightAfterItWasKeptLeavesTheNotes(): void
    {
        $this->giveCalmDays();
        $this->refresh()->execute();
        $before = $this->notes();
        // It is saved (true) but not found when read: not "no stage", a failure.
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new ArrayAdapter()->getItem('x'));
        $cache->method('save')->willReturn(true);
        $this->store = new WeatherForecastStore($cache, new MockClock(self::NOW), '43200');

        self::assertSame(2, $this->refresh()->execute());

        self::assertSame($before, $this->notes());
    }

    public function testTomorrowIsTheJapaneseDayJustBeforeTheDateLine(): void
    {
        // 14:59 UTC on the 14th is 23:59 JST on the 14th: tomorrow is the 15th.
        $now = '2026-12-14T14:59:00+00:00';
        $this->store = new WeatherForecastStore(new ArrayAdapter(), new MockClock($now), '43200');
        foreach (['2026-12-14', '2026-12-15'] as $day) {
            $this->provider->give($day, 10.0, 20000.0);
        }

        $this->refresh(now: $now)->execute();

        self::assertEqualsCanonicalizing(
            ['2026-12-15 departure few 40-55-5000 0.02-0.05', '2026-12-15 arrival some 40-55-5000 0.02-0.05'],
            $this->notes(),
        );
    }

    public function testTomorrowIsTheJapaneseDayAcrossTheDateLine(): void
    {
        // 15:30 UTC on the 14th is 00:30 JST on the 15th: tomorrow is the 16th.
        $now = '2026-12-14T15:30:00+00:00';
        $this->store = new WeatherForecastStore(new ArrayAdapter(), new MockClock($now), '43200');
        foreach (['2026-12-15', '2026-12-16'] as $day) {
            $this->provider->give($day, 10.0, 20000.0);
        }

        $this->refresh(now: $now)->execute();

        self::assertEqualsCanonicalizing(
            ['2026-12-16 departure few 40-55-5000 0.02-0.05', '2026-12-16 arrival some 40-55-5000 0.02-0.05'],
            $this->notes(),
        );
    }

    public function testTheNoteIsWrittenInsideTheLockAndTheWeatherIsFetchedOutsideIt(): void
    {
        $this->giveCalmDays();
        $lock = new class($this->repository) implements OperationLockInterface {
            public int $runs = 0;
            public int $writesBefore = -1;
            public int $writesAfter = -1;

            public function __construct(private readonly InMemoryOutlookRepository $repository)
            {
            }

            public function runExclusively(callable $callback): mixed
            {
                ++$this->runs;
                $this->writesBefore = $this->repository->noteWrites;
                try {
                    return $callback();
                } finally {
                    $this->writesAfter = $this->repository->noteWrites;
                }
            }
        };

        $this->refresh(lock: $lock)->execute();

        self::assertSame(1, $lock->runs);
        self::assertSame(0, $lock->writesBefore);
        self::assertGreaterThan(0, $lock->writesAfter);
        self::assertSame(1, $this->provider->calls);
        self::assertSame(0, $this->provider->callsUnderLock);
    }

    public function testAFailureOfTheLockMeansNoNoteAndNoChangeOfTheResult(): void
    {
        $this->giveCalmDays();
        $lock = new class implements OperationLockInterface {
            public function runExclusively(callable $callback): mixed
            {
                throw new \RuntimeException('ZZ2001 テスト用の失敗: 便名 JL0000', 7);
            }
        };

        self::assertSame(2, $this->refresh(lock: $lock)->execute());

        self::assertSame([], $this->notes());
        self::assertNotNull($this->store->read());
        $this->assertLoggedOnlyTheClassAndTheCode();
    }

    public function testAFailureToWriteTheNoteChangesNeitherTheResultNorTheKeptForecast(): void
    {
        $this->giveCalmDays();
        $this->repository->failNoteSave = true;

        self::assertSame(2, $this->refresh()->execute());

        self::assertNotNull($this->store->read());
        $this->assertLoggedOnlyTheClassAndTheCode();
    }

    private function assertLoggedOnlyTheClassAndTheCode(): void
    {
        $errors = array_values(array_filter($this->logger->records, static fn (array $r): bool => 'error' === $r['level']));
        self::assertCount(1, $errors);
        self::assertSame(['exception', 'code'], array_keys($errors[0]['context']));
        self::assertStringNotContainsString('JL0000', json_encode($errors[0], \JSON_UNESCAPED_UNICODE) ?: '');
        self::assertStringNotContainsString('ZZ2001', json_encode($errors[0], \JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function giveCalmDays(): void
    {
        $this->provider->give('2026-12-14', 10.0, 20000.0);
        $this->provider->give('2026-12-15', 10.0, 20000.0);
    }

    /**
     * @return list<string> "day direction stage scheme scale" of each note
     */
    private function notes(): array
    {
        return array_map(
            static fn (StageNote $n): string => \sprintf('%s %s %s %s %s', $n->day->toString(), $n->direction->value, $n->stage->value, $n->scheme, $n->scale),
            $this->repository->notes,
        );
    }

    private function addCounts(string $day, Direction $direction, int $scheduled, int $cancelled): void
    {
        $last = $this->repository->last;
        $this->repository->last = null;
        $category = WeatherCategory::fromKey('calm_good') ?? throw new \LogicException('A test category.');
        $this->repository->addDay(ServiceDate::fromString($day), [new DayOutcome($direction, $scheduled, $cancelled)], new DayCategory($category, '40-55-5000'));
        $this->repository->last = $last;
    }

    private function refresh(string $accuracy = '1', string $outlook = '1', string $weather = '1', ?OperationLockInterface $lock = null, string $now = self::NOW): RefreshWeatherForecast
    {
        $scheme = new WeatherCategoryScheme('40', '55', '5000');
        $scale = new OutlookStageScale('200', '0.02', '0.05');
        $clock = new MockClock($now);
        $categorizer = new DayWeatherCategorizer(new WeatherSwitch($weather), $scheme, $this->provider, new RecordingLogger());
        $visibility = new OutlookVisibility(new OutlookSwitch($outlook), new OperationSwitch('1'), $scale, new CancellationDefinition('cancelled'), new CountingStaleness('7'));

        return new RefreshWeatherForecast(
            $categorizer,
            $this->store,
            $scheme,
            $clock,
            $this->logger,
            new AccuracySwitch($accuracy, $visibility, new WeatherSwitch($weather)),
            new GetWeatherOutlook($categorizer, $this->repository, $scale, $this->store, $scheme, $clock),
            $scale,
            $this->repository,
            $lock ?? $this->lock,
        );
    }
}
