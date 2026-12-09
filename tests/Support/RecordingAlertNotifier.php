<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\DTO\OperationAlert;
use App\Application\Port\OperationAlertNotifierInterface;
use App\Application\Port\OperationAlertNotSent;

/**
 * TEST ONLY. Keeps every alert it is given; can be set to fail or to be unconfigured.
 */
final class RecordingAlertNotifier implements OperationAlertNotifierInterface
{
    /** @var list<OperationAlert> */
    public array $sent = [];

    /** Called with each alert just before it is kept, to look at the state at that moment. */
    public ?\Closure $onNotify = null;

    public function __construct(public bool $configured = true, public bool $failing = false, public bool $crashing = false)
    {
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function notify(OperationAlert $alert): void
    {
        if ($this->crashing) {
            throw new \RuntimeException('secret detail that must not be logged');
        }
        if ($this->failing) {
            throw new OperationAlertNotSent('Test failure.');
        }
        if (null !== $this->onNotify) {
            ($this->onNotify)($alert);
        }
        $this->sent[] = $alert;
    }
}
