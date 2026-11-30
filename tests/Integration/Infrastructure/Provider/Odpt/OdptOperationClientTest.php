<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Provider\Odpt;

use App\Application\Port\OperationFetchFailed;
use App\Domain\Flight\Direction;
use App\Infrastructure\Provider\Odpt\OdptOperationClient;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Never reaches the real API: every response comes from MockHttpClient.
 * The consumer key below is a test placeholder.
 */
final class OdptOperationClientTest extends TestCase
{
    private const TEST_KEY = 'test-consumer-key';

    /**
     * @return iterable<string, array{Direction, string}>
     */
    public static function directions(): iterable
    {
        yield 'departure' => [Direction::Departure, 'odpt:FlightInformationDeparture?odpt:operator=odpt.Operator:JAL&odpt:departureAirport=odpt.Airport:TKN'];
        yield 'arrival' => [Direction::Arrival, 'odpt:FlightInformationArrival?odpt:operator=odpt.Operator:JAL&odpt:arrivalAirport=odpt.Airport:TKN'];
    }

    #[DataProvider('directions')]
    public function testRequestsTheInformationForTheDirection(Direction $direction, string $path): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['max_duration']];

            return new MockResponse('[]');
        });

        self::assertSame([], self::client($http)->fetch($direction));
        self::assertSame([['GET', 'https://api.odpt.org/api/v4/'.$path.'&acl:consumerKey='.self::TEST_KEY, 60.0]], $requests);
    }

    public function testDoesNotCallTheApiWithoutAKey(): void
    {
        $http = new MockHttpClient([]);
        $client = new OdptOperationClient($http, '', new NullLogger(), new MockClock(), 0);

        self::failureOf($client);
        self::assertSame(0, $http->getRequestsCount());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function retriedStatuses(): iterable
    {
        yield 'rate limit' => [429];
        yield 'server error' => [503];
    }

    #[DataProvider('retriedStatuses')]
    public function testRetriesTwice(int $status): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => $status]));

        $failure = self::failureOf(self::client($http));

        self::assertSame(3, $http->getRequestsCount());
        self::assertFalse($failure->invalidResponse);
        self::assertStringContainsString('returned HTTP '.$status, $failure->getMessage());
    }

    public function testClientErrorsAreNotRetried(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('Invalid acl:consumerKey.', ['http_code' => 403]));

        self::failureOf(self::client($http));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testTransportErrorsNeverExposeTheUrlOrTheKey(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): never {
            throw new TransportException('Could not reach '.$url);
        });

        $failure = self::failureOf(self::client($http));

        self::assertStringNotContainsString(self::TEST_KEY, $failure->getMessage());
        self::assertStringNotContainsString('https://', $failure->getMessage());
        self::assertNull($failure->getPrevious());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidResponses(): iterable
    {
        yield 'not JSON' => ['<html>'];
        yield 'an object, not an empty list' => ['{}'];
        yield 'truncated list' => ['[{'];
    }

    #[DataProvider('invalidResponses')]
    public function testABodyThatIsNotAJsonArrayIsAnInvalidResponse(string $body): void
    {
        $failure = self::failureOf(self::client(new MockHttpClient([new MockResponse($body)])));

        self::assertTrue($failure->invalidResponse);
    }

    public function testLogsTheRemainingRequestsOnly(): void
    {
        $logger = new RecordingLogger();
        $http = new MockHttpClient([new MockResponse('[]', ['response_headers' => ['x-ratelimit-remaining-day: 100']])]);

        new OdptOperationClient($http, self::TEST_KEY, $logger, new MockClock(), 0)->fetch(Direction::Departure);

        self::assertSame([['level' => 'info', 'message' => 'ODPT operation status fetched.', 'context' => ['direction' => 'departure', 'rate_limit_remaining' => ['day' => '100']]]], $logger->records);
    }

    private static function client(MockHttpClient $http): OdptOperationClient
    {
        return new OdptOperationClient($http, self::TEST_KEY, new NullLogger(), new MockClock(), 0);
    }

    private static function failureOf(OdptOperationClient $client): OperationFetchFailed
    {
        try {
            $client->fetch(Direction::Departure);
        } catch (OperationFetchFailed $e) {
            return $e;
        }

        self::fail('Expected OperationFetchFailed.');
    }
}
