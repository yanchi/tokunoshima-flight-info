<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CountingStaleness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CountingStalenessTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string}> valid, setting
     */
    public static function settings(): iterable
    {
        yield 'the smallest' => [true, '2'];
        yield 'the default' => [true, '7'];
        yield 'the largest' => [true, '31'];
        yield 'empty' => [false, ''];
        yield 'zero' => [false, '0'];
        yield 'one day would flicker every night' => [false, '1'];
        yield 'too large' => [false, '32'];
        yield 'negative' => [false, '-7'];
        yield 'leading zero' => [false, '07'];
        yield 'decimal' => [false, '7.0'];
        yield 'space' => [false, ' 7'];
        yield 'text' => [false, 'seven'];
    }

    #[DataProvider('settings')]
    public function testAcceptsOnlyTwoToThirtyOneDays(bool $valid, string $setting): void
    {
        self::assertSame($valid, new CountingStaleness($setting)->isValid());
    }

    public function testStaleOnlyWhenMoreThanTheSetDaysHavePassed(): void
    {
        $staleness = new CountingStaleness('7');
        // Across a month and a year.
        $last = ServiceDate::fromString('2027-12-28');

        self::assertFalse($staleness->isStale($last, ServiceDate::fromString('2028-01-04')));
        self::assertTrue($staleness->isStale($last, ServiceDate::fromString('2028-01-05')));
    }

    public function testNeverStaleBeforeAnyDayIsCountedOrWithAnInvalidSetting(): void
    {
        $today = ServiceDate::fromString('2028-01-05');

        self::assertFalse(new CountingStaleness('7')->isStale(null, $today));
        self::assertFalse(new CountingStaleness('x')->isStale(ServiceDate::fromString('2020-01-01'), $today));
    }
}
