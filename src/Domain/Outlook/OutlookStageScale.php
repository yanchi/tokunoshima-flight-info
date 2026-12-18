<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * Turns counts into a stage. The part that can be replaced later (the
 * specification's Assumptions): it returns a stage, never a rate, so the
 * percentage is not shown anywhere.
 *
 * The settings arrive as raw environment strings and invalid ones never
 * throw: nothing is shown then.
 */
final readonly class OutlookStageScale
{
    private ?int $minFlights;
    private ?float $lowRate;
    private ?float $highRate;

    public function __construct(string $minFlights, string $lowRate, string $highRate)
    {
        $min = 1 === preg_match('/\A[1-9]\d{0,8}\z/', $minFlights) ? (int) $minFlights : null;
        $low = self::rate($lowRate);
        $high = self::rate($highRate);

        if (null === $min || null === $low || null === $high || $low >= $high) {
            $this->minFlights = null;
            $this->lowRate = null;
            $this->highRate = null;

            return;
        }

        $this->minFlights = $min;
        $this->lowRate = $low;
        $this->highRate = $high;
    }

    public function isValid(): bool
    {
        return null !== $this->minFlights;
    }

    /**
     * Names the stage boundaries, so that a stage kept under other ones is
     * not counted with these. The minimum number of flights is left out: it
     * decides whether a stage is shown, not what a stage means. Null when
     * the settings are invalid.
     */
    public function fingerprint(): ?string
    {
        if (null === $this->minFlights || null === $this->lowRate || null === $this->highRate) {
            return null;
        }

        return \sprintf('%s-%s', $this->lowRate, $this->highRate);
    }

    /**
     * The fewest flights (of a calendar month and direction, all years
     * together) that may be shown; null when the settings are invalid.
     */
    public function minFlights(): ?int
    {
        return $this->minFlights;
    }

    /**
     * @return ?OutlookStage null when there are too few flights to say
     *                       anything, or when the settings are invalid
     */
    public function stageFor(int $scheduledFlights, int $cancelledFlights): ?OutlookStage
    {
        if (null === $this->minFlights || null === $this->lowRate || null === $this->highRate) {
            return null;
        }
        if ($scheduledFlights < $this->minFlights || $cancelledFlights < 0 || $cancelledFlights > $scheduledFlights) {
            return null;
        }

        $rate = $cancelledFlights / $scheduledFlights;
        if ($rate >= $this->highRate) {
            return OutlookStage::Many;
        }

        return $rate >= $this->lowRate ? OutlookStage::Some : OutlookStage::Few;
    }

    /**
     * 0 &lt; rate &lt;= 1, as a plain decimal.
     */
    private static function rate(string $value): ?float
    {
        if (1 !== preg_match('/\A(?:0(?:\.\d{1,4})?|1(?:\.0{1,4})?)\z/', $value)) {
            return null;
        }
        $rate = (float) $value;

        return $rate > 0.0 ? $rate : null;
    }
}
