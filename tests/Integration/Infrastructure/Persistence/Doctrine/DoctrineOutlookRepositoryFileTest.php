<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Infrastructure\Persistence\Doctrine\DoctrineOutlookRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The purge rewrites the database file, so a deleted row's bytes are gone
 * from it (specs/002 FR-009). TEST ONLY data, in a temporary SQLite file.
 */
final class DoctrineOutlookRepositoryFileTest extends TestCase
{
    private const MARKER = 'ZZTESTMARKER';
    private const PRECONDITION_MARKER = 'ZZPRECONDITION';

    private string $path;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/tkn-outlook-'.bin2hex(random_bytes(6)).'.db';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->path]);
        $this->connection->executeStatement('CREATE TABLE outlook_monthly_count (year_month VARCHAR(7) NOT NULL, direction VARCHAR(16) NOT NULL, scheduled_flights INTEGER NOT NULL, cancelled_flights INTEGER NOT NULL, counted_days INTEGER NOT NULL, PRIMARY KEY (year_month, direction))');
        $this->connection->executeStatement('CREATE TABLE outlook_weather_count (scheme VARCHAR(32) NOT NULL, year_month VARCHAR(7) NOT NULL, category VARCHAR(16) NOT NULL, direction VARCHAR(16) NOT NULL, scheduled_flights INTEGER NOT NULL, cancelled_flights INTEGER NOT NULL, counted_days INTEGER NOT NULL, PRIMARY KEY (scheme, year_month, category, direction))');
        $this->connection->executeStatement('CREATE TABLE outlook_daily_count (service_date DATE NOT NULL, direction VARCHAR(16) NOT NULL, scheduled_flights INTEGER NOT NULL, cancelled_flights INTEGER NOT NULL, PRIMARY KEY (service_date, direction))');
        $this->connection->executeStatement('CREATE TABLE outlook_stage_note (service_date DATE NOT NULL, direction VARCHAR(16) NOT NULL, stage VARCHAR(8) NOT NULL, scheme VARCHAR(32) NOT NULL, scale VARCHAR(32) NOT NULL, PRIMARY KEY (service_date, direction))');
        $this->connection->executeStatement('CREATE TABLE outlook_accuracy_count (scheme VARCHAR(32) NOT NULL, scale VARCHAR(32) NOT NULL, year_month VARCHAR(7) NOT NULL, direction VARCHAR(16) NOT NULL, stage VARCHAR(8) NOT NULL, scheduled_flights INTEGER NOT NULL, cancelled_flights INTEGER NOT NULL, counted_days INTEGER NOT NULL, PRIMARY KEY (scheme, scale, year_month, direction, stage))');
        $this->connection->executeStatement('CREATE TABLE outlook_state (id SMALLINT NOT NULL, last_counted_date DATE DEFAULT NULL, started_on DATE DEFAULT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        foreach ([$this->path, $this->path.'-wal', $this->path.'-shm', $this->path.'-journal'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function journalModes(): iterable
    {
        yield 'rollback journal' => ['delete'];
        yield 'WAL' => ['wal'];
    }

    #[DataProvider('journalModes')]
    public function testThePurgedRowsLeaveNoBytesInTheFile(string $journalMode): void
    {
        // The journal mode is kept in the file, so it holds for the purge too.
        $actual = $this->connection->fetchOne('PRAGMA journal_mode = '.$journalMode);
        self::assertIsString($actual);
        self::assertSame($journalMode, strtolower($actual), 'The file system must allow this journal mode, or the case tests another one.');
        // Set on every connection: a build with secure_delete on by default
        // (the CI runner's) would overwrite deleted rows itself, and the test
        // could not tell the rewrite from it. The setting is lost when the
        // connection is closed, so it is set again after each reconnection.
        $this->connection->executeStatement('PRAGMA secure_delete = 0');

        // Precondition: here a plain DELETE leaves the bytes behind.
        $this->insertMarker(self::PRECONDITION_MARKER);
        $this->connection->executeStatement('DELETE FROM outlook_monthly_count');
        $this->connection->close();
        self::assertStringContainsString(self::PRECONDITION_MARKER, $this->fileBytes(), 'A plain DELETE must leave the bytes, or the test proves nothing.');

        $this->connection->executeStatement('PRAGMA secure_delete = 0');
        $this->insertMarker(self::MARKER);
        $this->connection->close();
        self::assertStringContainsString(self::MARKER, $this->fileBytes());

        // Reconnects here, and the setting is made before the purge uses it.
        $this->connection->executeStatement('PRAGMA secure_delete = 0');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $deleted = new DoctrineOutlookRepository($entityManager, new NullLogger())->purgeAll();

        self::assertSame(['outlook_monthly_count' => 1, 'outlook_weather_count' => 0, 'outlook_daily_count' => 0, 'outlook_accuracy_count' => 0, 'outlook_stage_note' => 0, 'outlook_state' => 0], $deleted);
        // Read while the connection is still open. Closing the last connection
        // checkpoints the WAL by itself, which would hide a missing checkpoint
        // in the purge (a web or cron connection may be open in production).
        self::assertStringNotContainsString(self::MARKER, $this->fileBytes());
    }

    private function insertMarker(string $marker): void
    {
        $this->connection->insert('outlook_monthly_count', ['year_month' => $marker, 'direction' => 'departure', 'scheduled_flights' => 1, 'cancelled_flights' => 0, 'counted_days' => 1]);
    }

    private function fileBytes(): string
    {
        $bytes = '';
        foreach ([$this->path, $this->path.'-wal'] as $file) {
            if (is_file($file)) {
                $bytes .= (string) file_get_contents($file);
            }
        }

        return $bytes;
    }
}
