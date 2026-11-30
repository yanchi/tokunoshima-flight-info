<?php

declare(strict_types=1);

namespace App\Infrastructure\Lock;

use App\Application\Port\OperationLockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Blocking lock with its own name. Like the timetable lock, the flock store
 * works only while production is a single container.
 */
final readonly class SymfonyOperationLock implements OperationLockInterface
{
    private const NAME = 'tkn-operation';

    public function __construct(
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {
    }

    public function runExclusively(callable $callback): mixed
    {
        // No TTL and no release on destruct, as in SymfonyTimetableLock.
        $lock = $this->lockFactory->createLock(self::NAME, null, false);
        $lock->acquire(true);

        try {
            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                $this->logger->error('Operation lock could not be released ({exception}).', ['exception' => $e::class]);
            }
        }
    }
}
