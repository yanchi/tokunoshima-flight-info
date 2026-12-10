<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Gate;

use App\Application\DTO\TimetableEntry;
use App\Application\Gate\ComparedPeriod;
use App\Application\Gate\TimetableGateState;
use App\Application\Gate\TimetableGateVersion;
use App\Application\Gate\TimetablePublication;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Flight\Weekday;
use App\Tests\Support\FictionalTimetable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * 2026-11-16 is a Monday. TEST ONLY data.
 */
final class TimetablePublicationTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['true'])]
    public function testKeepsTheGateUnlessExactlySwitchedOn(string $value): void
    {
        $publication = new TimetablePublication($value);

        self::assertFalse($publication->isAutomatic());
        self::assertNull($this->period($publication, [self::everyMonday()]));
        self::assertSame('2026-11-16 2026-11-20', self::format($publication->period(self::gate([]), Direction::Departure, null, self::today())));
    }

    public function testPublishesAnUnbrokenRunOfDaysFromTodayWithoutAVersion(): void
    {
        // Monday to Wednesday, a gap on Thursday, then Friday again.
        $entries = array_map(
            static fn (Weekday $weekday): TimetableEntry => FictionalTimetable::departure('ZZ1001', $weekday, '09:00', validTo: '2027-01-04'),
            [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Friday],
        );

        self::assertSame('2026-11-16 2026-11-18', self::format($this->period(new TimetablePublication('1'), $entries)));
    }

    public function testStartsAtTheFirstDayWithAFlight(): void
    {
        $entry = FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00', validFrom: '2026-11-17', validTo: '2026-11-30');

        self::assertSame('2026-11-23 2026-11-23', self::format($this->period(new TimetablePublication('1'), [$entry])));
    }

    public function testPublishesNothingWithoutAFlightAhead(): void
    {
        $entry = FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00', validTo: '2026-11-15');

        self::assertNull($this->period(new TimetablePublication('1'), [$entry]));
        self::assertNull($this->period(new TimetablePublication('1'), []));
        self::assertNull((new TimetablePublication('1'))->period(null, Direction::Departure, null, self::today()));
    }

    public function testADirectionWithdrawnByHandStaysOut(): void
    {
        $publication = new TimetablePublication('1');
        $fetch = FictionalTimetable::fetch(Direction::Departure, '2026-11-15T20:00:00+00:00', [self::everyMonday()]);

        self::assertNull($publication->period(self::gate([Direction::Departure]), Direction::Departure, $fetch, self::today()));
        self::assertNotNull($publication->period(self::gate([Direction::Arrival]), Direction::Departure, $fetch, self::today()));
    }

    /**
     * @param list<TimetableEntry> $entries
     */
    private function period(TimetablePublication $publication, array $entries): ?ComparedPeriod
    {
        $fetch = FictionalTimetable::fetch(Direction::Departure, '2026-11-15T20:00:00+00:00', $entries);

        return $publication->period(null, Direction::Departure, $fetch, self::today());
    }

    private static function everyMonday(): TimetableEntry
    {
        return FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00');
    }

    private static function today(): ServiceDate
    {
        return ServiceDate::fromString('2026-11-16');
    }

    /**
     * @param list<Direction> $withdrawn
     */
    private static function gate(array $withdrawn): TimetableGateState
    {
        $settings = FictionalTimetable::settings('2026-11-16', '2026-11-20');

        return new TimetableGateState(new TimetableGateVersion(1, $settings, new \DateTimeImmutable('2026-11-15T20:00:00+00:00')), $withdrawn);
    }

    private static function format(?ComparedPeriod $period): string
    {
        return null === $period ? 'none' : $period->from->toString().' '.$period->to->toString();
    }
}
