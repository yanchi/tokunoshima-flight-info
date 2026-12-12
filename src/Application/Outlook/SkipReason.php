<?php

declare(strict_types=1);

namespace App\Application\Outlook;

/**
 * Why a finished day of one direction was not counted. A fixed set of
 * values, so that the log can tell the operator the kind of the reason
 * without a flight in it (research.md R-10).
 */
enum SkipReason: string
{
    case NoDefinition = 'no_definition';
    case NotOver = 'not_over';
    case NoFlights = 'no_flights';
    case NoScheduledTime = 'no_scheduled_time';
    case FetchStoppedEarly = 'fetch_stopped_early';
}
