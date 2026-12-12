<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Application\Port\OutlookRepositoryInterface;
use App\Application\Purge\OutlookSpaceNotReclaimed;
use App\Application\UseCase\PurgeOutlook;
use App\Command\PurgeOutlookCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgeOutlookCommandTest extends TestCase
{
    public function testSaysTheRowsAreDeletedWhenOnlyTheRewriteFailed(): void
    {
        $repository = $this->createStub(OutlookRepositoryInterface::class);
        $repository->method('purgeAll')->willThrowException(new OutlookSpaceNotReclaimed(['outlook_monthly_count' => 3, 'outlook_state' => 1], new \RuntimeException('ZZ1001 テスト用の失敗')));
        $tester = new CommandTester(new PurgeOutlookCommand(new PurgeOutlook($repository)));

        self::assertSame(Command::FAILURE, $tester->execute([]));

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        self::assertStringContainsString('3 rows deleted', $display);
        self::assertStringContainsString('counts are deleted, but the database file may still hold their bytes', $display);
        self::assertStringContainsString('RuntimeException', $display);
        self::assertStringNotContainsString('could not be deleted', $display);
        self::assertStringNotContainsString('ZZ1001', $display);
    }

    public function testSaysNothingWasDeletedWhenTheDeletionFailed(): void
    {
        $repository = $this->createStub(OutlookRepositoryInterface::class);
        $repository->method('purgeAll')->willThrowException(new \RuntimeException('ZZ1001 テスト用の失敗'));
        $tester = new CommandTester(new PurgeOutlookCommand(new PurgeOutlook($repository)));

        self::assertSame(Command::FAILURE, $tester->execute([]));

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        self::assertStringContainsString('could not be deleted', $display);
        self::assertStringNotContainsString('ZZ1001', $display);
    }

    public function testSaysTheWeatherRowsAreDeletedWhenOnlyTheRewriteFailed(): void
    {
        $repository = $this->createStub(OutlookRepositoryInterface::class);
        $repository->method('purgeWeather')->willThrowException(new OutlookSpaceNotReclaimed(['outlook_weather_count' => 2], new \RuntimeException('ZZ1001 テスト用の失敗')));
        $tester = new CommandTester(new PurgeOutlookCommand(new PurgeOutlook($repository)));

        self::assertSame(Command::FAILURE, $tester->execute(['--weather-only' => true]));

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        self::assertStringContainsString('2 rows deleted', $display);
        self::assertStringNotContainsString('ZZ1001', $display);
    }

    public function testTheWeatherOptionDeletesOnlyTheWeatherCounts(): void
    {
        $repository = $this->createMock(OutlookRepositoryInterface::class);
        $repository->expects(self::once())->method('purgeWeather')->willReturn(['outlook_weather_count' => 4]);
        $repository->expects(self::never())->method('purgeAll');
        $tester = new CommandTester(new PurgeOutlookCommand(new PurgeOutlook($repository)));

        self::assertSame(Command::SUCCESS, $tester->execute(['--weather-only' => true]));

        self::assertStringContainsString('4 rows deleted', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }
}
