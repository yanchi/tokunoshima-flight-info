<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * The weather source did not answer, or answered with something unusable.
 * It carries a kind only, never a part of the response.
 */
final class WeatherFetchFailed extends \RuntimeException
{
    public function __construct(public readonly WeatherFailure $reason)
    {
        parent::__construct('The weather could not be used ('.$reason->value.').');
    }
}
