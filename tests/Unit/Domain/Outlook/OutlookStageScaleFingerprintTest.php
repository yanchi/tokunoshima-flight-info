<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Outlook;

use App\Domain\Outlook\OutlookStageScale;
use PHPUnit\Framework\TestCase;

final class OutlookStageScaleFingerprintTest extends TestCase
{
    public function testTheSameNumbersWrittenDifferentlyGiveTheSameFingerprint(): void
    {
        self::assertSame(
            (new OutlookStageScale('30', '0.05', '0.2'))->fingerprint(),
            (new OutlookStageScale('30', '0.050', '0.20'))->fingerprint(),
        );
        self::assertSame('0.05-0.2', (new OutlookStageScale('30', '0.05', '0.2'))->fingerprint());
    }

    public function testDifferentBoundariesGiveDifferentFingerprints(): void
    {
        $base = (new OutlookStageScale('30', '0.05', '0.2'))->fingerprint();

        self::assertNotSame($base, (new OutlookStageScale('30', '0.04', '0.2'))->fingerprint());
        self::assertNotSame($base, (new OutlookStageScale('30', '0.05', '0.3'))->fingerprint());
    }

    public function testTheMinimumNumberOfFlightsIsNotPartOfIt(): void
    {
        self::assertSame(
            (new OutlookStageScale('30', '0.05', '0.2'))->fingerprint(),
            (new OutlookStageScale('90', '0.05', '0.2'))->fingerprint(),
        );
    }

    public function testInvalidSettingsGiveNull(): void
    {
        self::assertNull((new OutlookStageScale('30', '0.2', '0.05'))->fingerprint());
        self::assertNull((new OutlookStageScale('0', '0.05', '0.2'))->fingerprint());
        self::assertNull((new OutlookStageScale('x', 'y', 'z'))->fingerprint());
    }
}
