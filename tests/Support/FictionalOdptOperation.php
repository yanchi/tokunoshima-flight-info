<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * TEST ONLY. Fictional odpt:FlightInformationDeparture / Arrival records in
 * the shape described in docs/data-source-verification.md §3 and §6. Flight
 * numbers, times and free text are invented; the ZZ designator and ZZZ
 * airport are placeholders. Real responses are never copied into tests.
 */
final class FictionalOdptOperation
{
    public const GENERATED_AT = '2026-11-16T08:29:00+09:00';
    public const VALID_UNTIL = '2026-11-16T08:36:00+09:00';

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function departure(array $overrides = []): array
    {
        return $overrides + [
            '@type' => 'odpt:FlightInformationDeparture',
            'dc:date' => self::GENERATED_AT,
            'dct:valid' => self::VALID_UNTIL,
            'odpt:operator' => 'odpt.Operator:JAL',
            'odpt:airline' => 'odpt.Operator:JAL',
            'odpt:flightNumber' => ['ZZ1001'],
            'odpt:flightStatus' => 'odpt.FlightStatus:EstimatedDeparture',
            'odpt:departureAirport' => 'odpt.Airport:TKN',
            'odpt:destinationAirport' => 'odpt.Airport:ZZZ',
            'odpt:scheduledDepartureTime' => '09:00',
            'odpt:estimatedDepartureTime' => '09:10',
            'odpt:actualDepartureTime' => '09:11',
            'odpt:flightInformationSummary' => ['ja' => 'テスト用の概要', 'en' => 'Test summary'],
            'odpt:flightInformationText' => ['ja' => 'テスト用の自由記述', 'en' => 'Test text'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function arrival(array $overrides = []): array
    {
        return $overrides + [
            '@type' => 'odpt:FlightInformationArrival',
            'dc:date' => self::GENERATED_AT,
            'dct:valid' => self::VALID_UNTIL,
            'odpt:operator' => 'odpt.Operator:JAL',
            'odpt:flightNumber' => ['ZZ1002'],
            'odpt:flightStatus' => 'odpt.FlightStatus:EstimatedArrival',
            'odpt:originAirport' => 'odpt.Airport:ZZZ',
            'odpt:arrivalAirport' => 'odpt.Airport:TKN',
            'odpt:scheduledArrivalTime' => '11:10',
            'odpt:estimatedArrivalTime' => '11:15',
        ];
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    public static function without(array $record, string ...$keys): array
    {
        return array_diff_key($record, array_flip($keys));
    }
}
