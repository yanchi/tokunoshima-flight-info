<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification;

use App\Application\Contact\MailAddress;
use App\Application\DTO\OperationAlert;
use App\Application\Port\OperationAlertNotifierInterface;
use App\Application\Port\OperationAlertNotSent;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Infrastructure\Contact\MailerDsnCheck;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Mails the operator through the same sender and recipient as the contact
 * form (2026-12-09 operator decision). The mail holds counts only: no flight
 * number, time or free text (FR-028). Addresses and the DSN are never logged.
 */
final readonly class MailerOperationAlertNotifier implements OperationAlertNotifierInterface
{
    private const SUBJECT = '【徳之島空港 運航情報】運航状況の通知';

    public function __construct(
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        #[Autowire(env: 'CONTACT_RECIPIENT')]
        private string $recipient,
        #[Autowire(env: 'CONTACT_FROM')]
        private string $from,
        #[Autowire(env: 'MAILER_DSN')]
        private string $mailerDsn,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function isConfigured(): bool
    {
        // A DSN that delivers nothing would let the operator believe that
        // no alert was needed.
        if ('prod' === $this->environment && !MailerDsnCheck::delivers($this->mailerDsn)) {
            return false;
        }

        return '' !== trim($this->recipient) && '' !== trim($this->from)
            && MailAddress::isValid($this->recipient) && MailAddress::isValid($this->from);
    }

    public function notify(OperationAlert $alert): void
    {
        if (!$this->isConfigured()) {
            throw new OperationAlertNotSent('The alert recipient or sender is not configured.');
        }

        try {
            $email = (new Email())
                ->from(new Address(trim($this->from), '徳之島空港 運航情報'))
                ->to(new Address(trim($this->recipient)))
                ->subject(self::SUBJECT)
                ->text(self::body($alert));
        } catch (\InvalidArgumentException $e) {
            // The exception text carries the offending address: log the class only.
            $this->logger->error('Operation alert was not built.', ['exception_class' => $e::class]);
            throw new OperationAlertNotSent('The operation alert could not be built.', 0, $e);
        }

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            // Class only: the exception text can carry the address or the DSN.
            $this->logger->error('Operation alert was not sent.', ['exception_class' => $e::class]);
            throw new OperationAlertNotSent('The operation alert was not sent.', 0, $e);
        }
    }

    private static function body(OperationAlert $alert): string
    {
        // Two statuses can share a wording (a change of the arrival place),
        // and one line per wording reads better than two equal lines.
        $byLabel = [];
        foreach ($alert->counts as $status => $number) {
            $label = self::label(OperationStatus::from($status));
            $byLabel[$label] = ($byLabel[$label] ?? 0) + $number;
        }
        $lines = [];
        foreach ($byLabel as $label => $number) {
            $lines[] = \sprintf('%s：%d件', $label, $number);
        }

        return \sprintf(
            "運航状況に、確認が必要な状態が出ました。\n\n日付（日本時間）：%s\n方向：%s\n確認した日時（日本時間）：%s\n\n%s\n\n"
            ."便名・時刻・自由記述は、このメールに載せていません。\n"
            ."本サイトの画面（出発・到着）で確かめてください。確認の手順は docs/deploy.md の「欠航が出た日の確認」です。\n"
            ."このメールは補助です。メールが来ないことは、欠航などがないことの証拠ではありません。\n",
            $alert->serviceDate->toString(),
            Direction::Departure === $alert->direction ? '出発' : '到着',
            $alert->observedAt->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i'),
            implode("\n", $lines),
        );
    }

    /**
     * The site's own wording for the status (the status table of
     * specs/001-flight-operation-status/spec.md).
     */
    private static function label(OperationStatus $status): string
    {
        return match ($status) {
            OperationStatus::Cancelled => '欠航',
            OperationStatus::PostponedTomorrow => '翌日に運航',
            OperationStatus::Indefinite => '時刻未定',
            OperationStatus::Diverted, OperationStatus::DestinationChanged => '到着地変更',
            OperationStatus::Unrecognised => '状況不明（提供元の値を表示できない）',
            default => 'その他',
        };
    }
}
