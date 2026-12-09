<?php

declare(strict_types=1);

namespace App\Application\Operation;

/**
 * Whether the operator is mailed when operation status shows a cancellation or
 * another irregular status (FR-028). Off unless the setting is exactly "1", so
 * a typo never sends anything. It is separate from OperationSwitch: the alert
 * can be stopped without stopping the display.
 */
final readonly class OperationAlertSwitch
{
    public function __construct(private string $enabled)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled;
    }
}
