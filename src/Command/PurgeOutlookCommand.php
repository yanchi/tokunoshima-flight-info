<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Purge\OutlookSpaceNotReclaimed;
use App\Application\UseCase\PurgeOutlook;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes every stored cancellation count and both dates, also while the
 * feature is off (specs/002-cancellation-outlook FR-009). Safe to run again.
 */
#[AsCommand(name: 'app:outlook:purge', description: 'Deletes every stored cancellation count')]
final class PurgeOutlookCommand extends Command
{
    public function __construct(private readonly PurgeOutlook $purgeOutlook)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('weather-only', null, InputOption::VALUE_NONE, 'Deletes only the counts by weather category, the accuracy counts and the stage notes; the monthly counts stay');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $deleted = $this->purgeOutlook->execute(true === $input->getOption('weather-only'));
        } catch (OutlookSpaceNotReclaimed $e) {
            // The rows are gone: do not say they are not.
            self::listDeleted($io, $e->deletedRows);
            $io->error(\sprintf('The counts are deleted, but the database file may still hold their bytes (%s). Run again to rewrite it.', get_debug_type($e->getPrevious())));

            return Command::FAILURE;
        } catch (\Throwable $e) {
            // The class only: a driver message may quote values.
            $io->error(\sprintf('The cancellation counts could not be deleted (%s). Run again.', $e::class));

            return Command::FAILURE;
        }

        self::listDeleted($io, $deleted);
        $io->success(true === $input->getOption('weather-only') ? 'The counts by weather category, the accuracy counts and the stage notes are deleted.' : 'The cancellation counts are deleted.');

        return Command::SUCCESS;
    }

    /**
     * @param array<string, int> $deleted
     */
    private static function listDeleted(SymfonyStyle $io, array $deleted): void
    {
        $io->definitionList(...array_map(
            static fn (string $table, int $rows): array => [$table => \sprintf('%d rows deleted', $rows)],
            array_keys($deleted),
            $deleted,
        ));
    }
}
