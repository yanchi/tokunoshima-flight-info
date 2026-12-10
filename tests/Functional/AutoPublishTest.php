<?php

declare(strict_types=1);

namespace App\Tests\Functional;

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
        /** @var TimetableRepositoryInterface $timetables */
        $timetables = static::getContainer()->get('test.timetable_repository');
        foreach (Direction::cases() as $direction) {
            $entry = Direction::Departure === $direction
                ? FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')
                : FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '10:00');
            $timetables->save(FictionalTimetable::fetch($direction, '2026-11-15T20:00:00+00:00', [$entry]), static function (): void {
            });
        }

        $crawler = $this->client->request('GET', '/');

        self::assertSame('ZZ1001', $crawler->filter('table.flights tbody th')->text());

        $this->client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('not_published', (string) $this->client->getResponse()->getContent());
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
}
