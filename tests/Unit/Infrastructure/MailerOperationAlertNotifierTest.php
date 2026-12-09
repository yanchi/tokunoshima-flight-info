<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure;

use App\Application\DTO\OperationAlert;
use App\Application\Port\OperationAlertNotSent;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Infrastructure\Notification\MailerOperationAlertNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Test-only addresses.
 */
final class MailerOperationAlertNotifierTest extends TestCase
{
    private const DELIVERING_DSN = 'smtp://u:p@mail.invalid:587';

    public function testIsConfiguredOnlyWithBothAddresses(): void
    {
        self::assertTrue($this->notifier()->isConfigured());
        self::assertFalse($this->notifier(recipient: '')->isConfigured());
        self::assertFalse($this->notifier(from: ' ')->isConfigured());
        self::assertFalse($this->notifier(recipient: 'not-an-address')->isConfigured());
    }

    public function testInProductionANonDeliveringDsnIsNotConfigured(): void
    {
        self::assertFalse($this->notifier(dsn: 'null://null', environment: 'prod')->isConfigured());
        self::assertTrue($this->notifier(dsn: self::DELIVERING_DSN, environment: 'prod')->isConfigured());
        self::assertTrue($this->notifier(dsn: 'null://null', environment: 'test')->isConfigured());
    }

    public function testRefusesToSendWhenNotConfigured(): void
    {
        $this->expectException(OperationAlertNotSent::class);
        $this->notifier(recipient: '', from: '')->notify($this->alert());
    }

    public function testTheMailHasCountsInTheSitesWordingAndNoFlightData(): void
    {
        $mailer = new AlertRecordingMailer();

        $this->notifier(mailer: $mailer)->notify($this->alert(['cancelled' => 2, 'destination_changed' => 1, 'unrecognised' => 1]));

        self::assertInstanceOf(Email::class, $mailer->sent);
        $body = (string) $mailer->sent->getTextBody();
        self::assertSame('【徳之島空港 運航情報】運航状況の通知', $mailer->sent->getSubject());
        self::assertStringContainsString('日付（日本時間）：2026-11-20', $body);
        self::assertStringContainsString('方向：到着', $body);
        self::assertStringContainsString('確認した日時（日本時間）：2026-11-20 00:30', $body);
        self::assertStringContainsString('欠航：2件', $body);
        self::assertStringContainsString('到着地変更：1件', $body);
        self::assertStringContainsString('状況不明（提供元の値を表示できない）：1件', $body);
        self::assertStringContainsString('便名・時刻・自由記述は、このメールに載せていません。', $body);
        // The airline's name is not written on this site's pages, and the
        // mail follows the same rule.
        foreach (['日本航空', 'JAL', 'ZZ1001', 'テスト用の自由記述'] as $content) {
            self::assertStringNotContainsString($content, $body);
        }
    }

    public function testTheOtherWordingsAndOneLinePerWording(): void
    {
        $mailer = new AlertRecordingMailer();

        $this->notifier(mailer: $mailer)->notify($this->alert([
            'postponed_tomorrow' => 1,
            'indefinite' => 2,
            'other' => 1,
            'diverted' => 1,
            'destination_changed' => 1,
        ]));

        self::assertInstanceOf(Email::class, $mailer->sent);
        $body = (string) $mailer->sent->getTextBody();
        self::assertStringContainsString('翌日に運航：1件', $body);
        self::assertStringContainsString('時刻未定：2件', $body);
        self::assertStringContainsString('その他：1件', $body);
        // Two statuses with the same wording are added up.
        self::assertStringContainsString('到着地変更：2件', $body);
        self::assertSame(1, substr_count($body, '到着地変更'));
    }

    public function testTransportFailureBecomesNotSentAndTheLogHasNoAddressOrSecret(): void
    {
        $logger = new AlertMemoryLogger();
        $mailer = new AlertRecordingMailer(new TransportException('connect to smtp://user:secret-password@mail.invalid failed'));

        try {
            $this->notifier(mailer: $mailer, logger: $logger)->notify($this->alert());
            self::fail('Expected OperationAlertNotSent.');
        } catch (OperationAlertNotSent) {
        }

        $logged = json_encode($logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertCount(1, $logger->records);
        self::assertStringNotContainsString('secret-password', $logged);
        self::assertStringNotContainsString('to@example.test', $logged);
        self::assertStringNotContainsString('from@example.test', $logged);
    }

    public function testAnAddressTheMailerRefusesBecomesNotSentAndIsNotLogged(): void
    {
        $logger = new AlertMemoryLogger();

        try {
            $this->notifier(recipient: 'a..b@example.test', logger: $logger)->notify($this->alert());
            self::fail('Expected OperationAlertNotSent.');
        } catch (OperationAlertNotSent) {
        }

        self::assertStringNotContainsString('a..b@example.test', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, int> $counts
     */
    private function alert(array $counts = ['cancelled' => 1]): OperationAlert
    {
        return new OperationAlert(
            ServiceDate::fromString('2026-11-20'),
            Direction::Arrival,
            new \DateTimeImmutable('2026-11-19T15:30:00Z'),
            $counts,
        );
    }

    private function notifier(
        string $recipient = 'to@example.test',
        string $from = 'from@example.test',
        string $dsn = self::DELIVERING_DSN,
        string $environment = 'test',
        ?AlertRecordingMailer $mailer = null,
        ?AlertMemoryLogger $logger = null,
    ): MailerOperationAlertNotifier {
        return new MailerOperationAlertNotifier($mailer ?? new AlertRecordingMailer(), $logger ?? new AlertMemoryLogger(), $recipient, $from, $dsn, $environment);
    }
}

final class AlertRecordingMailer implements MailerInterface
{
    public ?RawMessage $sent = null;

    public function __construct(private readonly ?\Throwable $failure = null)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }
        $this->sent = $message;
    }
}

final class AlertMemoryLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        \assert(\is_string($level));
        $this->records[] = [$level, (string) $message, $context];
    }
}
