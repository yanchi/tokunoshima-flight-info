<?php

declare(strict_types=1);

namespace App\Infrastructure\Provider\Odpt;

use App\Application\DTO\FlightOperation;
use App\Application\DTO\OperationSnapshot;
use App\Application\Port\OperationFetchFailed;
use App\Domain\Flight\AirportCode;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\ServiceDate;

/**
 * Maps a decoded departure or arrival response. One invalid record fails the
 * whole direction: a dropped flight would look like a flight without
 * information. Optional properties are omitted by ODPT, not sent as null
 * (docs/data-source-verification.md §6).
 *
 * Failure messages name the record position and the property, never a value.
 */
final readonly class OdptOperationMapper
{
    private const AIRPORT_PREFIX = 'odpt.Airport:';
    private const STATUS_PREFIX = 'odpt.FlightStatus:';
    // Explicit, so that renaming a case cannot change the mapping. Unknown,
    // Yesterday and any new value are left out and become Unrecognised.
    private const STATUSES = [
        'Cancelled' => OperationStatus::Cancelled,
        'Delayed' => OperationStatus::Delayed,
        'WeatherCheck' => OperationStatus::WeatherCheck,
        'NewTime' => OperationStatus::NewTime,
        'Indefinite' => OperationStatus::Indefinite,
        'PostponedTomorrow' => OperationStatus::PostponedTomorrow,
        'Diverted' => OperationStatus::Diverted,
        'DestinationChanged' => OperationStatus::DestinationChanged,
        'BadWeather' => OperationStatus::BadWeather,
        'Adjusting' => OperationStatus::Adjusting,
        'LateArrival' => OperationStatus::LateArrival,
        'Maintenance' => OperationStatus::Maintenance,
        'ExtraFlight' => OperationStatus::ExtraFlight,
        'OnTime' => OperationStatus::OnTime,
        'EstimatedDeparture' => OperationStatus::EstimatedDeparture,
        'EstimatedArrival' => OperationStatus::EstimatedArrival,
        'CheckIn' => OperationStatus::CheckIn,
        'StopCheckIn' => OperationStatus::StopCheckIn,
        'CheckInClose' => OperationStatus::CheckInClose,
        'NowBoarding' => OperationStatus::NowBoarding,
        'FinalCall' => OperationStatus::FinalCall,
        'BoardingComplete' => OperationStatus::BoardingComplete,
        'LeftGate' => OperationStatus::LeftGate,
        'Takeoff' => OperationStatus::Takeoff,
        'InAir' => OperationStatus::InAir,
        'Departed' => OperationStatus::Departed,
        'Landed' => OperationStatus::Landed,
        'Arrived' => OperationStatus::Arrived,
        'BaggageAvailable' => OperationStatus::BaggageAvailable,
        'Other' => OperationStatus::Other,
    ];
    private const DATE_TIME_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+09:00\z/';
    private const TIME_PATTERN = '/\A(?:[01]\d|2[0-3]):[0-5]\d\z/';

    public function __construct(private OperationFreshnessPolicy $freshnessPolicy)
    {
    }

    /**
     * @param \DateTimeImmutable $requestStartedAt gives the service date and the fetch time
     * @param \DateTimeImmutable $receivedAt       the "now" for the future check
     *
     * @throws OperationFetchFailed
     */
    public function map(Direction $direction, mixed $body, \DateTimeImmutable $requestStartedAt, \DateTimeImmutable $receivedAt): OperationSnapshot
    {
        if (!\is_array($body) || !array_is_list($body)) {
            throw $this->fail($direction, 'response is not a JSON array');
        }

        $serviceDate = ServiceDate::fromInstant($requestStartedAt);
        $operations = [];
        foreach ($body as $index => $record) {
            $at = \sprintf('record %d', $index);
            if (!\is_array($record)) {
                throw $this->fail($direction, $at.' is not an object');
            }
            $operation = $this->operation($direction, $record, $at);

            // Data of another day is never saved (FR-028).
            if (!ServiceDate::fromInstant($operation->generatedAt)->equals($serviceDate)) {
                throw $this->fail($direction, $at.' has a dc:date of another day');
            }
            if ($this->freshnessPolicy->isFutureDated($operation->generatedAt, $receivedAt)) {
                throw $this->fail($direction, $at.' has a dc:date in the future');
            }
            $operations[] = $operation;
        }

        return new OperationSnapshot(
            $serviceDate,
            $direction,
            $requestStartedAt->setTimezone(new \DateTimeZone('UTC')),
            $operations,
        );
    }

    /**
     * @param array<mixed> $record
     */
    private function operation(Direction $direction, array $record, string $at): FlightOperation
    {
        // Not listed among the observed properties, so only checked when sent.
        if (\array_key_exists('@type', $record) && OdptOperationClient::dataTypeFor($direction) !== $record['@type']) {
            throw $this->fail($direction, $at.' has an unexpected @type');
        }
        if (OdptTimetableClient::OPERATOR !== ($record['odpt:operator'] ?? null)) {
            throw $this->fail($direction, $at.' has an unexpected odpt:operator');
        }

        $departure = Direction::Departure === $direction;
        $originKey = $departure ? 'odpt:departureAirport' : 'odpt:originAirport';
        $destinationKey = $departure ? 'odpt:destinationAirport' : 'odpt:arrivalAirport';
        $origin = $this->airport($direction, $record, $originKey, $at);
        $destination = $this->airport($direction, $record, $destinationKey, $at);
        if ('TKN' !== ($departure ? $origin : $destination)?->value) {
            throw $this->fail($direction, \sprintf('%s has no Tokunoshima %s', $at, $departure ? $originKey : $destinationKey));
        }

        $suffix = $departure ? 'DepartureTime' : 'ArrivalTime';

        return new FlightOperation(
            $direction,
            $this->flightNumbers($direction, $record, $at),
            $origin,
            $destination,
            $this->status($direction, $record, $at),
            $this->time($direction, $record, 'odpt:scheduled'.$suffix, $at),
            $this->time($direction, $record, 'odpt:estimated'.$suffix, $at),
            $this->japaneseText($direction, $record, 'odpt:flightInformationSummary', $at),
            $this->japaneseText($direction, $record, 'odpt:flightInformationText', $at),
            $this->dateTime($direction, $record, 'dc:date', $at),
            // Optional in the specification, required here: without it the
            // data could not be taken off the pages on the source's terms.
            $this->dateTime($direction, $record, 'dct:valid', $at),
        );
    }

    /**
     * @param array<mixed> $record
     *
     * @return non-empty-list<FlightNumber>
     */
    private function flightNumbers(Direction $direction, array $record, string $at): array
    {
        $values = $record['odpt:flightNumber'] ?? null;
        if (!\is_array($values) || !array_is_list($values) || [] === $values) {
            throw $this->fail($direction, $at.' has no odpt:flightNumber list');
        }

        $numbers = [];
        foreach ($values as $value) {
            try {
                $numbers[] = FlightNumber::fromString(\is_string($value) ? $value : '');
            } catch (\InvalidArgumentException) {
                throw $this->fail($direction, $at.' has an invalid odpt:flightNumber');
            }
        }

        return $numbers;
    }

    /**
     * @param array<mixed> $record
     */
    private function airport(Direction $direction, array $record, string $key, string $at): ?AirportCode
    {
        $value = $record[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (\is_string($value) && str_starts_with($value, self::AIRPORT_PREFIX)) {
            try {
                return AirportCode::fromString(substr($value, \strlen(self::AIRPORT_PREFIX)));
            } catch (\InvalidArgumentException) {
                // Reported below, without the value.
            }
        }

        throw $this->fail($direction, \sprintf('%s has an invalid %s', $at, $key));
    }

    /**
     * @param array<mixed> $record
     */
    private function status(Direction $direction, array $record, string $at): ?OperationStatus
    {
        $value = $record['odpt:flightStatus'] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || '' === $value) {
            throw $this->fail($direction, $at.' has an invalid odpt:flightStatus');
        }
        if (!str_starts_with($value, self::STATUS_PREFIX)) {
            return OperationStatus::Unrecognised;
        }

        return self::STATUSES[substr($value, \strlen(self::STATUS_PREFIX))] ?? OperationStatus::Unrecognised;
    }

    /**
     * @param array<mixed> $record
     */
    private function time(Direction $direction, array $record, string $key, string $at): ?string
    {
        $value = $record[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || 1 !== preg_match(self::TIME_PATTERN, $value)) {
            throw $this->fail($direction, \sprintf('%s has an invalid %s', $at, $key));
        }

        return $value;
    }

    /**
     * Free text comes as {"ja": ..., "en": ...}. Only the Japanese original is
     * kept; without it there is no free text (FR-009).
     *
     * @param array<mixed> $record
     */
    private function japaneseText(Direction $direction, array $record, string $key, string $at): ?string
    {
        $value = $record[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_array($value) || (isset($value['ja']) && !\is_string($value['ja']))) {
            throw $this->fail($direction, \sprintf('%s has an invalid %s', $at, $key));
        }

        $japanese = $value['ja'] ?? null;

        return \is_string($japanese) && '' !== trim($japanese) ? $japanese : null;
    }

    /**
     * @param array<mixed> $record
     */
    private function dateTime(Direction $direction, array $record, string $key, string $at): \DateTimeImmutable
    {
        $value = $record[$key] ?? null;
        if (\is_string($value) && 1 === preg_match(self::DATE_TIME_PATTERN, $value)) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
            // getLastErrors() also reports overflowing dates such as 02-30.
            if (false !== $parsed && false === \DateTimeImmutable::getLastErrors()) {
                return $parsed;
            }
        }

        throw $this->fail($direction, \sprintf('%s has an invalid %s', $at, $key));
    }

    private function fail(Direction $direction, string $reason): OperationFetchFailed
    {
        return new OperationFetchFailed(\sprintf('ODPT operation (%s) mapping failed: %s.', $direction->value, $reason), true);
    }
}
