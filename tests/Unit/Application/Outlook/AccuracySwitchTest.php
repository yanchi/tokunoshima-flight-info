<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Outlook\WeatherSwitch;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStageScale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccuracySwitchTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, string, string}> enabled, accuracy, outlook, weather
     */
    public static function cases(): iterable
    {
        yield 'everything on' => [true, '1', '1', '1'];
        yield 'the setting is empty' => [false, '', '1', '1'];
        yield 'the setting is "true", not "1"' => [false, 'true', '1', '1'];
        yield 'the outlook page is not shown' => [false, '1', '', '1'];
        yield 'the weather is off' => [false, '1', '1', ''];
    }

    #[DataProvider('cases')]
    public function testEnabledOnlyWhenEveryConditionHolds(bool $enabled, string $accuracy, string $outlook, string $weather): void
    {
        $visibility = new OutlookVisibility(new OutlookSwitch($outlook), new OperationSwitch('1'), new OutlookStageScale('200', '0.02', '0.05'), new CancellationDefinition('cancelled'), new CountingStaleness('7'));

        self::assertSame($enabled, (new AccuracySwitch($accuracy, $visibility, new WeatherSwitch($weather)))->isEnabled());
    }

    public function testNotEnabledWhenTheOutlookPageHasAnInvalidSetting(): void
    {
        $visibility = new OutlookVisibility(new OutlookSwitch('1'), new OperationSwitch('1'), new OutlookStageScale('200', '0.5', '0.1'), new CancellationDefinition('cancelled'), new CountingStaleness('7'));

        self::assertFalse((new AccuracySwitch('1', $visibility, new WeatherSwitch('1')))->isEnabled());
    }
}
