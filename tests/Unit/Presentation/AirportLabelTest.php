<?php

declare(strict_types=1);

namespace App\Tests\Unit\Presentation;

use App\Domain\Flight\AirportCode;
use App\Presentation\Twig\FlightBoardExtension;
use PHPUnit\Framework\TestCase;

final class AirportLabelTest extends TestCase
{
    public function testShowsTheNameWithTheCode(): void
    {
        self::assertSame('鹿児島(KOJ)', new FlightBoardExtension()->airportLabel(AirportCode::fromString('KOJ')));
    }

    public function testShowsOnlyTheCodeOfAnAirportWithoutAName(): void
    {
        self::assertSame('ZZZ', new FlightBoardExtension()->airportLabel(AirportCode::fromString('ZZZ')));
    }

    public function testIsEmptyWhenTheSourceNamesNoAirport(): void
    {
        self::assertSame('', new FlightBoardExtension()->airportLabel(null));
    }
}
