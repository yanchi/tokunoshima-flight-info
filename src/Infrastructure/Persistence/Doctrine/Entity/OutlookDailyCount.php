<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Domain\Flight\Direction;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Numbers of flights of one day and direction
 * (specs/005-daily-cancellation-record). Never a flight number, a time or a
 * status. Rows are written by DoctrineOutlookRepository with SQL; this class
 * describes the table to the schema tools.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_daily_count')]
class OutlookDailyCount
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $serviceDate,
        #[ORM\Id]
        #[ORM\Column(length: 16, enumType: Direction::class)]
        private Direction $direction,
        #[ORM\Column]
        private int $scheduledFlights,
        #[ORM\Column]
        private int $cancelledFlights,
    ) {
    }

    public function serviceDate(): \DateTimeImmutable
    {
        return $this->serviceDate;
    }

    public function direction(): Direction
    {
        return $this->direction;
    }

    public function scheduledFlights(): int
    {
        return $this->scheduledFlights;
    }

    public function cancelledFlights(): int
    {
        return $this->cancelledFlights;
    }
}
