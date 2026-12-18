<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Application\DTO\AccuracyCount;
use App\Application\DTO\StageNote;
use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\DailyRecordSwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Outlook\WeatherSwitch;
use App\Command\OutlookStatusCommand;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Tests\Support\InMemoryOutlookRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * TEST ONLY numbers (specs/004-outlook-accuracy, contracts/commands.md).
 */
final class OutlookStatusCommandAccuracyTest extends TestCase
{
    private InMemoryOutlookRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutlookRepository();
    }

    public function testNothingOfTheAccuracyIsShownWhileItIsOffAndEmpty(): void
    {
        $display = $this->display('');

        self::assertStringNotContainsString('Accuracy record', $display);
        self::assertStringNotContainsString('Stage notes waiting', $display);
        self::assertStringContainsString('Daily record', $display);
    }

    public function testShowsTheStateAndTheNumberOfNotesWhenEnabled(): void
    {
        $this->note('2026-12-15', Direction::Departure);
        $this->note('2026-12-15', Direction::Arrival);

        $display = $this->display('1');

        self::assertMatchesRegularExpression('/Accuracy record\s+yes/', $display);
        self::assertMatchesRegularExpression('/Stage notes waiting\s+2/', $display);
        // Only the number: neither a date nor a stage of a note.
        self::assertStringNotContainsString('2026-12-15', $display);
    }

    public function testShowsTheCountsOfAnEmptiedFeatureToo(): void
    {
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 2, Direction::Departure, OutlookStage::Few, 84, 1, 12);

        $display = $this->display('');

        self::assertMatchesRegularExpression('/Accuracy record\s+no/', $display);
        self::assertStringContainsString('2027-02', $display);
    }

    public function testShowsEachMonthWithItsCancelRate(): void
    {
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 2, Direction::Departure, OutlookStage::Few, 84, 1, 12);
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 2, Direction::Departure, OutlookStage::Many, 50, 10, 7);

        $display = $this->display('1');

        self::assertMatchesRegularExpression('/2027-02\s+departure\s+few\s+12\s+84\s+1\s+1\.2%/', $display);
        self::assertMatchesRegularExpression('/2027-02\s+departure\s+many\s+7\s+50\s+10\s+20\.0%/', $display);
    }

    public function testTotalsOfAllMonthsAreShownPerDirectionStageAndSettings(): void
    {
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 2, Direction::Departure, OutlookStage::Few, 80, 1, 10);
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 3, Direction::Departure, OutlookStage::Few, 20, 1, 3);

        $display = $this->display('1');

        self::assertMatchesRegularExpression('/Total/', $display);
        self::assertMatchesRegularExpression('/40-55-5000 \/ 0\.02-0\.05\s+departure\s+few\s+13\s+100\s+2\s+2\.0%/', $display);
    }

    public function testRowsOfOtherBoundariesAreOtherRows(): void
    {
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.02-0.05', 2027, 2, Direction::Departure, OutlookStage::Few, 80, 1, 10);
        $this->repository->accuracy[] = new AccuracyCount('40-55-5000', '0.03-0.06', 2027, 2, Direction::Departure, OutlookStage::Few, 70, 2, 9);

        $display = $this->display('1');

        self::assertStringContainsString('0.02-0.05', $display);
        self::assertStringContainsString('0.03-0.06', $display);
        self::assertDoesNotMatchRegularExpression('/\s150\s/', $display, 'The two settings are not added together.');
    }

    public function testAnUnreadableAccuracyDoesNotHideTheExistingOutput(): void
    {
        $this->repository->failAccuracyRead = true;

        $tester = new CommandTester($this->command('1'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Last counted day', $tester->getDisplay());
        self::assertStringContainsString('could not be read', $tester->getDisplay());
    }

    private function display(string $accuracy): string
    {
        $tester = new CommandTester($this->command($accuracy));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        return $tester->getDisplay();
    }

    private function command(string $accuracy): OutlookStatusCommand
    {
        $scale = new OutlookStageScale('200', '0.02', '0.05');
        $outlook = new OutlookSwitch('1');
        $definition = new CancellationDefinition('cancelled');
        $visibility = new OutlookVisibility($outlook, new OperationSwitch('1'), $scale, $definition, new CountingStaleness('7'));

        return new OutlookStatusCommand($outlook, $definition, $this->repository, new DailyRecordSwitch('', $outlook), new AccuracySwitch($accuracy, $visibility, new WeatherSwitch('1')));
    }

    private function note(string $day, Direction $direction): void
    {
        $this->repository->saveStageNote(new StageNote(ServiceDate::fromString($day), $direction, OutlookStage::Some, '40-55-5000', '0.02-0.05'));
    }
}
