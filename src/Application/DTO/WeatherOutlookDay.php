<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;

/**
 * One coming day on /outlook. A direction's stage is null when the counts of
 * its weather category are still too few to say anything. No weather value
 * and no category is held: they are not shown.
 */
final readonly class WeatherOutlookDay
{
    public function __construct(
        public ServiceDate $day,
        public ?OutlookStage $departure,
        public ?OutlookStage $arrival,
    ) {
    }
}
