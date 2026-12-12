<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Domain\Flight\Direction;
use Doctrine\ORM\Mapping as ORM;

/**
 * Counts of one month and direction (specs/002-cancellation-outlook
 * data-model.md). Never a flight number, a status or a result of one day.
 * Rows are written by DoctrineOutlookRepository with SQL; this class
 * describes the table to the schema tools.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_monthly_count')]
class OutlookMonthlyCount
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'year_month', length: 7)]
        private string $yearMonth,
        #[ORM\Id]
        #[ORM\Column(length: 16, enumType: Direction::class)]
        private Direction $direction,
        #[ORM\Column]
        private int $scheduledFlights,
        #[ORM\Column]
        private int $cancelledFlights,
        #[ORM\Column]
        private int $countedDays,
    ) {
    }

    public function yearMonth(): string
    {
        return $this->yearMonth;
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

    public function countedDays(): int
    {
        return $this->countedDays;
    }
}
