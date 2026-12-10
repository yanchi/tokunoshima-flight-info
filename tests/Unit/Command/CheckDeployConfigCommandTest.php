<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Application\Operation\OperationSwitch;
use App\Command\CheckDeployConfigCommand;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\TimetableFreshnessPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
    ): CheckDeployConfigCommand {
        return new CheckDeployConfigCommand(
            $environment,
            $secret,
            $recipient,
            $from,
            $dsn,
            $thresholds ?? new TimetableFreshnessPolicy('259200', '604800'),
            new OperationSwitch($enabled),
            new OperationFreshnessPolicy($maxAge, $tolerance),
            $key,
            $operationUrl,
            $timetableUrl,
        );
    }
}
