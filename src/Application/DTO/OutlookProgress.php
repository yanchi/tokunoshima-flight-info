<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\ServiceDate;

/**
 * The two dates kept besides the counts: no day-by-day record.
 */
final readonly class OutlookProgress
{
    public function __construct(
        public ?ServiceDate $lastCountedDate,
        public ?ServiceDate $startedOn,
    ) {
    }
}
