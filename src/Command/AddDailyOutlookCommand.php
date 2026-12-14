<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\DTO\DayOutcome;
use App\Application\Outlook\DailyRecordSwitch;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Records, by hand, a day that was counted before the daily record was on
 * (specs/005-daily-cancellation-record). Only days between the first and the
 * last counted day, and never over an existing record.
 */
#[AsCommand(name: 'app:outlook:daily-add', description: 'Records the numbers of one already counted day')]
final class AddDailyOutlookCommand extends Command
{
    public function __construct(
        private readonly DailyRecordSwitch $switch,
        private readonly OutlookRepositoryInterface $repository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('date', InputArgument::REQUIRED, 'The day, YYYY-MM-DD (JST)')
            ->addOption('departure', null, InputOption::VALUE_REQUIRED, 'scheduled:cancelled')
            ->addOption('arrival', null, InputOption::VALUE_REQUIRED, 'scheduled:cancelled');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->switch->isEnabled()) {
            $io->error('The daily record is off (OUTLOOK_ENABLED and OUTLOOK_DAILY_RECORD_ENABLED): nothing is recorded.');

            return Command::FAILURE;
        }

        $date = $input->getArgument('date');
        try {
            $day = ServiceDate::fromString(\is_string($date) ? $date : '');
        } catch (\InvalidArgumentException) {
            $io->error('The date must be YYYY-MM-DD.');

            return Command::INVALID;
        }

        $outcomes = [];
        foreach (Direction::cases() as $direction) {
            $value = $input->getOption($direction->value);
            if (null === $value) {
                continue;
            }
            if (!\is_string($value) || 1 !== preg_match('/\A(\d{1,3}):(\d{1,3})\z/', $value, $matches) || (int) $matches[1] < 1 || (int) $matches[2] > (int) $matches[1]) {
                $io->error(\sprintf('--%s must be scheduled:cancelled, with at least one scheduled and no more cancelled than scheduled.', $direction->value));

                return Command::INVALID;
            }
            $outcomes[] = new DayOutcome($direction, (int) $matches[1], (int) $matches[2]);
        }
        if ([] === $outcomes) {
            $io->error('Give --departure, --arrival or both.');

            return Command::INVALID;
        }

        try {
            $progress = $this->repository->progress();
            if (null === $progress->startedOn || null === $progress->lastCountedDate
                || $day->compareTo($progress->startedOn) < 0 || $day->compareTo($progress->lastCountedDate) > 0) {
                $io->error('Only a day between the first and the last counted day can be recorded.');

                return Command::FAILURE;
            }
            if (!$this->repository->addDailyRecord($day, $outcomes)) {
                $io->error('That day has a record already: nothing is changed.');

                return Command::FAILURE;
            }
        } catch (\Throwable $e) {
            $io->error(\sprintf('The day could not be recorded (%s).', $e::class));

            return Command::FAILURE;
        }

        $io->success('Recorded.');

        return Command::SUCCESS;
    }
}
