<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Outlook\WeatherSwitch;
use App\Command\CheckDeployConfigCommand;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\TimetableFreshnessPolicy;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategoryScheme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CheckDeployConfigCommandTest extends TestCase
{
    public function testPassesWhenAllSettingsAreSet(): void
    {
        $tester = new CommandTester(self::command('prod', 'test-secret'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonProdEnvironments(): iterable
    {
        yield 'dev' => ['dev'];
        yield 'test' => ['test'];
    }

    #[DataProvider('nonProdEnvironments')]
    public function testFailsOutsideProd(string $environment): void
    {
        $tester = new CommandTester(self::command($environment, 'test-secret'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('APP_ENV=prod', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function badSettings(): iterable
    {
        yield 'secret empty' => ['', 'to@example.invalid', 'from@example.invalid', 'smtp://u:p@mail.invalid:587', 'APP_SECRET'];
        yield 'secret blank' => ['  ', 'to@example.invalid', 'from@example.invalid', 'smtp://u:p@mail.invalid:587', 'APP_SECRET'];
        yield 'recipient empty' => ['test-secret', '', 'from@example.invalid', 'smtp://u:p@mail.invalid:587', 'CONTACT_RECIPIENT'];
        yield 'recipient blank' => ['test-secret', '  ', 'from@example.invalid', 'smtp://u:p@mail.invalid:587', 'CONTACT_RECIPIENT'];
        yield 'from empty' => ['test-secret', 'to@example.invalid', '', 'smtp://u:p@mail.invalid:587', 'CONTACT_FROM'];
        yield 'dsn empty' => ['test-secret', 'to@example.invalid', 'from@example.invalid', '', 'MAILER_DSN'];
        yield 'dsn null transport' => ['test-secret', 'to@example.invalid', 'from@example.invalid', 'null://null', 'MAILER_DSN'];
        yield 'dsn native transport' => ['test-secret', 'to@example.invalid', 'from@example.invalid', 'native://default', 'MAILER_DSN'];
        yield 'recipient not an address' => ['test-secret', 'a..b@example.invalid', 'from@example.invalid', 'smtp://u:p@mail.invalid:587', 'CONTACT_RECIPIENT'];
        yield 'from not an address' => ['test-secret', 'to@example.invalid', 'not-an-address', 'smtp://u:p@mail.invalid:587', 'CONTACT_FROM'];
        yield 'dsn without host' => ['test-secret', 'to@example.invalid', 'from@example.invalid', 'smtp://', 'MAILER_DSN'];
        yield 'dsn with a raw hash in the password' => ['test-secret', 'to@example.invalid', 'from@example.invalid', 'smtp://u:pa#ss@mail.invalid:587', 'MAILER_DSN'];
        yield 'all empty' => ['', '', '', '', 'APP_SECRET, CONTACT_RECIPIENT, CONTACT_FROM, MAILER_DSN'];
    }

    #[DataProvider('badSettings')]
    public function testFailsAndNamesBadSettings(string $secret, string $recipient, string $from, string $dsn, string $expected): void
    {
        $tester = new CommandTester(self::build('prod', $secret, $recipient, $from, $dsn));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('Unset or invalid settings (empty, placeholder or out of range): '.$expected, $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
    }

    public function testWritesTheErrorToTheOnlyOutputWithoutASeparateErrorStream(): void
    {
        $tester = new CommandTester(self::command('prod', ''));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('APP_SECRET', $tester->getDisplay());
    }

    public function testDoesNotPrintValues(): void
    {
        $tester = new CommandTester(self::build('prod', 'do-not-print-this', '', '', 'smtp://user:do-not-print-this@mail.invalid:587'));
        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertStringNotContainsString('do-not-print-this', $tester->getDisplay().$tester->getErrorOutput());
    }

    public function testOutlookSettingsAreNotCheckedWhileItIsOff(): void
    {
        $tester = new CommandTester(self::build(outlook: '', cancelled: '', lowRate: 'x'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testFailsWhenTheOutlookIsOnWithoutADefinitionOfACancellation(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_CANCELLED_STATUSES', $tester->getErrorOutput());
    }

    public function testFailsWhenTheOutlookIsOnWithAnUnknownStatusInTheDefinition(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled,no_such_status'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_CANCELLED_STATUSES', $tester->getErrorOutput());
    }

    public function testFailsWhenTheOutlookIsOnWithInvalidBoundaries(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', lowRate: '0.9'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_STAGE_LOW_RATE', $tester->getErrorOutput());
    }

    public function testFailsWhenTheOutlookIsOnWithAnInvalidStaleSetting(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', staleAfterDays: ''));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_STALE_AFTER_DAYS', $tester->getErrorOutput());
    }

    public function testOnlyWarnsWhenTheOutlookIsOnWhileOperationStatusIsOff(): void
    {
        // The emergency stop of operation status empties that setting alone; the
        // check runs at start-up, and failing it would stop the whole site.
        $tester = new CommandTester(self::build(outlook: '1', cancelled: 'cancelled'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('Deploy settings OK.', $tester->getDisplay());
        self::assertStringContainsString('OPERATION_STATUS_ENABLED is off: /outlook is hidden', $tester->getErrorOutput());
    }

    public function testAWarningIsShownEvenWhenASettingFails(): void
    {
        // Operation status is off (a warning) and no cancellation is defined (a failure).
        $tester = new CommandTester(self::build(outlook: '1'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_CANCELLED_STATUSES', $tester->getErrorOutput());
        self::assertStringContainsString('OPERATION_STATUS_ENABLED is off: /outlook is hidden', $tester->getErrorOutput());
    }

    public function testWeatherSettingsAreNotCheckedWhileTheWeatherIsOff(): void
    {
        self::assertSame(Command::SUCCESS, new CommandTester(self::build(weather: '', windy: 'x'))->execute([]));
    }

    public function testFailsWhenTheWeatherIsOnWithInvalidThresholds(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', weather: '1', windy: '80'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_WEATHER_GUST_WINDY_KMH', $tester->getErrorOutput());
    }

    public function testFailsWhenTheWeatherIsOnWithAnInvalidMaximumAge(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', weather: '1', weatherMaxAge: '0'));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_WEATHER_MAX_AGE_SECONDS', $tester->getErrorOutput());
    }

    public function testOnlyWarnsWhenTheWeatherIsOnWhileTheOutlookIsOff(): void
    {
        $tester = new CommandTester(self::build(weather: '1'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_WEATHER_ENABLED is on while OUTLOOK_ENABLED is off', $tester->getErrorOutput());
    }

    public function testPassesWhenTheWeatherIsOnAndSet(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', weather: '1'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testAccuracyIsNotCheckedWhileItIsOff(): void
    {
        $tester = new CommandTester(self::build());

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testOnlyWarnsWhenTheAccuracyIsOnWhileItCannotWork(): void
    {
        // The weather is off: nothing is noted, but the container must start.
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', accuracy: '1'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('OUTLOOK_ACCURACY_ENABLED is on while', $tester->getErrorOutput());
        self::assertStringNotContainsString('Unset or invalid', $tester->getErrorOutput());
    }

    public function testNoWarningWhenTheAccuracyIsOnAndCanWork(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled', weather: '1', accuracy: '1'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testPassesWhenTheOutlookIsOnAndSet(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key', outlook: '1', cancelled: 'cancelled'));

        self::assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput(), 'No warning when everything is set.');
    }

    public function testFailsAndNamesInvalidTimetableThresholds(): void
    {
        $tester = new CommandTester(self::build(thresholds: new TimetableFreshnessPolicy('604800', '259200')));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('TIMETABLE_WARN_AFTER_SECONDS / TIMETABLE_SUSPEND_AFTER_SECONDS', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string}> max age, tolerance, key, operation URL, timetable URL, expected name
     */
    public static function badOperationSettings(): iterable
    {
        $operation = 'sqlite:////srv/var/operation/operation.db';
        $timetable = 'sqlite:////srv/var/data/tkn.db';

        yield 'max age not a number' => ['abc', '60', 'test-key', $operation, $timetable, 'OPERATION_MAX_AGE_SECONDS / OPERATION_FUTURE_TOLERANCE_SECONDS'];
        yield 'max age zero' => ['0', '60', 'test-key', $operation, $timetable, 'OPERATION_MAX_AGE_SECONDS / OPERATION_FUTURE_TOLERANCE_SECONDS'];
        yield 'tolerance empty' => ['420', '', 'test-key', $operation, $timetable, 'OPERATION_MAX_AGE_SECONDS / OPERATION_FUTURE_TOLERANCE_SECONDS'];
        yield 'key empty' => ['420', '60', '', $operation, $timetable, 'ODPT_CONSUMER_KEY'];
        yield 'key blank' => ['420', '60', '  ', $operation, $timetable, 'ODPT_CONSUMER_KEY'];
        yield 'same file as the timetable' => ['420', '60', 'test-key', $timetable, $timetable, 'OPERATION_DATABASE_URL'];
        yield 'same file written another way' => ['420', '60', 'test-key', 'sqlite:////srv/var/operation/../data/./tkn.db', $timetable, 'OPERATION_DATABASE_URL'];
        yield 'url empty' => ['420', '60', 'test-key', '', $timetable, 'OPERATION_DATABASE_URL'];
        yield 'url without a file' => ['420', '60', 'test-key', 'sqlite:///', $timetable, 'OPERATION_DATABASE_URL'];
        yield 'url not sqlite' => ['420', '60', 'test-key', 'mysql://u:p@db.invalid/x', $timetable, 'OPERATION_DATABASE_URL'];
        yield 'url in memory' => ['420', '60', 'test-key', 'sqlite:///:memory:', $timetable, 'OPERATION_DATABASE_URL'];
    }

    #[DataProvider('badOperationSettings')]
    public function testFailsAndNamesBadOperationSettingsWhenEnabled(string $maxAge, string $tolerance, string $key, string $operationUrl, string $timetableUrl, string $expected): void
    {
        $tester = new CommandTester(self::build(enabled: '1', maxAge: $maxAge, tolerance: $tolerance, key: $key, operationUrl: $operationUrl, timetableUrl: $timetableUrl));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('(empty, placeholder or out of range): '.$expected, $tester->getErrorOutput());
        self::assertStringNotContainsString('u:p@', $tester->getErrorOutput());
    }

    public function testPassesWithValidOperationSettingsWhenEnabled(): void
    {
        $tester = new CommandTester(self::build(enabled: '1', key: 'test-key'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testOperationSettingsAreNotCheckedWhileDisabled(): void
    {
        $tester = new CommandTester(self::build(enabled: '', maxAge: 'abc', key: '', operationUrl: ''));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    private static function command(string $environment, string $secret): CheckDeployConfigCommand
    {
        return self::build($environment, $secret);
    }

    private static function build(
        string $environment = 'prod',
        string $secret = 'test-secret',
        string $recipient = 'to@example.invalid',
        string $from = 'from@example.invalid',
        string $dsn = 'smtp://u:p@mail.invalid:587',
        ?TimetableFreshnessPolicy $thresholds = null,
        string $enabled = '',
        string $maxAge = '420',
        string $tolerance = '60',
        string $key = '',
        string $operationUrl = 'sqlite:////srv/var/operation/operation.db',
        string $timetableUrl = 'sqlite:////srv/var/data/tkn.db',
        string $outlook = '',
        string $cancelled = '',
        string $lowRate = '0.02',
        string $weather = '',
        string $windy = '40',
        string $weatherMaxAge = '43200',
        string $staleAfterDays = '7',
        string $accuracy = '',
    ): CheckDeployConfigCommand {
        $outlookSwitch = new OutlookSwitch($outlook);
        $operationSwitch = new OperationSwitch($enabled);
        $scale = new OutlookStageScale('200', $lowRate, '0.05');
        $definition = new CancellationDefinition($cancelled);
        $staleness = new CountingStaleness($staleAfterDays);

        return new CheckDeployConfigCommand(
            $environment,
            $secret,
            $recipient,
            $from,
            $dsn,
            $thresholds ?? new TimetableFreshnessPolicy('259200', '604800'),
            $operationSwitch,
            new OperationFreshnessPolicy($maxAge, $tolerance),
            $key,
            $operationUrl,
            $timetableUrl,
            $outlookSwitch,
            $definition,
            $scale,
            new WeatherSwitch($weather),
            new WeatherCategoryScheme($windy, '55', '5000'),
            new WeatherForecastStore(new ArrayAdapter(), new MockClock(), $weatherMaxAge),
            $staleness,
            $accuracy,
            new AccuracySwitch($accuracy, new OutlookVisibility($outlookSwitch, $operationSwitch, $scale, $definition, $staleness), new WeatherSwitch($weather)),
        );
    }
}
