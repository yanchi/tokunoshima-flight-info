<?php

declare(strict_types=1);

namespace App\Application\Outlook;

/**
 * Whether the cancellation counts are made and shown (specs/002-cancellation-outlook
 * FR-009). Off unless the setting is exactly "1", so a typo never publishes
 * anything.
 */
final readonly class OutlookSwitch
{
    public function __construct(private string $enabled)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled;
    }
}
