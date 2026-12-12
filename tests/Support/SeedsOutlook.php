<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\DayOutcome;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;

/**
 * TEST ONLY. Switches the cancellation outlook on or off for a web test and
 * stores fictional counts.
 */
trait SeedsOutlook
{
    use ResetsDatabaseSchema;

    private static function setOutlook(string $enabled, string $definition = 'cancelled'): void
    {
        // /outlook is shown only while operation status is on too.
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '' === $enabled ? '' : '1';
        $_SERVER['OUTLOOK_ENABLED'] = $_ENV['OUTLOOK_ENABLED'] = $enabled;
        $_SERVER['OUTLOOK_CANCELLED_STATUSES'] = $_ENV['OUTLOOK_CANCELLED_STATUSES'] = $definition;
    }

    /**
     * Departures only, in December 2026 (300 flights, 3 cancelled: enough), then January 2028: the arrival
     * direction of December has no row at all.
     */
    private static function seedOutlookDeparturesOnly(): void
    {
        /** @var OutlookRepositoryInterface $repository */
        $repository = static::getContainer()->get('test.outlook_repository');
        $repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 300, 3)]);
        $repository->addDay(ServiceDate::fromString('2028-01-01'), [new DayOutcome(Direction::Departure, 1, 0)]);
    }

    /**
     * December of two years: 250 departures with 8 cancelled (enough, "some"), and 10 arrivals (too few).
     * With $throughJanuary, the 1st of January 2028 is counted too, so that both Decembers are over.
     */
    private static function seedOutlook(bool $throughJanuary = true): void
    {
        /** @var OutlookRepositoryInterface $repository */
        $repository = static::getContainer()->get('test.outlook_repository');
        $repository->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 150, 3), new DayOutcome(Direction::Arrival, 10, 0)]);
        $repository->addDay(ServiceDate::fromString('2027-12-01'), [new DayOutcome(Direction::Departure, 100, 5)]);
        if ($throughJanuary) {
            $repository->addDay(ServiceDate::fromString('2028-01-01'), [new DayOutcome(Direction::Departure, 1, 0)]);
        }
    }
}
