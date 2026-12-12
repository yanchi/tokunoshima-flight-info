<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * How far one could see at the worst time of the operating hours of a day.
 */
enum VisibilityBand: string
{
    case Good = 'good';
    case Poor = 'poor';
}
