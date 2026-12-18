<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\DTO\AccuracyCount;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\DailyRecordSwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Outlook\CancellationDefinition;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Read only. Shows whether the cancellation counts are on and what has been
 * counted. It prints no flight, no status and no result of a single day.
 * The accuracy part (specs/004) prints the number of stage notes, never a
 * note, and months of counts that can be one or two days: the operator's
 * terminal only, not a log.
 */
#[AsCommand(name: 'app:outlook:status', description: 'Shows the state of the cancellation counts')]
final class OutlookStatusCommand extends Command
{
    public function __construct(
        private readonly OutlookSwitch $switch,
        private readonly CancellationDefinition $definition,
        private readonly OutlookRepositoryInterface $repository,
        private readonly DailyRecordSwitch $dailyRecord,
        private readonly AccuracySwitch $accuracy,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $progress = $this->repository->progress();
            $counts = $this->repository->monthlyCounts();
            $recordedDays = \count(array_unique(array_map(static fn ($count): string => $count->date->toString(), $this->repository->dailyCounts())));
        } catch (\Throwable $e) {
            $io->error(\sprintf('The counts could not be read (%s).', $e::class));

            return Command::FAILURE;
        }

        $io->definitionList(
            ['Enabled' => $this->switch->isEnabled() ? 'yes' : 'no'],
            ['Cancellation defined' => $this->definition->isInvalid() ? 'no (the setting has an unknown value)' : ($this->definition->isEmpty() ? 'no (nothing is counted)' : 'yes')],
            ['Last counted day' => $progress->lastCountedDate?->toString() ?? '-'],
            ['Counting started on' => $progress->startedOn?->toString() ?? '-'],
            ['Daily record' => $this->dailyRecord->isEnabled() ? 'yes' : 'no'],
            ['Days recorded' => (string) $recordedDays],
        );
        $io->table(
            ['Month', 'Direction', 'Counted days', 'Scheduled', 'Cancelled'],
            array_map(
                static fn ($count): array => [\sprintf('%04d-%02d', $count->year, $count->month), $count->direction->value, $count->countedDays, $count->scheduledFlights, $count->cancelledFlights],
                $counts,
            ),
        );

        $this->showAccuracy($io);

        return Command::SUCCESS;
    }

    /**
     * Only while the record is on, or while counts of it are still kept (it
     * may have been switched off). A failure to read it never hides the rest.
     */
    private function showAccuracy(SymfonyStyle $io): void
    {
        $enabled = $this->accuracy->isEnabled();

        try {
            $notes = $this->repository->stageNoteCount();
            $counts = $this->repository->accuracyCounts();
        } catch (\Throwable $e) {
            $io->error(\sprintf('The accuracy record could not be read (%s).', $e::class));

            return;
        }
        if (!$enabled && [] === $counts && 0 === $notes) {
            return;
        }

        $io->definitionList(
            ['Accuracy record' => $enabled ? 'yes' : 'no'],
            ['Stage notes waiting' => (string) $notes],
        );
        $io->table(
            ['Settings', 'Month', 'Direction', 'Stage', 'Counted days', 'Scheduled', 'Cancelled', 'Cancel rate'],
            array_map(
                static fn (AccuracyCount $count): array => [self::settings($count), \sprintf('%04d-%02d', $count->year, $count->month), $count->direction->value, $count->stage->value, $count->countedDays, $count->scheduledFlights, $count->cancelledFlights, self::rate($count->cancelledFlights, $count->scheduledFlights)],
                $counts,
            ),
        );

        // All months together, for each settings, direction and stage: the
        // judgement looks at the flights of a stage over months (spec).
        /** @var array<string, array{string, string, string, int, int, int}> $totals */
        $totals = [];
        foreach ($counts as $count) {
            $key = \sprintf('%s|%s|%s', self::settings($count), $count->direction->value, $count->stage->value);
            $before = $totals[$key] ?? [self::settings($count), $count->direction->value, $count->stage->value, 0, 0, 0];
            $totals[$key] = [$before[0], $before[1], $before[2], $before[3] + $count->countedDays, $before[4] + $count->scheduledFlights, $before[5] + $count->cancelledFlights];
        }
        ksort($totals);
        $io->section('Total');
        $io->table(
            ['Settings', 'Direction', 'Stage', 'Counted days', 'Scheduled', 'Cancelled', 'Cancel rate'],
            array_map(static fn (array $t): array => [$t[0], $t[1], $t[2], $t[3], $t[4], $t[5], self::rate($t[5], $t[4])], array_values($totals)),
        );
    }

    private static function settings(AccuracyCount $count): string
    {
        return \sprintf('%s / %s', $count->scheme, $count->scale);
    }

    private static function rate(int $cancelled, int $scheduled): string
    {
        return 0 === $scheduled ? '-' : \sprintf('%.1f%%', $cancelled / $scheduled * 100);
    }
}
