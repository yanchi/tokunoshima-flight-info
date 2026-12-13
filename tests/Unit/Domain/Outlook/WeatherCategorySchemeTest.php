<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Outlook\VisibilityBand;
use App\Domain\Outlook\WeatherCategory;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Domain\Outlook\WindBand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The thresholds are test values, not the operator's.
 */
final class WeatherCategorySchemeTest extends TestCase
{
    /**
     * @return iterable<string, array{float, float, string}> gust km/h, visibility m, key
     */
    public static function days(): iterable
    {
        yield 'calm and clear' => [10.0, 20000.0, 'calm_good'];
        yield 'just under windy' => [39.9, 20000.0, 'calm_good'];
        yield 'windy from its boundary' => [40.0, 20000.0, 'windy_good'];
        yield 'just under strong' => [54.9, 20000.0, 'windy_good'];
        yield 'strong from its boundary' => [55.0, 20000.0, 'strong_good'];
        yield 'visibility on its boundary is good' => [10.0, 5000.0, 'calm_good'];
        yield 'visibility just under is poor' => [10.0, 4999.9, 'calm_poor'];
        yield 'strong and poor' => [80.0, 800.0, 'strong_poor'];
    }

    #[DataProvider('days')]
    public function testClassifies(float $gust, float $visibility, string $key): void
    {
        self::assertSame($key, new WeatherCategoryScheme('40', '55', '5000')->classify($gust, $visibility)?->key());
    }

    public function testAKeyReadsBackAndAnUnknownOneDoesNot(): void
    {
        $category = WeatherCategory::fromKey('windy_poor');

        self::assertSame(WindBand::Windy, $category?->wind);
        self::assertSame(VisibilityBand::Poor, $category->visibility);
        self::assertNull(WeatherCategory::fromKey('gale_poor'));
        self::assertNull(WeatherCategory::fromKey('windy'));
        self::assertNull(WeatherCategory::fromKey('windy_poor_x'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'windy equals strong' => ['55', '55', '5000'];
        yield 'windy above strong' => ['60', '55', '5000'];
        yield 'not a number' => ['abc', '55', '5000'];
        yield 'empty' => ['', '', ''];
        yield 'zero' => ['0', '55', '5000'];
        yield 'negative' => ['-1', '55', '5000'];
        yield 'poor visibility not a number' => ['40', '55', 'far'];
    }

    #[DataProvider('invalid')]
    public function testInvalidSettingsClassifyNothing(string $windy, string $strong, string $poor): void
    {
        $scheme = new WeatherCategoryScheme($windy, $strong, $poor);

        self::assertFalse($scheme->isValid());
        self::assertNull($scheme->classify(80.0, 100.0));
    }

    public function testANegativeValueIsNotClassified(): void
    {
        self::assertNull(new WeatherCategoryScheme('40', '55', '5000')->classify(-1.0, 100.0));
    }
}
