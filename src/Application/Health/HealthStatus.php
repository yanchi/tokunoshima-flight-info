<?php

declare(strict_types=1);

namespace App\Application\Health;

/**
 * What the external monitor is told about the published timetable. Listed
 * from the least to the most severe; the overall status is the worst one.
 */
enum HealthStatus: string
{
    /** No gate settings yet, so no timetable is meant to be shown. */
    case NotPublished = 'not_published';
    case Ok = 'ok';
    /** The compared period ends soon: compare the next one. */
    case Expiring = 'expiring';
    /** The fetch is past the warning threshold: the sync is not succeeding. */
    case Stale = 'stale';
    /** The direction's timetable is not being shown. */
    case Suspended = 'suspended';
    /** The state could not be read. */
    case Error = 'error';

    public function isHealthy(): bool
    {
        // Expiring is a notice, not a fault: failing on it would hide a
        // stopped sync for the whole notice period (.github/workflows).
        return self::NotPublished === $this || self::Ok === $this || self::Expiring === $this;
    }

    /**
     * @param non-empty-list<self> $statuses
     */
    public static function worst(array $statuses): self
    {
        $order = self::cases();
        usort($statuses, static fn (self $a, self $b): int => array_search($b, $order, true) <=> array_search($a, $order, true));

        return $statuses[0];
    }
}
