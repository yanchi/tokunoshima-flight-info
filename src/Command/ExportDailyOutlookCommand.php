<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Port\OutlookRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Read only, for the operator: the recorded days as CSV on standard output
 * (specs/005-daily-cancellation-record FR-004). It prints results of single
 * days, so it is not for cron or a log.
 */
#[AsCommand(name: 'app:outlook:daily-export', description: 'Prints the recorded days as CSV')]
final class ExportDailyOutlookCommand extends Command
{
    public function __construct(private readonly OutlookRepositoryInterface $repository)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $counts = $this->repository->dailyCounts();
        } catch (\Throwable $e) {
            $output->writeln(\sprintf('The records could not be read (%s).', $e::class));

            return Command::FAILURE;
        }

        $output->writeln('service_date,direction,scheduled_flights,cancelled_flights');
        foreach ($counts as $count) {
            $output->writeln(\sprintf('%s,%s,%d,%d', $count->date->toString(), $count->direction->value, $count->scheduledFlights, $count->cancelledFlights));
        }

        return Command::SUCCESS;
    }
}
