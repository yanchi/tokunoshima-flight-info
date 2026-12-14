<?php

declare(strict_types=1);

namespace App\Application\Outlook;

/**
 * Whether the counts of each finished day are kept too
 * (specs/005-daily-cancellation-record FR-005). Off unless the setting is
 * exactly "1", and off while the cancellation counts are off.
 */
final readonly class DailyRecordSwitch
{
    public function __construct(private string $enabled, private OutlookSwitch $outlook)
    {
    }

    public function isEnabled(): bool
    {
        return '1' === $this->enabled && $this->outlook->isEnabled();
    }
}
