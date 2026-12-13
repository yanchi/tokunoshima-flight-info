<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

use App\Domain\Flight\ServiceDate;

/**
 * Whether the counting has stopped advancing (specs/002-cancellation-outlook
 * FR-009b, operator decision 2026-12-13): the last day counted is more than
 * the set number of days before today (JST). On a normal day it is 1 or 2
 * days before. Days with no flights and the like do not advance it either, so
 * the page only says so and stays shown.
 *
 * The setting arrives as a raw environment string. An invalid one never
 * throws: the page is not shown then (OutlookVisibility).
 */
final readonly class CountingStaleness
{
    private const MIN_DAYS = 2;
    private const MAX_DAYS = 31;

    private ?int $afterDays;

    public function __construct(string $afterDays)
    {
        $days = 1 === preg_match('/\A[1-9]\d?\z/', $afterDays) ? (int) $afterDays : 0;
        $this->afterDays = $days >= self::MIN_DAYS && $days <= self::MAX_DAYS ? $days : null;
    }

    public function isValid(): bool
    {
        return null !== $this->afterDays;
    }

    /**
     * @param ?ServiceDate $lastCounted null before any day is counted: there
     *                                  are no old counts to mislead with
     */
    public function isStale(?ServiceDate $lastCounted, ServiceDate $today): bool
    {
        if (null === $this->afterDays || null === $lastCounted) {
            return false;
        }

        return $lastCounted->compareTo($today->addDays(-$this->afterDays)) < 0;
    }
}
