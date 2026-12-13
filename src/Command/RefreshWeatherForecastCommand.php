<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\UseCase\RefreshWeatherForecast;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fetches the weather of the coming days for /outlook (specs/003-weather-outlook
 * FR-004). Run by cron every few hours; the page never asks the weather source
 * itself. Prints counts only.
 */
#[AsCommand(name: 'app:outlook:weather-refresh', description: 'Fetches the weather of the coming days for /outlook')]
final class RefreshWeatherForecastCommand extends Command
{
    public function __construct(
        private readonly RefreshWeatherForecast $refresh,
        private readonly DayWeatherCategorizer $categorizer,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->categorizer->isActive()) {
            $output->writeln('The weather is disabled (OUTLOOK_WEATHER_ENABLED or its thresholds). Nothing was fetched.');

            return Command::SUCCESS;
        }

        $days = $this->refresh->execute();
        if (null === $days) {
            // The reason is in the log (never the answer).
            $output->writeln('The weather could not be fetched or kept (see the log). What was kept before stays.');

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('Kept the weather categories of %d days.', $days));

        return Command::SUCCESS;
    }
}
