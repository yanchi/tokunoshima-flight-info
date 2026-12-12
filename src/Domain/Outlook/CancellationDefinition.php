<?php

declare(strict_types=1);

namespace App\Domain\Outlook;

use App\Domain\Flight\OperationStatus;

/**
 * Which operation statuses count as a cancellation (specs/002-cancellation-outlook
 * FR-004). Empty until the operator has observed the source's cancellation
 * value and set it: nothing is counted while it is empty.
 *
 * The setting arrives as a raw environment string. A value that is not an
 * OperationStatus makes the whole definition unusable rather than throwing,
 * so that a typo stops the counting instead of every page.
 */
final readonly class CancellationDefinition
{
    /** @var list<OperationStatus> */
    private array $statuses;
    private bool $invalid;

    public function __construct(string $setting)
    {
        $statuses = [];
        $invalid = false;
        foreach (explode(',', $setting) as $part) {
            $value = trim($part);
            if ('' === $value) {
                continue;
            }
            $status = OperationStatus::tryFrom($value);
            if (null === $status) {
                $invalid = true;
                continue;
            }
            $statuses[] = $status;
        }

        $this->invalid = $invalid;
        $this->statuses = $invalid ? [] : array_values(array_unique($statuses, \SORT_REGULAR));
    }

    /**
     * Nothing is counted while this is true, whether the setting is empty or
     * wrong.
     */
    public function isEmpty(): bool
    {
        return [] === $this->statuses;
    }

    public function isInvalid(): bool
    {
        return $this->invalid;
    }

    /**
     * A flight without a status is never a cancellation.
     */
    public function isCancellation(?OperationStatus $status): bool
    {
        return null !== $status && \in_array($status, $this->statuses, true);
    }
}
