<?php

declare(strict_types=1);

namespace App\Application\DTO;

/**
 * The operation status of a board apart from what is on its flight rows.
 * Times and records are carried only while the status may be shown.
 */
final readonly class BoardOperation
{
    /**
     * @param ?\DateTimeImmutable        $generatedAt      the oldest dc:date of the direction
     * @param ?\DateTimeImmutable        $expiresAt        the earliest expiry of the direction
     * @param ?\DateTimeImmutable        $fetchedAt        when this site fetched it
     * @param ?int                       $expiresInSeconds from the time the board was built
     * @param list<UnlinkedOperationRow> $unlinked         records on no timetable row
     */
    public function __construct(
        public OperationBoardState $state,
        public ?\DateTimeImmutable $generatedAt = null,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?\DateTimeImmutable $fetchedAt = null,
        public ?string $sourceName = null,
        public ?int $expiresInSeconds = null,
        public array $unlinked = [],
    ) {
        $available = OperationBoardState::Available === $state;
        foreach ([$generatedAt, $expiresAt, $fetchedAt, $sourceName, $expiresInSeconds] as $value) {
            if ($available !== (null !== $value)) {
                throw new \InvalidArgumentException('The times and the source are shown exactly while the status is usable.');
            }
        }
        if (!$available && [] !== $unlinked) {
            throw new \InvalidArgumentException('Only usable operation status is listed.');
        }
    }
}
