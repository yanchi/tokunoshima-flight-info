<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\UseCase\PruneFlightOperations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes operation status that is not of today (JST), also while the feature
 * is disabled. The days that are over are counted for the cancellation
 * outlook first, inside PruneFlightOperations (specs/002-cancellation-outlook);
 * the exit code does not depend on that (FR-014).
 */
#[AsCommand(name: 'app:operation:prune', description: 'Deletes stored operation status of past days')]
final class PruneOperationCommand extends Command
{
    public function __construct(private readonly PruneFlightOperations $prune)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->prune->execute() ? Command::SUCCESS : Command::FAILURE;
    }
}
