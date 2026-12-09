<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Operation;

use App\Application\Operation\OperationAlertPolicy;
use App\Domain\Flight\OperationStatus;
use App\Tests\Support\FictionalOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY data.
 */
final class OperationAlertPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{OperationStatus}>
     */
    public static function alertingStatuses(): iterable
    {
        foreach ([
            OperationStatus::Cancelled,
            OperationStatus::PostponedTomorrow,
            OperationStatus::Indefinite,
            OperationStatus::Diverted,
            OperationStatus::DestinationChanged,
            OperationStatus::Unrecognised,
            OperationStatus::Other,
        ] as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('alertingStatuses')]
    public function testCountsEachAlertingStatus(OperationStatus $status): void
    {
        $snapshot = FictionalOperation::snapshot(operations: [FictionalOperation::flight(status: $status)]);

        self::assertSame([$status->value => 1], new OperationAlertPolicy()->count($snapshot));
    }

    /**
     * @return iterable<string, array{?OperationStatus}>
     */
    public static function quietStatuses(): iterable
    {
        yield 'no status' => [null];
        foreach ([
            OperationStatus::Delayed,
            OperationStatus::NewTime,
            OperationStatus::WeatherCheck,
            OperationStatus::BadWeather,
            OperationStatus::Adjusting,
            OperationStatus::LateArrival,
            OperationStatus::Maintenance,
            OperationStatus::OnTime,
            OperationStatus::Departed,
            OperationStatus::Arrived,
        ] as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('quietStatuses')]
    public function testOtherStatusesAreNotCounted(?OperationStatus $status): void
    {
        $snapshot = FictionalOperation::snapshot(operations: [FictionalOperation::flight(status: $status)]);

        self::assertSame([], new OperationAlertPolicy()->count($snapshot));
    }

    public function testCountsFlightsPerStatus(): void
    {
        $snapshot = FictionalOperation::snapshot(operations: [
            FictionalOperation::flight(flightNumber: 'ZZ1001', status: OperationStatus::Cancelled),
            FictionalOperation::flight(flightNumber: 'ZZ1002', status: OperationStatus::Cancelled),
            FictionalOperation::flight(flightNumber: 'ZZ1003', status: OperationStatus::Indefinite),
            FictionalOperation::flight(flightNumber: 'ZZ1004', status: OperationStatus::Departed),
        ]);

        self::assertSame(['cancelled' => 2, 'indefinite' => 1], new OperationAlertPolicy()->count($snapshot));
    }
}
