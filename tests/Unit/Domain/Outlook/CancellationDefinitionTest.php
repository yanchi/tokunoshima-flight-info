<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Flight\OperationStatus;
use App\Domain\Outlook\CancellationDefinition;
use PHPUnit\Framework\TestCase;

final class CancellationDefinitionTest extends TestCase
{
    public function testEmptySettingCountsNothing(): void
    {
        $definition = new CancellationDefinition('');

        self::assertTrue($definition->isEmpty());
        self::assertFalse($definition->isInvalid());
        foreach (OperationStatus::cases() as $status) {
            self::assertFalse($definition->isCancellation($status));
        }
    }

    public function testListedStatusesCountAndSpacesAreIgnored(): void
    {
        $definition = new CancellationDefinition(' cancelled , postponed_tomorrow ');

        self::assertFalse($definition->isEmpty());
        self::assertTrue($definition->isCancellation(OperationStatus::Cancelled));
        self::assertTrue($definition->isCancellation(OperationStatus::PostponedTomorrow));
        self::assertFalse($definition->isCancellation(OperationStatus::Delayed));
    }

    public function testNoStatusIsNeverACancellation(): void
    {
        self::assertFalse(new CancellationDefinition('cancelled')->isCancellation(null));
    }

    public function testAValueThatIsNotAStatusMakesTheWholeDefinitionUnusable(): void
    {
        $definition = new CancellationDefinition('cancelled,no_such_status');

        self::assertTrue($definition->isInvalid());
        self::assertTrue($definition->isEmpty());
        self::assertFalse($definition->isCancellation(OperationStatus::Cancelled));
    }
}
