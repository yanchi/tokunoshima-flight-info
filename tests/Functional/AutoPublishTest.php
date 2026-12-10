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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * TIMETABLE_AUTO_PUBLISH=1: the stored timetable without a comparison. TEST
 * ONLY data.
 */
final class AutoPublishTest extends WebTestCase
{
    use ResetsDatabaseSchema;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        Clock::set(new MockClock('2026-11-15T23:30:00+00:00'));
        $_SERVER['TIMETABLE_AUTO_PUBLISH'] = $_ENV['TIMETABLE_AUTO_PUBLISH'] = '1';
        $this->client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
    }

    protected function tearDown(): void
    {
        $_SERVER['TIMETABLE_AUTO_PUBLISH'] = $_ENV['TIMETABLE_AUTO_PUBLISH'] = '';
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testShowsTheStoredTimetableWithoutAnyVersion(): void
    {
        $this->storeMondays();

        $crawler = $this->client->request('GET', '/');
        self::assertSame('ZZ1001', $crawler->filter('table.flights tbody th')->text());

        $crawler = $this->client->request('GET', '/?direction=arrival');
        self::assertSame('ZZ1002', $crawler->filter('table.flights tbody th')->text());

        // Only Monday has flights, so the run ends today: within 14 days.
        self::assertSame(['expiring', 'expiring'], $this->healthStatuses());

        // The next Monday is past the gap: not shown as a day without flights.
        $crawler = $this->client->request('GET', '/flights?date=2026-11-23');
        self::assertStringContainsString('本サイトには表示できる便の情報がありません。', $crawler->filter('.board-empty')->text());
        self::assertSelectorNotExists('table.flights');
    }

    public function testADirectionWithdrawnByHandIsNotShown(): void
    {
        $this->storeMondays();
        /** @var TimetableGateRepositoryInterface $gate */
        $gate = static::getContainer()->get('test.timetable_gate_repository');
        $version = $gate->addVersion(FictionalTimetable::settings('2026-11-16', '2026-11-30'), new \DateTimeImmutable('2026-11-15T20:00:00+00:00'));
        $gate->withdraw($version->id, Direction::Departure, WithdrawalCause::Manual, new \DateTimeImmutable('2026-11-15T21:00:00+00:00'));

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('table.flights');
        self::assertSame(['suspended', 'expiring'], $this->healthStatuses());
    }

    public function testSaysThatTheTimetableIsNotCompared(): void
    {
        foreach (['/about', '/sources'] as $path) {
            $this->client->request('GET', $path);

            $html = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('公共交通オープンデータセンターのデータを自動で表示', $html, $path);
            self::assertStringNotContainsString('照合できた期間', $html, $path);
        }
    }

    private function storeMondays(): void
    {
        /** @var TimetableRepositoryInterface $timetables */
        $timetables = static::getContainer()->get('test.timetable_repository');
        foreach (Direction::cases() as $direction) {
            $entry = Direction::Departure === $direction
                ? FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')
                : FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '10:00');
            $timetables->save(FictionalTimetable::fetch($direction, '2026-11-15T20:00:00+00:00', [$entry]), static function (): void {
            });
        }
    }

    /**
     * Departure, then arrival.
     *
     * @return list<string>
     */
    private function healthStatuses(): array
    {
        $this->client->request('GET', '/health');
        preg_match_all('/"(?:departure|arrival)":\{"status":"([a-z_]+)"/', (string) $this->client->getResponse()->getContent(), $matches);

        return $matches[1];
    }
}
