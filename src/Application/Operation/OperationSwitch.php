<?php

declare(strict_types=1);

namespace App\Application\Operation;

/**
 * Whether operation status is fetched and shown (FR-024, FR-025). Off unless
 * the setting is exactly "1", so a typo never publishes anything.
 */
final readonly class OperationSwitch
{
    public function __construct(private string $enabled)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled;
    }
}
