<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Lock;

use App\Infrastructure\Lock\SymfonyOperationLock;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class SymfonyOperationLockTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/tkn-lock-test-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    public function testHoldsItsOwnLockWhileTheCallbackRunsAndReleasesIt(): void
    {
        $other = $this->factory()->createLock('tkn-operation');
        $timetable = $this->factory()->createLock('tkn-timetable');
        self::assertTrue($timetable->acquire(false));

        // Not blocked by the timetable lock.
        $heldElsewhere = $this->lock()->runExclusively(static fn (): bool => !$other->acquire(false));

        self::assertTrue($heldElsewhere);
        self::assertTrue($other->acquire(false));
        $other->release();
        $timetable->release();
    }

    public function testIsReleasedWhenTheCallbackThrows(): void
    {
        try {
            $this->lock()->runExclusively(self::throwing(...));
            self::fail('The callback exception should have been rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('TEST ONLY', $e->getMessage());
        }

        $other = $this->factory()->createLock('tkn-operation');
        self::assertTrue($other->acquire(false));
        $other->release();
    }

    /**
     * Declared to return, so the call site is not seen as dead code.
     */
    private static function throwing(): string
    {
        throw new \RuntimeException('TEST ONLY');
    }

    private function lock(): SymfonyOperationLock
    {
        return new SymfonyOperationLock($this->factory(), new RecordingLogger());
    }

    private function factory(): LockFactory
    {
        return new LockFactory(new FlockStore($this->directory));
    }
}
