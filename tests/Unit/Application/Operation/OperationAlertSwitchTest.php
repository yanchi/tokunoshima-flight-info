<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Operation;

use App\Application\Operation\OperationAlertSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationAlertSwitchTest extends TestCase
{
    public function testIsOnOnlyForExactlyOne(): void
    {
        self::assertTrue(new OperationAlertSwitch('1')->isEnabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function offValues(): iterable
    {
        yield 'unset' => [''];
        yield 'zero' => ['0'];
        yield 'true' => ['true'];
        yield 'padded' => ['1 '];
        yield 'yes' => ['yes'];
    }

    #[DataProvider('offValues')]
    public function testEverythingElseIsOff(string $value): void
    {
        self::assertFalse(new OperationAlertSwitch($value)->isEnabled());
    }
}
