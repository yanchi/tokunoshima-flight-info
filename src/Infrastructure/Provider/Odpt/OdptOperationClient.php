<?php

declare(strict_types=1);

namespace App\Infrastructure\Provider\Odpt;

use App\Application\Port\OperationFetchFailed;
use App\Domain\Flight\Direction;
use App\Infrastructure\Http\BoundedRetryStrategy;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the ODPT FlightInformationDeparture / Arrival endpoints for
 * Tokunoshima (docs/data-source-verification.md §3).
 *
 * As in OdptTimetableClient, the consumer key travels in the query string:
 * the injected client must not log URLs, and error messages are never copied
 * from HttpClient exceptions.
 */
final readonly class OdptOperationClient
{
    private const ENDPOINT_BASE = 'https://api.odpt.org/api/v4/';

    private const MAX_RETRIES = 2;
    private const IDLE_TIMEOUT_SECONDS = 10.0;
    // All attempts and waits together. The sync runs every two minutes, so
    // this is much shorter than the timetable's.
    public const MAX_DURATION_SECONDS = 60.0;

    private HttpClientInterface $httpClient;

    public function __construct(
        HttpClientInterface $httpClient,
        private string $consumerKey,
        private LoggerInterface $logger,
        ClockInterface $clock,
        int $retryDelayMs = 1000,
    ) {
        $this->httpClient = new RetryableHttpClient(
            $httpClient,
            new BoundedRetryStrategy($clock, $retryDelayMs),
            self::MAX_RETRIES,
        );
    }

    public static function dataTypeFor(Direction $direction): string
    {
        return match ($direction) {
            Direction::Departure => 'odpt:FlightInformationDeparture',
            Direction::Arrival => 'odpt:FlightInformationArrival',
        };
    }

    /**
     * @return mixed decoded JSON body, not validated
     *
     * @throws OperationFetchFailed
     */
    public function fetch(Direction $direction): mixed
    {
        if ('' === $this->consumerKey) {
            throw new OperationFetchFailed('ODPT consumer key is not configured.');
        }

        // A misspelt parameter name is answered with 200 and an empty array
        // (§3), so the names are pinned by OdptOperationClientTest.
        $airportParameter = Direction::Departure === $direction ? 'odpt:departureAirport' : 'odpt:arrivalAirport';

        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT_BASE.self::dataTypeFor($direction), [
                'query' => [
                    OdptTimetableClient::PARAM_OPERATOR => OdptTimetableClient::OPERATOR,
                    $airportParameter => OdptTimetableClient::AIRPORT,
                    OdptTimetableClient::PARAM_CONSUMER_KEY => $this->consumerKey,
                ],
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::IDLE_TIMEOUT_SECONDS,
                'max_duration' => self::MAX_DURATION_SECONDS,
            ]);
            $content = $response->getContent();
            $this->logRateLimit($direction, $response->getHeaders());
        } catch (HttpExceptionInterface $e) {
            throw new OperationFetchFailed(\sprintf('ODPT operation request (%s) returned HTTP %d.', $direction->value, $e->getResponse()->getStatusCode()));
        } catch (ExceptionInterface) {
            throw new OperationFetchFailed(\sprintf('ODPT operation request (%s) failed or timed out without a usable response.', $direction->value));
        }

        // Decoded as arrays, "{}" would look like an empty list of records.
        if (!str_starts_with(ltrim($content), '[')) {
            throw new OperationFetchFailed(\sprintf('ODPT operation response (%s) is not a JSON array.', $direction->value), true);
        }

        try {
            return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OperationFetchFailed(\sprintf('ODPT operation response (%s) is not valid JSON.', $direction->value), true);
        }
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function logRateLimit(Direction $direction, array $headers): void
    {
        $remaining = [];
        foreach ($headers as $name => $values) {
            if (str_starts_with($name, 'x-ratelimit-remaining-')) {
                $remaining[substr($name, \strlen('x-ratelimit-remaining-'))] = $values[0] ?? '';
            }
        }

        $this->logger->info('ODPT operation status fetched.', ['direction' => $direction->value, 'rate_limit_remaining' => $remaining]);
    }
}
