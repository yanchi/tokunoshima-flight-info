<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Domain\Flight\Direction;
use App\Domain\Outlook\OutlookStage;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The stage shown for one day and direction the day before
 * (specs/004-outlook-accuracy). Never a flight, a result or a weather value.
 * "scheme" and "scale" name the settings that made the stage. Rows are
 * written by DoctrineOutlookRepository with SQL; this class describes the
 * table to the schema tools.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_stage_note')]
class OutlookStageNote
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $serviceDate,
        #[ORM\Id]
        #[ORM\Column(length: 16, enumType: Direction::class)]
        private Direction $direction,
        #[ORM\Column(length: 8, enumType: OutlookStage::class)]
        private OutlookStage $stage,
        #[ORM\Column(length: 32)]
        private string $scheme,
        #[ORM\Column(length: 32)]
        private string $scale,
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

    public function stage(): OutlookStage
    {
        return $this->stage;
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function scale(): string
    {
        return $this->scale;
    }
}
