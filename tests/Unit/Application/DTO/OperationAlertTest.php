<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\DTO;

use App\Application\DTO\OperationAlert;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use PHPUnit\Framework\TestCase;

final class OperationAlertTest extends TestCase
{
    public function testNeedsAtLeastOneStatus(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new OperationAlert(ServiceDate::fromString('2026-11-20'), Direction::Departure, new \DateTimeImmutable('2026-11-20T00:00:00Z'), []);
    }
}
