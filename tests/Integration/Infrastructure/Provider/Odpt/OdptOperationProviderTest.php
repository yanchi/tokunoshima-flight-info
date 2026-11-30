<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Provider\Odpt;

use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Infrastructure\Provider\Odpt\OdptOperationClient;
use App\Infrastructure\Provider\Odpt\OdptOperationMapper;
use App\Infrastructure\Provider\Odpt\OdptOperationProvider;
use App\Tests\Support\FictionalOdptOperation;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * TEST ONLY data; the response comes from MockHttpClient.
 */
final class OdptOperationProviderTest extends TestCase
{
    public function testTheFetchIsDatedBeforeTheRequestAndCheckedAfterIt(): void
    {
        // 08:30 JST; the response takes five minutes, so the data (08:34)
        // is ahead of the start but not of the time it was received.
        $clock = new MockClock('2026-11-15T23:30:00+00:00');
        $http = new MockHttpClient(static function () use ($clock): MockResponse {
            $clock->sleep(300);

            return new MockResponse((string) json_encode([FictionalOdptOperation::departure(['dc:date' => '2026-11-16T08:34:00+09:00'])]));
        });
        $provider = new OdptOperationProvider(
            new OdptOperationClient($http, 'test-consumer-key', new NullLogger(), $clock, 0),
            new OdptOperationMapper(new OperationFreshnessPolicy('420', '60')),
            $clock,
        );

        $snapshot = $provider->fetch(Direction::Departure);

        self::assertEquals(new \DateTimeImmutable('2026-11-15T23:30:00+00:00'), $snapshot->fetchedAt);
        self::assertCount(1, $snapshot->operations);
    }
}
