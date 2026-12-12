<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * The weather categories of the coming days, kept between the cron command
 * that fetches them and the page that shows them. The page only reads: a
 * request to the weather source never runs while someone waits for a page.
 *
 * How long a fetch may be shown is a setting (CLAUDE.md §8). With an invalid
 * one, nothing is kept and nothing is read.
 */
final readonly class WeatherForecastStore
{
    private const KEY = 'outlook_weather_forecast_v2';
    private ?int $maxAgeSeconds;

    /**
     * @param string $maxAgeSeconds the raw setting; longer than the cron interval,
     *                              so that one missed run does not empty the page
     */
    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        string $maxAgeSeconds,
    ) {
        $this->maxAgeSeconds = 1 === preg_match('/\A[1-9]\d{0,4}\z/', $maxAgeSeconds) && (int) $maxAgeSeconds <= 86400 ? (int) $maxAgeSeconds : null;
    }

    public function isValid(): bool
    {
        return null !== $this->maxAgeSeconds;
    }

    /**
     * @param array<string, string> $categories "YYYY-MM-DD" (JST) => category key
     *
     * @return bool false when nothing was kept
     */
    public function save(array $categories, \DateTimeImmutable $fetchedAt, string $scheme): bool
    {
        if (null === $this->maxAgeSeconds) {
            return false;
        }
        $item = $this->cache->getItem(self::KEY);
        $item->set(['fetchedAt' => $fetchedAt->getTimestamp(), 'scheme' => $scheme, 'categories' => $categories]);
        $item->expiresAfter($this->maxAgeSeconds);

        return $this->cache->save($item);
    }

    /**
     * @return ?array{fetchedAt: \DateTimeImmutable, scheme: string, categories: array<string, string>}
     */
    public function read(): ?array
    {
        $item = $this->cache->getItem(self::KEY);
        $value = $item->isHit() ? $item->get() : null;
        if (!\is_array($value) || !\is_int($value['fetchedAt'] ?? null) || !\is_string($value['scheme'] ?? null) || !\is_array($value['categories'] ?? null)) {
            return null;
        }
        // Checked here too, so that a shorter setting applies at once.
        if (null === $this->maxAgeSeconds || $this->clock->now()->getTimestamp() - $value['fetchedAt'] >= $this->maxAgeSeconds) {
            return null;
        }

        $categories = [];
        foreach ($value['categories'] as $day => $key) {
            if (\is_string($day) && \is_string($key)) {
                $categories[$day] = $key;
            }
        }

        return ['fetchedAt' => new \DateTimeImmutable('@'.$value['fetchedAt']), 'scheme' => $value['scheme'], 'categories' => $categories];
    }
}
