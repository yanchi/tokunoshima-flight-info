<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\FlightOperation;
use App\Application\DTO\TimetableEntry;
use App\Application\Port\OperationStoreInterface;
use App\Application\Port\TimetableGateRepositoryInterface;
use App\Application\Port\TimetableRepositoryInterface;
use App\Domain\Flight\Direction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * TEST ONLY. A web test with operation status enabled, on Monday
 * 2026-11-16 08:30 JST, with fictional data.
 */
trait SeedsOperationBoard
{
    use ResetsDatabaseSchema;
    use ResetsOperationStore;

    private KernelBrowser $client;
    private string $defaultTimezone;

    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
        Clock::set(new MockClock('2026-11-15T23:30:00+00:00'));
        self::deleteOperationDatabase();
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '1';
        $this->client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
    }

    protected function tearDown(): void
    {
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '';
        Clock::set(new NativeClock());
        date_default_timezone_set($this->defaultTimezone);
        parent::tearDown();
        self::deleteOperationDatabase();
    }

    /**
     * @param list<TimetableEntry> $entries
     */
    private function publishTimetable(array $entries, Direction $direction = Direction::Departure): void
    {
        /** @var TimetableRepositoryInterface $timetables */
        $timetables = static::getContainer()->get('test.timetable_repository');
        $timetables->save(FictionalTimetable::fetch($direction, '2026-11-15T20:00:00+00:00', $entries), static function (): void {
        });
        /** @var TimetableGateRepositoryInterface $gate */
        $gate = static::getContainer()->get('test.timetable_gate_repository');
        $gate->addVersion(FictionalTimetable::settings('2026-11-16', '2026-11-30'), new \DateTimeImmutable('2026-11-15T20:00:00+00:00'));
    }

    /**
     * @param list<FlightOperation> $operations
     */
    private function storeOperations(array $operations, Direction $direction = Direction::Departure, string $fetchedAt = '2026-11-15T23:29:30+00:00'): void
    {
        /** @var OperationStoreInterface $store */
        $store = static::getContainer()->get('test.operation_store');
        $store->replace(FictionalOperation::snapshot($direction, $fetchedAt, $operations), new \DateTimeImmutable('2026-11-15T23:30:00+00:00'));
    }

    /**
     * @return list<list<string>>
     */
    private function rows(Crawler $crawler, string $table): array
    {
        return $crawler->filter($table.' tbody tr')->each(
            static fn (Crawler $row): array => $row->filter('th, td')->each(static fn (Crawler $c): string => $c->text()),
        );
    }

    private function assertNamesNoAirline(): void
    {
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['日本航空', 'JAL', '日本エアコミューター', 'JAC'] as $name) {
            self::assertStringNotContainsString($name, $html);
        }
    }
}
