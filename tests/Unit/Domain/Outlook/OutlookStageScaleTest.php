<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The boundaries are test values, not the operator's.
 */
final class OutlookStageScaleTest extends TestCase
{
    public function testBoundariesBelongToTheHigherStage(): void
    {
        $scale = new OutlookStageScale('200', '0.02', '0.05');

        self::assertSame(OutlookStage::Few, $scale->stageFor(1000, 19));
        self::assertSame(OutlookStage::Some, $scale->stageFor(1000, 20));
        self::assertSame(OutlookStage::Some, $scale->stageFor(1000, 49));
        self::assertSame(OutlookStage::Many, $scale->stageFor(1000, 50));
    }

    public function testNoCancellationIsFew(): void
    {
        self::assertSame(OutlookStage::Few, new OutlookStageScale('200', '0.02', '0.05')->stageFor(200, 0));
    }

    public function testTooFewFlightsGiveNoStage(): void
    {
        $scale = new OutlookStageScale('200', '0.02', '0.05');

        self::assertNull($scale->stageFor(199, 100));
        self::assertSame(OutlookStage::Many, $scale->stageFor(200, 100));
    }

    public function testMoreCancelledThanScheduledGivesNoStage(): void
    {
        self::assertNull(new OutlookStageScale('1', '0.02', '0.05')->stageFor(10, 11));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'low equals high' => ['200', '0.05', '0.05'];
        yield 'low above high' => ['200', '0.1', '0.05'];
        yield 'above one' => ['200', '0.02', '1.5'];
        yield 'zero low' => ['200', '0', '0.05'];
        yield 'not a number' => ['200', 'abc', '0.05'];
        yield 'empty' => ['200', '', ''];
        yield 'no minimum' => ['', '0.02', '0.05'];
        yield 'zero minimum' => ['0', '0.02', '0.05'];
    }

    #[DataProvider('invalid')]
    public function testInvalidSettingsShowNothing(string $min, string $low, string $high): void
    {
        $scale = new OutlookStageScale($min, $low, $high);

        self::assertFalse($scale->isValid());
        self::assertNull($scale->minFlights());
        self::assertNull($scale->stageFor(10000, 5000));
    }
}
