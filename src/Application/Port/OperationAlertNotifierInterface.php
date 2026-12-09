<?php

declare(strict_types=1);

namespace App\Application\Port;

use App\Application\DTO\OperationAlert;

/**
 * Tells the operator that operation status shows something to check (FR-028).
 */
interface OperationAlertNotifierInterface
{
    /**
     * Whether a mail can be sent at all: the addresses are valid and, in
     * production, the transport delivers.
     */
    public function isConfigured(): bool;

    /**
     * @throws OperationAlertNotSent
     */
    public function notify(OperationAlert $alert): void;
}
