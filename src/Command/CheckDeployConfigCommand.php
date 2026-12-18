<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Contact\MailAddress;
use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Outlook\WeatherSwitch;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\TimetableFreshnessPolicy;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategoryScheme;
use App\Infrastructure\Contact\MailerDsnCheck;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * Run before every production deploy. Fails while a setting required for
 * public release is empty or still a placeholder, e.g. the contact form
 * settings (the ODPT developer guideline 3.1(3) requires a contact). Prints
 * variable names only, never their values.
 */
#[AsCommand(name: 'app:check-deploy-config', description: 'Fails if a setting required for public release is empty or a placeholder')]
final class CheckDeployConfigCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire(env: 'APP_SECRET')]
        private readonly string $appSecret,
        #[Autowire(env: 'CONTACT_RECIPIENT')]
        private readonly string $contactRecipient,
        #[Autowire(env: 'CONTACT_FROM')]
        private readonly string $contactFrom,
        #[Autowire(env: 'MAILER_DSN')]
        private readonly string $mailerDsn,
        private readonly TimetableFreshnessPolicy $timetableFreshnessPolicy,
        private readonly OperationSwitch $operationSwitch,
        private readonly OperationFreshnessPolicy $operationFreshnessPolicy,
        #[Autowire(env: 'ODPT_CONSUMER_KEY')]
        private readonly string $odptConsumerKey,
        #[Autowire(env: 'resolve:OPERATION_DATABASE_URL')]
        private readonly string $operationDatabaseUrl,
        #[Autowire(env: 'resolve:DATABASE_URL')]
        private readonly string $databaseUrl,
        private readonly OutlookSwitch $outlookSwitch,
        private readonly CancellationDefinition $cancellationDefinition,
        private readonly OutlookStageScale $outlookStageScale,
        private readonly WeatherSwitch $weatherSwitch,
        private readonly WeatherCategoryScheme $weatherScheme,
        private readonly WeatherForecastStore $weatherStore,
        private readonly CountingStaleness $countingStaleness,
        #[Autowire(env: 'OUTLOOK_ACCURACY_ENABLED')]
        private readonly string $accuracyEnabled,
        private readonly AccuracySwitch $accuracySwitch,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        // Other environments load committed values (e.g. APP_SECRET in .env.dev),
        // which would let the check pass without the production settings.
        if ('prod' !== $this->environment) {
            $errorOutput->writeln(\sprintf('<error>Run with APP_ENV=prod (current: %s).</error>', $this->environment));

            return Command::FAILURE;
        }

        $missing = [];
        $warnings = [];
        if ('' === trim($this->appSecret)) {
            $missing[] = 'APP_SECRET';
        }
        if (!MailAddress::isValid($this->contactRecipient) || '' === trim($this->contactRecipient)) {
            $missing[] = 'CONTACT_RECIPIENT';
        }
        if (!MailAddress::isValid($this->contactFrom) || '' === trim($this->contactFrom)) {
            $missing[] = 'CONTACT_FROM';
        }
        if (!MailerDsnCheck::isWellFormed($this->mailerDsn) || !MailerDsnCheck::delivers($this->mailerDsn)) {
            $missing[] = 'MAILER_DSN';
        }

        // Checked at run time as well; this only catches it earlier (§7 step 7).
        if (!$this->timetableFreshnessPolicy->isValid()) {
            $missing[] = 'TIMETABLE_WARN_AFTER_SECONDS / TIMETABLE_SUSPEND_AFTER_SECONDS';
        }

        // Only while it is switched on: the settings are unused otherwise.
        if ($this->operationSwitch->isEnabled()) {
            if (!$this->operationFreshnessPolicy->isValid()) {
                $missing[] = 'OPERATION_MAX_AGE_SECONDS / OPERATION_FUTURE_TOLERANCE_SECONDS';
            }
            if ('' === trim($this->odptConsumerKey)) {
                $missing[] = 'ODPT_CONSUMER_KEY';
            }
            // A file of its own: the timetable's file is backed up, and a past
            // day must not stay in a backup (FR-020). Only the same file is
            // refused here; compose.prod.yml fixes the path outside the volume.
            $operationFile = self::sqliteFile($this->operationDatabaseUrl);
            if (null === $operationFile || $operationFile === self::sqliteFile($this->databaseUrl)) {
                $missing[] = 'OPERATION_DATABASE_URL';
            }
        }

        // Switched on with nothing defined would count nothing while the page
        // is shown, which reads as "no cancellations" (specs/002 FR-004).
        if ($this->outlookSwitch->isEnabled()) {
            // The same conditions as OutlookVisibility: otherwise the page is
            // hidden (or nothing is counted) while the feature reads as on.
            // Operation status being off is only a warning: the emergency stop
            // of operation status (docs/deploy.md) empties that setting alone,
            // and a failure here would stop the container, and the timetable
            // with it. /outlook is hidden by OutlookVisibility meanwhile.
            if (!$this->operationSwitch->isEnabled()) {
                $warnings[] = 'OUTLOOK_ENABLED is on while OPERATION_STATUS_ENABLED is off: /outlook is hidden';
            }
            if ($this->cancellationDefinition->isEmpty()) {
                $missing[] = 'OUTLOOK_CANCELLED_STATUSES';
            }
            if (!$this->outlookStageScale->isValid()) {
                $missing[] = 'OUTLOOK_MIN_FLIGHTS / OUTLOOK_STAGE_LOW_RATE / OUTLOOK_STAGE_HIGH_RATE';
            }
            if (!$this->countingStaleness->isValid()) {
                $missing[] = 'OUTLOOK_STALE_AFTER_DAYS';
            }
        }

        // Weather counts cannot be rebuilt, so a wrong threshold must not start them.
        if ($this->weatherSwitch->isEnabled()) {
            if (!$this->weatherScheme->isValid()) {
                $missing[] = 'OUTLOOK_WEATHER_GUST_WINDY_KMH / OUTLOOK_WEATHER_GUST_STRONG_KMH / OUTLOOK_WEATHER_VISIBILITY_POOR_M';
            }
            if (!$this->weatherStore->isValid()) {
                $missing[] = 'OUTLOOK_WEATHER_MAX_AGE_SECONDS';
            }
            if (!$this->outlookSwitch->isEnabled()) {
                $warnings[] = 'OUTLOOK_WEATHER_ENABLED is on while OUTLOOK_ENABLED is off: nothing is counted and nothing is shown';
            }
        }

        // Only a warning: with no stage to keep the record just stays idle, and
        // a failure here would stop the container, and the timetable with it.
        if ('1' === $this->accuracyEnabled && !$this->accuracySwitch->isEnabled()) {
            $warnings[] = 'OUTLOOK_ACCURACY_ENABLED is on while /outlook is hidden or the weather is off: the accuracy is not recorded';
        }

        foreach ($warnings as $warning) {
            $errorOutput->writeln(\sprintf('<comment>Warning: %s</comment>', $warning));
        }

        if ([] !== $missing) {
            $errorOutput->writeln(\sprintf('<error>Unset or invalid settings (empty, placeholder or out of range): %s</error>', implode(', ', $missing)));

            return Command::FAILURE;
        }

        $output->writeln('Deploy settings OK.');

        return Command::SUCCESS;
    }

    /**
     * @return ?string the file of a SQLite URL, without "." and ".." parts;
     *                 null when the URL names no SQLite file
     */
    private static function sqliteFile(string $url): ?string
    {
        try {
            $params = new DsnParser(['sqlite' => 'pdo_sqlite'])->parse($url);
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }
        $path = $params['path'] ?? '';
        if ('pdo_sqlite' !== ($params['driver'] ?? null) || '' === $path || ':memory:' === $path) {
            return null;
        }

        $real = realpath($path);

        return false !== $real ? $real : Path::canonicalize($path);
    }
}
