<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\DTO\DayOutcome;
use App\Application\DTO\StageNote;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Tests\Support\ResetsDatabaseSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * specs/004-outlook-accuracy FR-007: what /about and /sources say about the
 * data kept follows the accuracy record. The wording is the one approved by the
 * operator on 2026-12-18 (research.md R8, Open 3).
 */
final class InfoPagesAccuracyTest extends WebTestCase
{
    use ResetsDatabaseSchema;

    /** The new sentence about the stage kept for tomorrow, in sources and about. */
    private const NEW_SENTENCE = '前日に出した目安の段階';
    /** The old sentence of about that lists nothing kept per day. */
    private const OLD_ABOUT_SENTENCE = '数えたものです。便名や、特定の日・便の記録は保存しません';
    private const ENV = [
        'OUTLOOK_ENABLED' => '1',
        'OUTLOOK_CANCELLED_STATUSES' => 'cancelled',
        'OPERATION_STATUS_ENABLED' => '1',
        'OUTLOOK_WEATHER_ENABLED' => '1',
        'OUTLOOK_ACCURACY_ENABLED' => '1',
    ];

    protected function setUp(): void
    {
        self::resetDatabaseSchema(static::createClient()->getContainer());
        static::ensureKernelShutdown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'about' => ['/about'];
        yield 'sources' => ['/sources'];
    }

    #[DataProvider('pages')]
    public function testNothingNewWhileTheRecordIsOffAndNothingIsKept(string $path): void
    {
        $html = $this->get($path, ['OUTLOOK_ENABLED' => '1', 'OUTLOOK_CANCELLED_STATUSES' => 'cancelled', 'OPERATION_STATUS_ENABLED' => '1']);

        self::assertStringNotContainsString(self::NEW_SENTENCE, $html);
        if ('/about' === $path) {
            self::assertStringContainsString(self::OLD_ABOUT_SENTENCE, $html);
        }
    }

    #[DataProvider('pages')]
    public function testTheNewSentenceAppearsWhileTheRecordIsOn(string $path): void
    {
        $html = $this->get($path, self::ENV);

        self::assertStringContainsString(self::NEW_SENTENCE, $html);
        self::assertStringNotContainsString(self::OLD_ABOUT_SENTENCE, $html);
    }

    #[DataProvider('pages')]
    public function testItDoesNotAppearWhenTheRecordCannotWork(string $path): void
    {
        // The weather is off: the record is off too (AccuracySwitch).
        $html = $this->get($path, [...self::ENV, 'OUTLOOK_WEATHER_ENABLED' => '']);

        self::assertStringNotContainsString(self::NEW_SENTENCE, $html);
    }

