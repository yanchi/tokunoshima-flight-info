<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Flight\Direction;
use App\Domain\Flight\Weekday;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\FictionalTimetable;
use App\Tests\Support\ResetsDatabaseSchema;
use App\Tests\Support\ResetsOperationStore;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * With the default settings, stored operation status changes no page
 * (FR-024). TEST ONLY data.
 */
final class OperationDisabledTest extends WebTestCase
{
    use ResetsDatabaseSchema;
    use ResetsOperationStore;

    private string $defaultTimezone;

    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
        // Monday 2026-11-16 08:30 JST.
        Clock::set(new MockClock('2026-11-15T23:30:00+00:00'));
        self::deleteOperationDatabase();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        date_default_timezone_set($this->defaultTimezone);
        parent::tearDown();
        self::deleteOperationDatabase();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'today' => ['/'];
        yield 'today by date' => ['/flights?date=2026-11-16&direction=departure'];
    }

    #[DataProvider('pages')]
    public function testStoredOperationStatusIsNotShown(string $url): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        self::resetDatabaseSchema($container);

        $timetables = $container->get('test.timetable_repository');
        $timetables->save(
            FictionalTimetable::fetch(Direction::Departure, '2026-11-15T20:00:00+00:00', [
                FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00'),
            ]),
            static function (): void {
            },
        );
        $gate = $container->get('test.timetable_gate_repository');
        $gate->addVersion(FictionalTimetable::settings('2026-11-16', '2026-11-30'), new \DateTimeImmutable('2026-11-15T20:00:00+00:00'));

        $client->request('GET', $url);
        $before = (string) $client->getResponse()->getContent();

        $store = $container->get('test.operation_store');
        $store->replace(FictionalOperation::snapshot(), new \DateTimeImmutable('2026-11-15T23:30:00+00:00'));

        $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'ZZ1001');
        self::assertSame($before, (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('テスト用の自由記述', $before);
        self::assertStringNotContainsString('天候調査中', $before);
        self::assertStringNotContainsString('operation-expiry.js', $before);
    }
}
