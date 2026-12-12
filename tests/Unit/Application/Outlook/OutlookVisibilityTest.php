<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Outlook;

use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\OutlookStageScale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutlookVisibilityTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, string, string, string, string, string}> visible, outlook, operation, definition, min, low, high
     */
    public static function cases(): iterable
    {
        yield 'everything set' => [true, '1', '1', 'cancelled', '200', '0.02', '0.05'];
        yield 'the feature is off' => [false, '', '1', 'cancelled', '200', '0.02', '0.05'];
        yield 'the feature is "true", not "1"' => [false, 'true', '1', 'cancelled', '200', '0.02', '0.05'];
        yield 'operation status is off' => [false, '1', '', 'cancelled', '200', '0.02', '0.05'];
        yield 'no cancellation is defined' => [false, '1', '1', '', '200', '0.02', '0.05'];
        yield 'an unknown status is defined' => [false, '1', '1', 'no_such_status', '200', '0.02', '0.05'];
        yield 'the minimum is invalid' => [false, '1', '1', 'cancelled', '0', '0.02', '0.05'];
        yield 'the boundaries are reversed' => [false, '1', '1', 'cancelled', '200', '0.5', '0.1'];
    }

    #[DataProvider('cases')]
    public function testShownOnlyWhenEveryConditionHolds(bool $visible, string $outlook, string $operation, string $definition, string $min, string $low, string $high): void
    {
        $visibility = new OutlookVisibility(new OutlookSwitch($outlook), new OperationSwitch($operation), new OutlookStageScale($min, $low, $high), new CancellationDefinition($definition));

        self::assertSame($visible, $visibility->isVisible());
    }
}