    #[DataProvider('pages')]
    public function testItKeepsAppearingWhileStageNotesAreStoredAfterTheRecordIsStopped(string $path): void
    {
        $client = static::createClient();
        $client->getContainer()->get('test.outlook_repository')->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Departure, OutlookStage::Some, '40-55-5000', '0.02-0.05'));

        $client->request('GET', $path);

        self::assertStringContainsString(self::NEW_SENTENCE, (string) $client->getResponse()->getContent());
    }

    #[DataProvider('pages')]
    public function testItKeepsAppearingWhileAccuracyCountsAreStored(string $path): void
    {
        $client = static::createClient();
        $client->getContainer()->get('test.outlook_repository')->addDay(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 0)]);
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement("INSERT INTO outlook_accuracy_count VALUES ('40-55-5000', '0.02-0.05', '2026-12', 'departure', 'few', 3, 0, 1)");

        $client->request('GET', $path);

        self::assertStringContainsString(self::NEW_SENTENCE, (string) $client->getResponse()->getContent());
        self::assertCount(1, $client->getContainer()->get('test.outlook_repository')->accuracyCounts());
    }

    #[DataProvider('pages')]
    public function testItAppearsTooWhenWhatIsKeptCannotBeRead(string $path): void
    {
        $client = static::createClient();
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        $this->hideTables($connection);
        try {
            $client->request('GET', $path);

            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertStringContainsString(self::NEW_SENTENCE, (string) $client->getResponse()->getContent());
        } finally {
            $this->restoreTables($connection);
        }
    }

    public function testBothRecordsSayBothAndNotTheOldSentence(): void
    {
        $html = $this->get('/about', [...self::ENV, 'OUTLOOK_DAILY_RECORD_ENABLED' => '1']);

        self::assertStringContainsString(self::NEW_SENTENCE, $html);
        self::assertStringContainsString('日付・出発到着ごとの予定便数と欠航便数', $html);
        self::assertStringNotContainsString(self::OLD_ABOUT_SENTENCE, $html);

        $sources = $this->get('/sources', [...self::ENV, 'OUTLOOK_DAILY_RECORD_ENABLED' => '1']);
        self::assertStringContainsString(self::NEW_SENTENCE, $sources);
        self::assertStringContainsString('日付・出発到着ごとの予定便数と欠航便数', $sources);
    }

    public function testTheOldSentenceIsGoneWhileNotesRemainAndWhenTheyCannotBeRead(): void
    {
        $visible = ['OUTLOOK_ENABLED' => '1', 'OUTLOOK_CANCELLED_STATUSES' => 'cancelled', 'OPERATION_STATUS_ENABLED' => '1'];

        // A note remains although the record is off.
        $html = $this->getWithSetup('/about', $visible, static function ($container): void {
            $container->get('test.outlook_repository')->saveStageNote(new StageNote(ServiceDate::fromString('2026-12-15'), Direction::Departure, OutlookStage::Some, '40-55-5000', '0.02-0.05'));
        });
        self::assertStringContainsString(self::NEW_SENTENCE, $html);
        self::assertStringNotContainsString(self::OLD_ABOUT_SENTENCE, $html);

        // What is kept cannot be read: it says so rather than deny it.
        $html = $this->getWithSetup('/about', $visible, function ($container): void {
            $this->hideTables($container->get('doctrine.dbal.default_connection'));
        }, function ($container): void {
            $this->restoreTables($container->get('doctrine.dbal.default_connection'));
        });
        self::assertStringContainsString(self::NEW_SENTENCE, $html);
        self::assertStringNotContainsString(self::OLD_ABOUT_SENTENCE, $html);
    }

    #[DataProvider('pages')]
    public function testTheDailyRecordAloneDoesNotSayIt(string $path): void
    {
        $html = $this->get($path, ['OUTLOOK_ENABLED' => '1', 'OUTLOOK_CANCELLED_STATUSES' => 'cancelled', 'OPERATION_STATUS_ENABLED' => '1', 'OUTLOOK_DAILY_RECORD_ENABLED' => '1']);

        self::assertStringNotContainsString(self::NEW_SENTENCE, $html);
    }

    /**
     * @return iterable<string, array{bool, bool, string, string}> daily record, accuracy, sources sentence, about sentence
     */
    public static function fourWays(): iterable
    {
        yield 'neither' => [false, false, '最後に数えた日だけを保存します。', '数えたものです。便名や、特定の日・便の記録は保存しません。'];
        // The wording of the daily record alone is what it was before 004.
        yield 'daily record only' => [true, false, '最後に数えた日を保存します。', '数えたものです。便名や、便ごとの記録は保存しません。'];
        yield 'accuracy only' => [false, true, '最後に数えた日だけを保存します（このあとに書く項目を除く）。', '数えたものです。このあとに書くものを除き、便名や、特定の日・便の記録は保存しません。'];
        yield 'both' => [true, true, '最後に数えた日だけを保存します（このあとに書く項目を除く）。', '数えたものです。このあとに書くものを除き、便名や、特定の日・便の記録は保存しません。'];
    }

    #[DataProvider('fourWays')]
    public function testTheExistingSentencesFollowTheTwoRecords(bool $daily, bool $accuracy, string $sources, string $about): void
    {
        $env = ['OUTLOOK_ENABLED' => '1', 'OUTLOOK_CANCELLED_STATUSES' => 'cancelled', 'OPERATION_STATUS_ENABLED' => '1'];
        if ($daily) {
            $env['OUTLOOK_DAILY_RECORD_ENABLED'] = '1';
        }
        if ($accuracy) {
            $env['OUTLOOK_WEATHER_ENABLED'] = $env['OUTLOOK_ACCURACY_ENABLED'] = '1';
        }

        self::assertStringContainsString($sources, $this->get('/sources', $env));
        self::assertStringContainsString($about, $this->get('/about', $env));
        self::assertSame($accuracy, str_contains($this->get('/sources', $env), self::NEW_SENTENCE));
    }

    public function testTheOutlookPageIsNotChanged(): void
    {
        $without = $this->get('/outlook', ['OUTLOOK_ENABLED' => '1', 'OUTLOOK_CANCELLED_STATUSES' => 'cancelled', 'OPERATION_STATUS_ENABLED' => '1', 'OUTLOOK_WEATHER_ENABLED' => '1']);
        $with = $this->get('/outlook', self::ENV);

        self::assertStringNotContainsString(self::NEW_SENTENCE, $with);
        self::assertSame($this->withoutDynamicParts($without), $this->withoutDynamicParts($with));
    }

    private function withoutDynamicParts(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) preg_replace('/name="_csrf_token"[^>]*>|nonce="[^"]*"/', '', $html));
    }

    /**
     * @param array<string, string> $env
     */
    private function getWithSetup(string $path, array $env, callable $setup, ?callable $teardown = null): string
    {
        static::ensureKernelShutdown();
        $names = array_keys($env);
        try {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = $env[$name];
            }
            $client = static::createClient();
            self::resetDatabaseSchema($client->getContainer());
            $setup($client->getContainer());
            try {
                $client->request('GET', $path);

                return (string) $client->getResponse()->getContent();
            } finally {
                if (null !== $teardown) {
                    $teardown($client->getContainer());
                }
            }
        } finally {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = '';
            }
            static::ensureKernelShutdown();
        }
    }

    /**
     * The tables are renamed, not dropped: the schema of the next test must find them.
     */
    private function hideTables(object $connection): void
    {
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        foreach (['outlook_stage_note', 'outlook_accuracy_count'] as $table) {
            $connection->executeStatement(\sprintf('ALTER TABLE %s RENAME TO %s_hidden', $table, $table));
        }
    }

    private function restoreTables(object $connection): void
    {
        \assert($connection instanceof \Doctrine\DBAL\Connection);
        foreach (['outlook_stage_note', 'outlook_accuracy_count'] as $table) {
            $connection->executeStatement(\sprintf('ALTER TABLE %s_hidden RENAME TO %s', $table, $table));
        }
    }

    /**
     * @param array<string, string> $env
     */
    private function get(string $path, array $env): string
    {
        static::ensureKernelShutdown();
        $names = array_unique([...array_keys(self::ENV), ...array_keys($env), 'OUTLOOK_DAILY_RECORD_ENABLED']);
        try {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = $env[$name] ?? '';
            }
            $client = static::createClient();
            $client->request('GET', $path);

            return (string) $client->getResponse()->getContent();
        } finally {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = '';
            }
            static::ensureKernelShutdown();
        }
    }
}
