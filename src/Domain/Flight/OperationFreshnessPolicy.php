<?php

declare(strict_types=1);

namespace App\Domain\Flight;

/**
 * How long operation status may be shown (FR-012): until the earlier of the
 * source's own limit and a maximum age from the time the data was generated.
 *
 * The settings arrive as raw environment strings. Invalid values never throw;
 * nothing is usable then, so the site errs towards showing no status.
 */
final readonly class OperationFreshnessPolicy
{
    private ?int $maxAgeSeconds;
    private ?int $futureToleranceSeconds;

    public function __construct(string $maxAgeSeconds, string $futureToleranceSeconds)
    {
        $maxAge = self::parse($maxAgeSeconds);
        $tolerance = self::parse($futureToleranceSeconds);

        if (null === $maxAge || 0 === $maxAge || null === $tolerance) {
            $this->maxAgeSeconds = null;
            $this->futureToleranceSeconds = null;

            return;
        }

        $this->maxAgeSeconds = $maxAge;
        $this->futureToleranceSeconds = $tolerance;
    }

    public function isValid(): bool
    {
        return null !== $this->maxAgeSeconds;
    }

    /**
     * @return ?\DateTimeImmutable last instant at which the data may be shown,
     *                             null when the settings are invalid
     */
    public function expiresAt(\DateTimeImmutable $generatedAt, \DateTimeImmutable $validUntil): ?\DateTimeImmutable
    {
        if (null === $this->maxAgeSeconds) {
            return null;
        }

        $byAge = $generatedAt->modify(\sprintf('+%d seconds', $this->maxAgeSeconds));

        return min($byAge, $validUntil);
    }

    /**
     * Whether a timestamp is further ahead of now than the allowed clock
     * error. True when the settings are invalid.
     */
    public function isFutureDated(\DateTimeImmutable $instant, \DateTimeImmutable $now): bool
    {
        return null === $this->futureToleranceSeconds
            || $instant > $now->modify(\sprintf('+%d seconds', $this->futureToleranceSeconds));
    }

    /**
     * The expiry instant itself is still within the limit.
     */
    public function isUsable(\DateTimeImmutable $generatedAt, \DateTimeImmutable $validUntil, \DateTimeImmutable $now): bool
    {
        $expiresAt = $this->expiresAt($generatedAt, $validUntil);

        return null !== $expiresAt && $now <= $expiresAt && !$this->isFutureDated($generatedAt, $now);
    }

    /**
     * Plain non-negative decimal integers only; nine digits cannot overflow.
     */
    private static function parse(string $value): ?int
    {
        return 1 === preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $value) ? (int) $value : null;
    }
}
