<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use App\Application\Port\WeatherFetchFailed;
use App\Application\Port\WeatherProviderInterface;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WeatherCategoryScheme;
use Psr\Log\LoggerInterface;

/**
 * Turns the weather source's days into categories. It never throws: with
 * the weather off, an invalid scheme or a failed fetch, a day simply has no
 * category, and its flights are counted by month only.
 */
final readonly class DayWeatherCategorizer
{
    public function __construct(
        private WeatherSwitch $switch,
        private WeatherCategoryScheme $scheme,
        private WeatherProviderInterface $provider,
        private LoggerInterface $logger,
    ) {
    }

    public function isActive(): bool
    {
        return $this->switch->isEnabled() && $this->scheme->isValid();
    }

    /**
     * @return ?string names the thresholds in use; null when they are invalid
     */
    public function fingerprint(): ?string
    {
        return $this->scheme->fingerprint();
    }

    /**
     * @param int<0, 92> $pastDays
     * @param int<0, 16> $forecastDays 0 for none; today is then not included
     *
     * @return array<string, WeatherCategory> "YYYY-MM-DD" (JST) => category
     */
    public function categories(int $pastDays, int $forecastDays): array
    {
        if (!$this->isActive()) {
            return [];
        }

        try {
            // The source's forecast_days counts today, so ask for at least 1.
            $days = $this->provider->fetch($pastDays, max(1, $forecastDays));
        } catch (WeatherFetchFailed $e) {
            // The kind only: never the answer.
            $this->logger->error('The weather could not be fetched ({exception}: {reason}).', ['exception' => $e::class, 'reason' => $e->reason->value]);

            return [];
        }

        $categories = [];
        foreach ($days as $day) {
            $category = $this->scheme->classify($day->maxGustKmh, $day->minVisibilityMeters);
            if (null !== $category) {
                $categories[$day->day->toString()] = $category;
            }
        }

        if ([] === $categories) {
            $this->logger->warning('The weather answer had no usable day.');
        }

        return $categories;
    }
}
