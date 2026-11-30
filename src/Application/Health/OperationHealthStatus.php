<?php

declare(strict_types=1);

namespace App\Application\Health;

enum OperationHealthStatus: string
{
    /** Switched off: nothing is fetched or shown. */
    case Disabled = 'disabled';
    case Ok = 'ok';
    /** No status within its expiry, so the board shows none. */
    case Stale = 'stale';

    public function isHealthy(): bool
    {
        return self::Stale !== $this;
    }
}
