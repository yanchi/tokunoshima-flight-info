<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One row: the last day counted and the first day counted. Two dates, so
 * that no day-by-day record exists (specs/002-cancellation-outlook
 * data-model.md).
 */
#[ORM\Entity]
#[ORM\Table(name: 'outlook_state')]
class OutlookState
{
    public function __construct(
        // SMALLINT, not INTEGER: a one-column INTEGER primary key is a rowid
        // alias in SQLite, which the schema check reads as an auto-increment.
        #[ORM\Id]
        #[ORM\Column(type: Types::SMALLINT)]
        private int $id = 1,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $lastCountedDate = null,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $startedOn = null,
    ) {
    }

    public function lastCountedDate(): ?\DateTimeImmutable
    {
        return $this->lastCountedDate;
    }

    public function startedOn(): ?\DateTimeImmutable
    {
        return $this->startedOn;
    }
}
