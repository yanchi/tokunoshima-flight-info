<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * How often flights were cancelled in the past counts. Never a promise about
 * a day or a flight.
 */
enum OutlookStage: string
{
    case Few = 'few';
    case Some = 'some';
    case Many = 'many';
}
