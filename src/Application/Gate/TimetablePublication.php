<?php

declare(strict_types=1);

namespace App\Application\Gate;

use App\Application\DTO\TimetableFetchResult;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Flight\Weekday;

/**
 * Which days of a direction's timetable may be published
 * (docs/data-source-verification.md §7 step 7 「照合なしの自動公開」).
 *
 * Switched off, the gate decides: the compared period of the version in
 * force. Switched on, the stored fetch is published as it is, without a
 * comparison with the official timetable (operator decision, 2026-12-10).
 * A direction withdrawn from the version in force stays out either way, so
 * the operator can still stop it by hand. Freshness is judged separately.
 */
final readonly class TimetablePublication
{
    /** The furthest day published automatically, counted from today. */
    private const MAX_DAYS = 366;

    private bool $automatic;

    /**
     * @param string $autoPublish "1" to publish without a comparison; anything else keeps the gate
     */
    public function __construct(string $autoPublish)
    {
        $this->automatic = '1' === $autoPublish;
    }

    public function isAutomatic(): bool
    {
        return $this->automatic;
    }

    public function period(?TimetableGateState $gate, Direction $direction, ?TimetableFetchResult $fetch, ServiceDate $today): ?ComparedPeriod
    {
        if (!$this->automatic) {
            return $gate?->publishedPeriod($direction);
        }

        if (null === $fetch || true === $gate?->isWithdrawn($direction)) {
            return null;
        }

        return self::unbrokenDays($fetch, $today);
    }

    /**
     * From the first day with a flight, today or later, as long as every
     * following day has one: a day past a gap is not shown as having no
     * flights, which the data may simply not cover.
     */
    private static function unbrokenDays(TimetableFetchResult $fetch, ServiceDate $today): ?ComparedPeriod
    {
        $from = null;
        $to = null;
        for ($offset = 0; $offset < self::MAX_DAYS; ++$offset) {
            $day = $today->addDays($offset);
            if (self::hasEntry($fetch, $day)) {
                $from ??= $day;
                $to = $day;
            } elseif (null !== $from) {
                break;
            }
        }

        return null === $from || null === $to ? null : new ComparedPeriod($from, $to);
    }

    private static function hasEntry(TimetableFetchResult $fetch, ServiceDate $day): bool
    {
        $weekday = Weekday::from((int) $day->toDateTime()->format('N'));
        foreach ($fetch->entries as $entry) {
            if ($entry->weekday === $weekday && $entry->validFrom->compareTo($day) <= 0 && $entry->validTo->compareTo($day) >= 0) {
                return true;
            }
        }

        return false;
    }
}
