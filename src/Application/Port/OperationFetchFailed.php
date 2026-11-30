<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * Operation status for a direction could not be fetched or did not pass
 * validation. The message is logged and stored, so it must never contain
 * credentials, request URLs or response values.
 */
final class OperationFetchFailed extends \RuntimeException
{
    /**
     * @param bool $invalidResponse true when a response arrived but was rejected
     */
    public function __construct(string $message, public readonly bool $invalidResponse = false)
    {
        parent::__construct($message);
    }
}
