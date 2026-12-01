<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Gate\WithdrawalCause;
use App\Application\Port\TimetableGateRepositoryInterface;
use App\Application\Port\TimetableRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\Weekday;
use App\Tests\Support\FictionalTimetable;
use App\Tests\Support\ResetsDatabaseSchema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * TEST ONLY data: fictional flights (FictionalTimetable). The thresholds are
 * those of .env.test (warn after 3 days, suspend after 7).
 */
final class HealthTest extends WebTestCase
{
    use ResetsDatabaseSchema;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        // 2026-11-16 08:30 JST.
        Clock::set(new MockClock('2026-11-15T23:30:00+00:00'));
        $this->client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testNothingPublishedIsHealthy(): void
    {
        $this->assertHealth(200, ['status' => 'not_published', 'directions' => []]);
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
    }

    public function testBothDirectionsFreshAreOk(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $this->publish('2026-12-31');

        $this->assertHealth(200, ['status' => 'ok', 'directions' => [
            'departure' => ['status' => 'ok', 'fetchAgeSeconds' => 1800],
            'arrival' => ['status' => 'ok', 'fetchAgeSeconds' => 1800],
        ]]);
    }

    /**
     * @return iterable<string, array{string, string}> arrival fetch time, expected status
     */
    public static function arrivalFetches(): iterable
    {
        yield 'past the warning threshold' => ['2026-11-12T23:29:59Z', 'stale'];
        yield 'past the stop threshold' => ['2026-11-08T23:29:59Z', 'suspended'];
    }

    #[DataProvider('arrivalFetches')]
    public function testAnOldFetchOfOneDirectionIsReported(string $fetchedAt, string $status): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', $fetchedAt);
        $this->publish('2026-12-31');

        $body = $this->get(503);

        self::assertSame($status, $body['status']);
        self::assertSame('ok', $body['directions']['departure']['status']);
        self::assertSame($status, $body['directions']['arrival']['status']);
    }

    public function testAFetchTimeInTheFutureIsSuspendedWithoutAnAge(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $this->publish('2026-12-31');
        Clock::set(new MockClock('2026-11-15T22:00:00+00:00'));

        $body = $this->get(503);

        self::assertSame(['status' => 'suspended', 'fetchAgeSeconds' => null], $body['directions']['departure']);
    }

    public function testAWithdrawnDirectionIsSuspended(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $version = $this->publish('2026-12-31');
        $this->gate()->withdraw($version, Direction::Departure, WithdrawalCause::Manual, new \DateTimeImmutable('2026-11-15T23:10:00Z'));

        $body = $this->get(503);

        self::assertSame('suspended', $body['status']);
        self::assertSame('suspended', $body['directions']['departure']['status']);
        self::assertSame('ok', $body['directions']['arrival']['status']);
    }

    public function testAPublishedDirectionNeverFetchedIsSuspended(): void
    {
        $this->publish('2026-12-31');

        $body = $this->get(503);

        self::assertSame(['status' => 'suspended', 'fetchAgeSeconds' => null], $body['directions']['arrival']);
    }

    /**
     * Today is 2026-11-16 in JST.
     *
     * @return iterable<string, array{string, int, string}> last compared day, status code, status
     */
    public static function periodEnds(): iterable
    {
        yield '15 days left' => ['2026-12-01', 200, 'ok'];
        yield '14 days left' => ['2026-11-30', 200, 'expiring'];
        yield 'last day' => ['2026-11-16', 200, 'expiring'];
        yield 'ended' => ['2026-11-15', 503, 'suspended'];
    }

    #[DataProvider('periodEnds')]
    public function testTheEndOfTheComparedPeriodIsAnnounced(string $to, int $code, string $status): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $this->publish($to);

        self::assertSame($status, $this->get($code)['status']);
    }

    public function testAFetchExactlyAtTheWarningThresholdIsStillOk(): void
    {
        $this->storeBoth('2026-11-12T23:30:00Z', '2026-11-12T23:30:00Z');
        $this->publish('2026-12-31');

        self::assertSame('ok', $this->get(200)['status']);
    }

    public function testStaleOutranksExpiring(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-12T23:29:59Z');
        $this->publish('2026-11-20');

        $body = $this->get(503);

        self::assertSame('stale', $body['status']);
        self::assertSame('expiring', $body['directions']['departure']['status']);
    }

    public function testBothDirectionsWithdrawnAreSuspended(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $version = $this->publish('2026-12-31');
        foreach (Direction::cases() as $direction) {
            $this->gate()->withdraw($version, $direction, WithdrawalCause::Manual, new \DateTimeImmutable('2026-11-15T23:10:00Z'));
        }

        self::assertSame('suspended', $this->get(503)['status']);
    }

    public function testAStoredTimetableWithoutGateSettingsIsNotPublished(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');

        self::assertSame('not_published', $this->get(200)['status']);
    }

    public function testAPeriodThatStartsLaterIsOk(): void
    {
        $this->storeBoth('2026-11-15T23:00:00Z', '2026-11-15T23:00:00Z');
        $this->gate()->addVersion(FictionalTimetable::settings('2026-12-01', '2026-12-31'), new \DateTimeImmutable('2026-11-15T23:05:00Z'));

        self::assertSame('ok', $this->get(200)['status']);
    }

    public function testTheDayChangesAtMidnightInJapan(): void
    {
        $this->storeBoth('2026-11-15T14:00:00Z', '2026-11-15T14:00:00Z');
        $this->publish('2026-11-15');

        // 23:59:59 JST on the last compared day, then 00:00 of the next one.
        Clock::set(new MockClock('2026-11-15T14:59:59+00:00'));
        self::assertSame('expiring', $this->get(200)['status']);
        Clock::set(new MockClock('2026-11-15T15:00:00+00:00'));
        self::assertSame('suspended', $this->get(503)['status']);
    }

    public function testAnUnreadableDatabaseIsAnError(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($entityManager)->dropSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $this->assertHealth(503, ['status' => 'error', 'directions' => []]);
    }

    public function testSwitchedOffOperationStatusIsOk(): void
    {
        $this->client->request('GET', '/health/operation');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSame('{"status":"disabled"}', $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertHealth(int $code, array $expected): void
    {
        self::assertSame($expected, $this->get($code));
    }

    /**
     * @return array{status: string, directions: array<string, array{status: string, fetchAgeSeconds: int|null}>}
     */
    private function get(int $code): array
    {
        $this->client->request('GET', '/health');

        self::assertResponseStatusCodeSame($code);

        /** @var array{status: string, directions: array<string, array{status: string, fetchAgeSeconds: int|null}>} $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }

    private function storeBoth(string $departureFetchedAt, string $arrivalFetchedAt): void
    {
        /** @var TimetableRepositoryInterface $repository */
        $repository = static::getContainer()->get('test.timetable_repository');
        $repository->save(FictionalTimetable::fetch(Direction::Departure, $departureFetchedAt, [FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]));
        $repository->save(FictionalTimetable::fetch(Direction::Arrival, $arrivalFetchedAt, [FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '10:30')]));
    }

    private function publish(string $to): int
    {
        return $this->gate()->addVersion(FictionalTimetable::settings('2026-11-09', $to), new \DateTimeImmutable('2026-11-15T23:05:00Z'))->id;
    }

    private function gate(): TimetableGateRepositoryInterface
    {
        /** @var TimetableGateRepositoryInterface $gate */
        $gate = static::getContainer()->get('test.timetable_gate_repository');

        return $gate;
    }
}
