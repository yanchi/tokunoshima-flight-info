<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\UseCase;

use App\Application\Port\OperationStoreInterface;
use App\Application\Port\TimetableDataPurgerInterface;
use App\Application\Port\TimetableLockUnavailable;
use App\Application\Purge\TimetablePurgeResult;
use App\Application\UseCase\PurgeTimetableData;
use App\Tests\Support\PassThroughOperationLock;
use App\Tests\Support\StubTimetableLock;
use PHPUnit\Framework\TestCase;

final class PurgeTimetableDataTest extends TestCase
{
    public function testPurgesBothWhileHoldingBothLocks(): void
    {
        $lock = new StubTimetableLock();
        $operationLock = new PassThroughOperationLock();
        $purger = new class($lock) implements TimetableDataPurgerInterface {
            public bool $heldWhilePurging = false;

            public function __construct(private readonly StubTimetableLock $lock)
            {
            }

            public function purgeAll(): TimetablePurgeResult
            {
                $this->heldWhilePurging = $this->lock->held;

                return new TimetablePurgeResult(['t' => 1], true);
            }
        };
        $store = $this->createMock(OperationStoreInterface::class);
        $store->expects(self::once())->method('purgeAll')->willReturnCallback(static function () use ($lock, $operationLock): array {
            self::assertTrue($lock->held);
            self::assertTrue($operationLock->held);

            return ['o' => 2];
        });

        $report = new PurgeTimetableData($purger, $lock, $store, $operationLock)->execute();

        self::assertTrue($purger->heldWhilePurging);
        self::assertSame(['t' => 1], $report->timetable?->deletedRows);
        self::assertSame(['o' => 2], $report->operationRows);
        self::assertTrue($report->isComplete());
    }

    public function testAFailedTimetablePurgeStillDeletesTheOperationStatus(): void
    {
        $store = $this->createMock(OperationStoreInterface::class);
        $store->expects(self::once())->method('purgeAll')->willReturn(['o' => 2]);
        $failure = new \RuntimeException('TEST ONLY');

        $report = new PurgeTimetableData(self::failingPurger($failure), new StubTimetableLock(), $store, new PassThroughOperationLock())->execute();

        self::assertSame($failure, $report->timetableFailure);
        self::assertNull($report->timetable);
        self::assertSame(['o' => 2], $report->operationRows);
        self::assertFalse($report->isComplete());
    }

    public function testAFailedOperationPurgeIsNotReportedAsSuccess(): void
    {
        $failure = new \RuntimeException('TEST ONLY');
        $store = $this->createStub(OperationStoreInterface::class);
        $store->method('purgeAll')->willThrowException($failure);
        $purger = $this->createStub(TimetableDataPurgerInterface::class);
        $purger->method('purgeAll')->willReturn(new TimetablePurgeResult(['t' => 1], true));

        $report = new PurgeTimetableData($purger, new StubTimetableLock(), $store, new PassThroughOperationLock())->execute();

        self::assertSame($failure, $report->operationFailure);
        self::assertSame(['t' => 1], $report->timetable?->deletedRows);
        self::assertFalse($report->isComplete());
    }

    public function testNothingIsPurgedWhenTheTimetableLockIsHeld(): void
    {
        $purger = $this->createMock(TimetableDataPurgerInterface::class);
        $purger->expects(self::never())->method('purgeAll');
        $store = $this->createMock(OperationStoreInterface::class);
        $store->expects(self::never())->method('purgeAll');

        $this->expectException(TimetableLockUnavailable::class);
        new PurgeTimetableData($purger, new StubTimetableLock(1), $store, new PassThroughOperationLock())->execute();
    }

    private static function failingPurger(\Throwable $failure): TimetableDataPurgerInterface
    {
        return new class($failure) implements TimetableDataPurgerInterface {
            public function __construct(private readonly \Throwable $failure)
            {
            }

            public function purgeAll(): TimetablePurgeResult
            {
                throw $this->failure;
            }
        };
    }
}
