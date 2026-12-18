<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Domain\Flight\Direction;
use App\Domain\Outlook\OutlookStage;
use Doctrine\ORM\Mapping as ORM;

/**
 * Counts of the flights of the days that had one stage shown the day before,
 * by month and direction (specs/004-outlook-accuracy). No date, no flight.
 * "scheme" and "scale" name the settings that made the stage, so that a
 * change of them starts new rows. Rows are written by
 * DoctrineOutlookRepository with SQL; this class describes the table to the
 * schema tools.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_accuracy_count')]
class OutlookAccuracyCount
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $scheme,
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $scale,
        #[ORM\Id]
        #[ORM\Column(name: 'year_month', length: 7)]
        private string $yearMonth,
        #[ORM\Id]
        #[ORM\Column(length: 16, enumType: Direction::class)]
        private Direction $direction,
        #[ORM\Id]
        #[ORM\Column(length: 8, enumType: OutlookStage::class)]
        private OutlookStage $stage,
        #[ORM\Column]
        private int $scheduledFlights,
        #[ORM\Column]
        private int $cancelledFlights,
        #[ORM\Column]
        private int $countedDays,
    ) {
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function scale(): string
    {
        return $this->scale;
    }

    public function yearMonth(): string
    {
        return $this->yearMonth;
    }

    public function direction(): Direction
    {
        return $this->direction;
    }

    public function stage(): OutlookStage
    {
        return $this->stage;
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
