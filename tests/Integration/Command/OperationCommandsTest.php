<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Application\DTO\OperationAttemptResult;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\ResetsOperationStore;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Container wiring of the operation commands. The test environment has no
 * consumer key, so the client fails before any request is made.
 */
final class OperationCommandsTest extends KernelTestCase
{
    use ResetsOperationStore;

    protected function setUp(): void
    {
        self::deleteOperationDatabase();
    }

    protected function tearDown(): void
    {
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '';
        parent::tearDown();
        self::deleteOperationDatabase();
    }

    public function testSyncDoesNothingWhileDisabled(): void
    {
        $tester = $this->tester('app:operation:sync');

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('disabled', $tester->getDisplay());
        self::assertNull(self::store()->findAttempt(Direction::Departure));
    }

    public function testSyncFailsWhenEnabledAndNothingCanBeFetched(): void
    {
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '1';

        self::assertSame(Command::FAILURE, $this->tester('app:operation:sync')->execute([]));

        foreach (Direction::cases() as $direction) {
            self::assertSame(OperationAttemptResult::Failed, self::store()->findAttempt($direction)?->result);
        }
    }

    public function testPruneDeletesPastDaysWhileDisabled(): void
    {
        $tester = $this->tester('app:operation:prune');
        $past = FictionalOperation::snapshot(fetchedAt: '2020-01-01T00:00:00+00:00');
        self::store()->replace($past, new \DateTimeImmutable());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertNull(self::store()->find(Direction::Departure, ServiceDate::fromString('2020-01-01')));
    }

    private function tester(string $command): CommandTester
    {
        $kernel = self::bootKernel();

        return new CommandTester(new Application($kernel)->find($command));
    }

    private static function store(): OperationStoreInterface
    {
        $store = self::getContainer()->get('test.operation_store');

        return $store;
    }
}
