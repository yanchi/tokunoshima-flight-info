<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\UseCase\GetOutlook;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Tests\Support\InMemoryOutlookRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TEST ONLY numbers.
 */
final class GetOutlookTest extends TestCase
{
    private InMemoryOutlookRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
    }

    public function testNullWhileDisabled(): void
    {
        self::assertNull($this->use('')->execute());
    }

    public function testTheSameCalendarMonthOfDifferentYearsIsAddedTogether(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 150, 3, 30);
        $this->repository->seed(2027, 12, Direction::Departure, 100, 5, 20);

        $view = $this->use('1')->execute();
        self::assertNotNull($view);
        $cell = $view->months[12]['departure'];

        self::assertSame(250, $cell->scheduledFlights);
        self::assertSame(8, $cell->cancelledFlights);
        self::assertSame(50, $cell->countedDays);
        self::assertSame([2026, 2027], $cell->years);
        self::assertSame(OutlookStage::Some, $cell->stage);
    }

    public function testUnderTheMinimumNeitherNumbersNorStageAreReturned(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 199, 100, 30);

        $view = $this->use('1')->execute();
        self::assertNotNull($view);
        $cell = $view->months[12]['departure'];

        self::assertFalse($cell->isSufficient());
        self::assertNull($cell->scheduledFlights);
        self::assertNull($cell->cancelledFlights);
        self::assertNull($cell->stage);
    }

    public function testMonthsWithoutACountAreLeftOut(): void
    {
        $this->repository->seed(2026, 12, Direction::Arrival, 300, 0, 30);

        $view = $this->use('1')->execute();

        self::assertNotNull($view);
        self::assertSame([12], array_keys($view->months));
        self::assertArrayNotHasKey('departure', $view->months[12]);
        self::assertSame(OutlookStage::Few, $view->months[12]['arrival']->stage);
    }

    public function testInvalidBoundariesShowNothingAtAll(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 1000, 500, 30);
        $this->repository->last = ServiceDate::fromString('2028-01-05');

        // Not "too few counts" for a wrong reason: the page is not shown.
        self::assertNull($this->build('1', '1', new OutlookStageScale('200', '0.5', '0.1'))->execute());
    }

    public function testNothingIsShownWhileOperationStatusIsOff(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 300, 3, 30);
        $this->repository->last = ServiceDate::fromString('2028-01-05');

        self::assertNull($this->build('1', '')->execute());
    }

    public function testNothingIsShownWithoutADefinitionOfACancellation(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 300, 3, 30);
        $this->repository->last = ServiceDate::fromString('2028-01-05');

        self::assertNull($this->build('1', '1', null, '')->execute());
        self::assertNull($this->build('1', '1', null, 'no_such_status')->execute());
    }

    /**
     * @return iterable<string, array{int, int, string, string}> year, month, day before the last day, the last day
     */
    public static function lastDays(): iterable
    {
        yield '31-day month' => [2027, 12, '2027-12-30', '2027-12-31'];
        yield '30-day month' => [2027, 11, '2027-11-29', '2027-11-30'];
        yield 'February of a common year' => [2027, 2, '2027-02-27', '2027-02-28'];
        yield 'February of a leap year' => [2028, 2, '2028-02-28', '2028-02-29'];
    }

    #[DataProvider('lastDays')]
    public function testAMonthIsAddedOnTheDayItsLastDayIsCounted(int $year, int $month, string $before, string $lastDay): void
    {
        $this->repository->seed($year, $month, Direction::Departure, 300, 3, 28);

        self::assertSame([], $this->use('1', $before)->execute()?->months);
        $view = $this->use('1', $lastDay)->execute();
        self::assertNotNull($view);
        self::assertArrayHasKey($month, $view->months);
    }

    public function testAMonthWhoseLastDayWasNeverCountedIsAddedOnceALaterDayIs(): void
    {
        $this->repository->seed(2027, 11, Direction::Departure, 300, 3, 29);

        // 2027-11-30 was skipped; the first day counted afterwards is 12-02.
        $view = $this->use('1', '2027-12-02')->execute();

        self::assertNotNull($view);
        self::assertArrayHasKey(11, $view->months);
    }

    public function testTheRunningMonthAndLaterOnesAreLeftOut(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 300, 3, 30);
        $this->repository->seed(2027, 12, Direction::Departure, 20, 1, 5);

        // The last day counted is in the middle of December 2027.
        $view = $this->use('1', '2027-12-15')->execute();

        self::assertNotNull($view);
        self::assertSame([2026], $view->months[12]['departure']->years);
        self::assertSame(300, $view->months[12]['departure']->scheduledFlights);
    }

    public function testAMonthWithOnlyTheRunningMonthIsNotShownAtAll(): void
    {
        $this->repository->seed(2027, 12, Direction::Departure, 300, 3, 30);

        $view = $this->use('1', '2027-12-30')->execute();

        self::assertNotNull($view);
        self::assertSame([], $view->months);
        self::assertNull($view->latestYear);
    }

    public function testAMonthIsAddedOnlyOnceItsLastDayIsCounted(): void
    {
        $this->repository->seed(2027, 12, Direction::Departure, 300, 3, 30);

        // The calendar may already say January, but the 31st is not counted yet:
        // showing the month now and again after the 31st would reveal that day.
        self::assertSame([], $this->use('1', '2027-12-30')->execute()?->months);
        $view = $this->use('1', '2027-12-31')->execute();

        self::assertNotNull($view);
        self::assertArrayHasKey(12, $view->months);
        self::assertSame([2027, 12], [$view->latestYear, $view->latestMonth]);
    }

    public function testNothingIsShownBeforeAnyDayIsCounted(): void
    {
        $this->repository->seed(2027, 12, Direction::Departure, 300, 3, 30);
        $this->repository->last = null;

        $view = $this->build('1', '1')->execute();

        self::assertNotNull($view);
        self::assertSame([], $view->months);
    }

    public function testTheNewestIncludedMonthIsReported(): void
    {
        $this->repository->seed(2026, 12, Direction::Departure, 300, 3, 30);
        $this->repository->seed(2027, 11, Direction::Arrival, 300, 3, 30);

        $view = $this->use('1', '2028-01-05')->execute();

        self::assertSame([2027, 11], [$view?->latestYear, $view?->latestMonth]);
    }

    /**
     * @return iterable<string, array{bool, string}> stale, now (the last day counted is 2028-01-05)
     */
    public static function staleness(): iterable
    {
        yield 'the next day' => [false, '2028-01-06T09:00:00+09:00'];
        yield 'exactly 7 days' => [false, '2028-01-12T23:59:59+09:00'];
        yield '8 days, from midnight in Japan' => [true, '2028-01-13T00:00:00+09:00'];
        yield 'the same instant written in UTC' => [true, '2028-01-12T15:00:00+00:00'];
    }

    #[DataProvider('staleness')]
    public function testSaysWhenTheCountingHasStopped(bool $stale, string $now): void
    {
        $this->repository->last = ServiceDate::fromString('2028-01-05');

        self::assertSame($stale, $this->build('1', '1', now: $now)->execute()?->stale);
    }

    public function testNothingIsCalledStaleBeforeAnyDayIsCounted(): void
    {
        $this->repository->last = null;

        self::assertFalse($this->build('1', '1', now: '2030-01-01T00:00:00+09:00')->execute()?->stale);
    }

    private function use(string $enabled, string $lastCounted = '2028-01-05'): GetOutlook
    {
        $this->repository->last = ServiceDate::fromString($lastCounted);
        $this->repository->started = ServiceDate::fromString('2026-12-01');

        return $this->build($enabled, '1');
    }

    private function build(string $enabled, string $operation, ?OutlookStageScale $scale = null, string $definition = 'cancelled', string $now = '2028-01-06T09:00:00+09:00'): GetOutlook
    {
        $scale ??= new OutlookStageScale('200', '0.02', '0.05');

        return new GetOutlook(new OutlookVisibility(new OutlookSwitch($enabled), new OperationSwitch($operation), $scale, new CancellationDefinition($definition), new CountingStaleness('7')), $this->repository, $scale, new CountingStaleness('7'), new MockClock($now));
    }
}
