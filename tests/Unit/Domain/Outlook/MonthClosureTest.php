<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\MonthClosure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthClosureTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, ?string, bool}> year, month, last day counted, over
     */
    public static function cases(): iterable
    {
        yield 'nothing counted yet' => [2027, 12, null, false];
        yield 'a day before the last day' => [2027, 12, '2027-12-30', false];
        yield 'the last day of a 31-day month' => [2027, 12, '2027-12-31', true];
        yield 'a later month' => [2027, 12, '2028-01-05', true];
        yield 'the last day of a 30-day month' => [2027, 11, '2027-11-30', true];
        yield 'the day before' => [2027, 11, '2027-11-29', false];
        yield 'February of a common year' => [2027, 2, '2027-02-28', true];
        yield 'February of a leap year, the 28th' => [2028, 2, '2028-02-28', false];
        yield 'February of a leap year, the 29th' => [2028, 2, '2028-02-29', true];
        yield 'a month after the last day counted' => [2028, 1, '2027-12-31', false];
    }

    #[DataProvider('cases')]
    public function testAMonthIsOverOnceItsLastDayIsCounted(int $year, int $month, ?string $lastCounted, bool $over): void
    {
        self::assertSame($over, MonthClosure::isOver($year, $month, null === $lastCounted ? null : ServiceDate::fromString($lastCounted)));
    }
}
