<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\WeatherForecastStore;
use App\Domain\Outlook\WeatherCategoryScheme;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Run by cron: asks the weather source for the coming days and keeps their
 * categories for the page. A failed or empty answer keeps what was kept
 * before (it expires on its own), so the page is not emptied by one failure.
 */
final readonly class RefreshWeatherForecast
{
    public function __construct(
        private DayWeatherCategorizer $categorizer,
        private WeatherForecastStore $store,
        private WeatherCategoryScheme $scheme,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return ?int the number of days kept; null when the weather is off or the source gave nothing usable or it could not be kept
     */
    public function execute(): ?int
    {
        $fingerprint = $this->scheme->fingerprint();
        if (!$this->categorizer->isActive() || null === $fingerprint) {
            return null;
        }

        $categories = $this->categorizer->categories(0, GetWeatherOutlook::DAYS);
        if ([] === $categories) {
            return null;
        }

        if (!$this->store->save(array_map(static fn ($category): string => $category->key(), $categories), $this->clock->now(), $fingerprint)) {
            $this->logger->error('The weather categories could not be kept.');

            return null;
        }

        return \count($categories);
    }
}
