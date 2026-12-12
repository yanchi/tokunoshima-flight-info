<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * Why the weather could not be used. These fixed words are all that is logged,
 * so nothing of the request or the answer can reach the log.
 */
enum WeatherFailure: string
{
    case NoAnswer = 'no_answer';
    case NotJapanTime = 'not_japan_time';
    case UnexpectedShape = 'unexpected_shape';
    case UnexpectedTime = 'unexpected_time';
    case UnexpectedDate = 'unexpected_date';
}
