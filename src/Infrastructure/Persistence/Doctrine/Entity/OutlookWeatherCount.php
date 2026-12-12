<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Domain\Flight\Direction;
use Doctrine\ORM\Mapping as ORM;

/**
 * Counts of one weather category and direction in one month
 * (specs/003-weather-outlook). A category such as "windy_poor", never a
 * measured value, and no day. "scheme" names the thresholds that made the
 * category, so that a change of them starts new rows.
 * Rows are written by DoctrineOutlookRepository with SQL; this class
 * describes the table to the schema tools.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_weather_count')]
class OutlookWeatherCount
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $scheme,
        #[ORM\Id]
        #[ORM\Column(name: 'year_month', length: 7)]
        private string $yearMonth,
        #[ORM\Id]
        #[ORM\Column(length: 16)]
        private string $category,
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

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function yearMonth(): string
    {
        return $this->yearMonth;
    }

    public function category(): string
    {
        return $this->category;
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
