<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * How strong the wind of a day was, by its strongest gust. The bands are the
 * operator's (provisional) values, see WeatherCategoryScheme.
 */
enum WindBand: string
{
    case Calm = 'calm';
    case Windy = 'windy';
    case Strong = 'strong';
}
