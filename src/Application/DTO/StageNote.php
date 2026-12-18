<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;

/**
 * The stage shown for one day and direction the day before, with the
 * settings (fingerprints) that made it (specs/004-outlook-accuracy).
 */
final readonly class StageNote
{
    public function __construct(
        public ServiceDate $day,
        public Direction $direction,
        public OutlookStage $stage,
        public string $scheme,
        public string $scale,
    ) {
    }
}
