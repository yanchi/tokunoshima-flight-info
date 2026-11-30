<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Flight;

use App\Domain\Flight\OperationFreshnessPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationFreshnessPolicyTest extends TestCase
{
    private const GENERATED = '2026-11-16T08:00:00+09:00';

    public function testExpiresAtTheSourceLimitWhenItIsEarlier(): void
    {
        $expiresAt = self::policy()->expiresAt(self::at(self::GENERATED), self::at('2026-11-16T08:05:00+09:00'));

        self::assertEquals(self::at('2026-11-16T08:05:00+09:00'), $expiresAt);
    }

    public function testExpiresAtTheMaximumAgeWhenItIsEarlier(): void
    {
        $expiresAt = self::policy()->expiresAt(self::at(self::GENERATED), self::at('2026-11-16T09:00:00+09:00'));

        self::assertEquals(self::at('2026-11-16T08:07:00+09:00'), $expiresAt);
    }

    public function testTheExpiryInstantIsStillUsable(): void
    {
        $generated = self::at(self::GENERATED);
        $valid = self::at('2026-11-16T08:05:00+09:00');

        self::assertTrue(self::policy()->isUsable($generated, $valid, self::at('2026-11-16T08:05:00+09:00')));
        self::assertFalse(self::policy()->isUsable($generated, $valid, self::at('2026-11-16T08:05:00.000001+09:00')));
    }

    public function testAllowsASmallClockDifferenceOnly(): void
    {
        $generated = self::at(self::GENERATED);
        $valid = self::at('2026-11-16T08:07:00+09:00');

        self::assertTrue(self::policy()->isUsable($generated, $valid, self::at('2026-11-16T07:59:00+09:00')));
        self::assertFalse(self::policy()->isUsable($generated, $valid, self::at('2026-11-16T07:58:59+09:00')));
    }

    public function testZeroToleranceIsAccepted(): void
    {
        $policy = new OperationFreshnessPolicy('420', '0');

        self::assertTrue($policy->isValid());
        self::assertTrue($policy->isFutureDated(self::at('2026-11-16T08:00:01+09:00'), self::at(self::GENERATED)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'unset age' => ['', '60'];
        yield 'zero age' => ['0', '60'];
        yield 'negative age' => ['-1', '60'];
        yield 'text age' => ['7m', '60'];
        yield 'newline' => ["420\n", '60'];
        yield 'overflow' => ['99999999999999999999', '60'];
        yield 'unset tolerance' => ['420', ''];
        yield 'negative tolerance' => ['420', '-1'];
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsMakeNothingUsable(string $maxAge, string $tolerance): void
    {
        $policy = new OperationFreshnessPolicy($maxAge, $tolerance);
        $generated = self::at(self::GENERATED);

        self::assertFalse($policy->isValid());
        self::assertNull($policy->expiresAt($generated, $generated));
        self::assertTrue($policy->isFutureDated($generated, $generated));
        self::assertFalse($policy->isUsable($generated, self::at('2026-11-16T08:07:00+09:00'), $generated));
    }

    private static function policy(): OperationFreshnessPolicy
    {
        return new OperationFreshnessPolicy('420', '60');
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time);
    }
}
