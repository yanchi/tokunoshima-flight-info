<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Port\OperationLockInterface;

/**
 * TEST ONLY. Runs the callback without locking.
 */
final class PassThroughOperationLock implements OperationLockInterface
{
    public bool $held = false;

    public function runExclusively(callable $callback): mixed
    {
        $this->held = true;
        try {
            return $callback();
        } finally {
            $this->held = false;
        }
    }
}
