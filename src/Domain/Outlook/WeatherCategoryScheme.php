<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

/**
 * Turns the strongest gust and the lowest visibility of the operating hours
 * of a day into a category. The thresholds are the operator's choice
 * (docs/data-source-verification.md §11.10). The stored counts carry their
 * fingerprint, so changing them never mixes two meanings, but the new ones start counting from zero.
 *
 * The settings arrive as raw environment strings. Invalid ones never throw:
 * nothing is classified then.
 */
final readonly class WeatherCategoryScheme
{
    private ?float $windyFromKmh;
    private ?float $strongFromKmh;
    private ?float $poorBelowMeters;

    public function __construct(string $windyFromKmh, string $strongFromKmh, string $poorBelowMeters)
    {
        $windy = self::number($windyFromKmh);
        $strong = self::number($strongFromKmh);
        $poor = self::number($poorBelowMeters);

        if (null === $windy || null === $strong || null === $poor || $windy >= $strong) {
            $this->windyFromKmh = $this->strongFromKmh = $this->poorBelowMeters = null;

            return;
        }
        $this->windyFromKmh = $windy;
        $this->strongFromKmh = $strong;
        $this->poorBelowMeters = $poor;
    }

    /**
     * Names these thresholds, so that a kept forecast or counts made with other
     * ones are not used. Null when they are invalid.
     */
    public function fingerprint(): ?string
    {
        return null === $this->windyFromKmh ? null : \sprintf('%s-%s-%s', $this->windyFromKmh, $this->strongFromKmh, $this->poorBelowMeters);
    }

    public function isValid(): bool
    {
        return null !== $this->windyFromKmh;
    }

    public function classify(float $maxGustKmh, float $minVisibilityMeters): ?WeatherCategory
    {
        if (null === $this->windyFromKmh || null === $this->strongFromKmh || null === $this->poorBelowMeters) {
            return null;
        }
        if ($maxGustKmh < 0.0 || $minVisibilityMeters < 0.0) {
            return null;
        }

        $wind = match (true) {
            $maxGustKmh >= $this->strongFromKmh => WindBand::Strong,
            $maxGustKmh >= $this->windyFromKmh => WindBand::Windy,
            default => WindBand::Calm,
        };

        return new WeatherCategory($wind, $minVisibilityMeters < $this->poorBelowMeters ? VisibilityBand::Poor : VisibilityBand::Good);
    }

    private static function number(string $value): ?float
    {
        if (1 !== preg_match('/\A[1-9]\d{0,5}(?:\.\d{1,2})?\z/', $value)) {
            return null;
        }

        return (float) $value;
    }
}
