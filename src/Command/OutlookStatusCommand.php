<?php

declare(strict_types=1);

namespace App\Command;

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
 */
#[AsCommand(name: 'app:outlook:status', description: 'Shows the state of the cancellation counts')]
final class OutlookStatusCommand extends Command
{
    public function __construct(
        private readonly OutlookSwitch $switch,
        private readonly CancellationDefinition $definition,
        private readonly OutlookRepositoryInterface $repository,
        private readonly DailyRecordSwitch $dailyRecord,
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

        return Command::SUCCESS;
    }
}
