<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Flight\Direction;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\SeedsOperationBoard;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

/**
 * /health/operation while operation status is switched on
 * (specs/001-flight-operation-status/contracts/operations.md). No timetable
 * is published here, so the timetable part stays healthy. TEST ONLY data.
 */
final class HealthOperationTest extends WebTestCase
{
    use SeedsOperationBoard;

    public function testUsableStatusInBothDirectionsIsOk(): void
    {
        $this->storeBoth();

        $body = $this->health(200);

        self::assertSame([
            'status' => 'ok',
            'departure' => ['status' => 'ok', 'fetchAgeSeconds' => 30],
            'arrival' => ['status' => 'ok', 'fetchAgeSeconds' => 30],
        ], $body);
    }

    public function testNothingStoredIsStale(): void
    {
        $body = $this->health(503);

        // The timetable part still tells the two faults apart (FR-026).
        self::assertSame([
            'status' => 'stale',
            'departure' => ['status' => 'stale', 'fetchAgeSeconds' => null],
            'arrival' => ['status' => 'stale', 'fetchAgeSeconds' => null],
        ], $body);
    }

    public function testOneDirectionWithoutStatusIsStale(): void
    {
        $this->storeOperations([FictionalOperation::flight()]);

        $body = $this->health(503);

        self::assertSame([
            'status' => 'stale',
            'departure' => ['status' => 'ok', 'fetchAgeSeconds' => 30],
            'arrival' => ['status' => 'stale', 'fetchAgeSeconds' => null],
        ], $body);
    }

    public function testExpiredStatusIsStaleWithItsAge(): void
    {
        $this->storeBoth();
        // One second after the earliest expiry (08:36:00 JST).
        Clock::set(new MockClock('2026-11-15T23:36:01+00:00'));

        $body = $this->health(503);

        self::assertSame(['status' => 'stale', 'fetchAgeSeconds' => 391], $body['departure']);
    }

    public function testTheExpiryInstantIsStillOk(): void
    {
        $this->storeBoth();
        Clock::set(new MockClock('2026-11-15T23:36:00+00:00'));

        self::assertSame('ok', $this->health(200)['status']);
    }

    public function testNoFlightDataIsInTheResponse(): void
    {
        $this->storeBoth();

        $this->health(200);

        $json = (string) $this->client->getResponse()->getContent();
        foreach (['ZZ1001', 'WeatherCheck', '09:00', '09:10', 'ZZZ', 'テスト用'] as $content) {
            self::assertStringNotContainsString($content, $json);
        }
    }

    public function testAnUnreadableStoreIsStale(): void
    {
        $path = \dirname(__DIR__, 2).'/var/operation/operation_test.db';
        @mkdir(\dirname($path), 0o770, true);
        file_put_contents($path, str_repeat('TEST ONLY: not a database. ', 100));

        $body = $this->health(503);

        self::assertSame(['status' => 'stale', 'fetchAgeSeconds' => null], $body['departure']);
    }

    public function testAStaleOperationDoesNotChangeTheTimetableHealth(): void
    {
        // Nothing is stored, so /health/operation is 503 here.
        $this->client->request('GET', '/health');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('{"status":"not_published","directions":{}}', $this->client->getResponse()->getContent());
    }

    private function storeBoth(): void
    {
        $this->storeOperations([FictionalOperation::flight()]);
        $this->storeOperations([FictionalOperation::flight(Direction::Arrival, 'ZZ1002')], Direction::Arrival);
    }

    /**
     * @return array{status: string, departure: array{status: string, fetchAgeSeconds: ?int}, arrival: array{status: string, fetchAgeSeconds: ?int}}
     */
    private function health(int $code): array
    {
        $this->client->request('GET', '/health/operation');
        self::assertResponseStatusCodeSame($code);

        /** @var array{status: string, departure: array{status: string, fetchAgeSeconds: ?int}, arrival: array{status: string, fetchAgeSeconds: ?int}} $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }
}
