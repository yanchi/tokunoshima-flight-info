<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * Serialises the writes to the operation store. Separate from the timetable
 * lock. Only short database writes run under it, never a request to the
 * source, so it waits: the sync and the prune are started by cron at the same
 * minute and neither should fail for that.
 */
interface OperationLockInterface
{
    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws \Exception whatever the lock or the callback throws
     */
    public function runExclusively(callable $callback): mixed;
}
