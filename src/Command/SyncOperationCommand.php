<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\UseCase\RefreshFlightOperations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Run from cron once the feature is enabled. Exits 1 when a direction got no
 * new data; the details go to the operation log.
 */
#[AsCommand(name: 'app:operation:sync', description: 'Fetches and stores today\'s operation status of both directions')]
final class SyncOperationCommand extends Command
{
    public function __construct(private readonly RefreshFlightOperations $refresh)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->refresh->execute();
        if (!$report->enabled) {
            (new SymfonyStyle($input, $output))->note('Operation status is disabled; nothing was fetched.');
        }

        return $report->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }
}
