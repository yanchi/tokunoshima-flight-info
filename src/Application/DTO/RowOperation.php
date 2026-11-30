<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Domain\Flight\OperationStatus;

/**
 * What the operation data says about one flight, ready to be shown. Free
 * text that must not be shown is not carried at all (FR-009).
 */
final readonly class RowOperation
{
    /**
     * @param ?OperationStatus $status        null when the source gave no status
     * @param ?string          $scheduledTime "HH:MM" of the source, not of the timetable
     * @param list<string>     $freeTexts     original Japanese text, summary first
     */
    public function __construct(
        public ?OperationStatus $status,
        public ?string $scheduledTime,
        public ?string $estimatedTime,
        public array $freeTexts,
        public bool $freeTextOmitted,
    ) {
        if ($freeTextOmitted && [] !== $freeTexts) {
            throw new \InvalidArgumentException('Omitted free text is not carried.');
        }
    }
}
