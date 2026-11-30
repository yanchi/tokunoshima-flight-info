<?php

declare(strict_types=1);

namespace App\Application\Operation;

use App\Application\DTO\BoardOperation;
use App\Application\DTO\DailyFlightBoard;
use App\Application\DTO\FlightOperation;
use App\Application\DTO\FlightRow;
use App\Application\DTO\NotedFlightRow;
use App\Application\DTO\OperationBoardState;
use App\Application\DTO\RowOperation;
use App\Application\DTO\UnlinkedOperationRow;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightNumber;
use App\Domain\Flight\OperationFreshnessPolicy;
use App\Domain\Flight\ServiceDate;
use Psr\Log\LoggerInterface;

/**
 * Adds today's stored operation status to a board. Expiry is judged here,
 * when the page is built, so a stopped sync takes the status off the pages
 * (FR-012). Links are made here too and never stored
 * (specs/001-flight-operation-status/data-model.md 「結び付け」).
 */
final readonly class AttachTodayOperations
{
    /**
     * @param string $operationSourceName shown as the source of the status
     */
    public function __construct(
        private OperationSwitch $switch,
        private OperationFreshnessPolicy $freshnessPolicy,
        private OperationStoreInterface $store,
        private FreeTextPolicy $freeTextPolicy,
        private string $operationSourceName,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \DateTimeImmutable $now the instant the board was built for
     */
    public function attach(DailyFlightBoard $board, \DateTimeImmutable $now): DailyFlightBoard
    {
        if (!$this->switch->isEnabled() || !$board->date->equals(ServiceDate::fromInstant($now))) {
            return $board;
        }

        try {
            $snapshot = $this->store->find($board->direction, $board->date);
        } catch (\Throwable $e) {
            // Never the message: it may quote the stored flights (FR-018).
            $this->logger->error('Operation status could not be read ({exception}, code {code}).', [
                'direction' => $board->direction->value,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);

            return self::without($board, OperationBoardState::None);
        }

        if (null === $snapshot || [] === $snapshot->operations || $this->freshnessPolicy->isFutureDated($snapshot->fetchedAt, $now)) {
            return self::without($board, OperationBoardState::None);
        }

        // The whole direction goes by its earliest expiry (FR-012).
        $generatedAt = null;
        $expiresAt = null;
        foreach ($snapshot->operations as $operation) {
            $until = $this->freshnessPolicy->expiresAt($operation->generatedAt, $operation->validUntil);
            // Null only with invalid settings: nothing is shown then.
            if (null === $until || $this->freshnessPolicy->isFutureDated($operation->generatedAt, $now)) {
                return self::without($board, OperationBoardState::None);
            }
            $expiresAt = min($expiresAt ?? $until, $until);
            $generatedAt = min($generatedAt ?? $operation->generatedAt, $operation->generatedAt);
        }
        // The expiry instant itself is still within it.
        if ($now > $expiresAt) {
            return self::without($board, OperationBoardState::Expired);
        }

        [$flights, $notedFlights, $unlinked] = $this->link($board, $snapshot->operations);

        return $board->withOperation(
            new BoardOperation(
                OperationBoardState::Available,
                $generatedAt,
                $expiresAt,
                $snapshot->fetchedAt,
                $this->operationSourceName,
                $expiresAt->getTimestamp() - $now->getTimestamp(),
                $unlinked,
            ),
            $flights,
            $notedFlights,
        );
    }

    private static function without(DailyFlightBoard $board, OperationBoardState $state): DailyFlightBoard
    {
        return $board->withOperation(new BoardOperation($state), $board->flights, $board->notedFlights);
    }

    /**
     * A record and a timetable row are linked only when each is the other's
     * single candidate: same route and one of the record's flight numbers.
     * Times are never compared.
     *
     * @param list<FlightOperation> $operations
     *
     * @return array{list<FlightRow>, list<NotedFlightRow>, list<UnlinkedOperationRow>}
     */
    private function link(DailyFlightBoard $board, array $operations): array
    {
        $flights = $board->flights;
        $notedFlights = $board->notedFlights;
        $rows = [...$flights, ...$notedFlights];

        $rowsOfRecord = [];
        $recordsOfRow = [];
        foreach ($operations as $record => $operation) {
            $rowsOfRecord[$record] = [];
            foreach ($rows as $row => $flight) {
                if (self::isCandidate($flight, $operation)) {
                    $rowsOfRecord[$record][] = $row;
                    $recordsOfRow[$row][] = $record;
                }
            }
        }

        $linked = [];
        $unlinked = [];
        foreach ($operations as $record => $operation) {
            $candidates = $rowsOfRecord[$record];
            if (1 === \count($candidates) && 1 === \count($recordsOfRow[$candidates[0]])) {
                $linked[$candidates[0]] = $this->rowOperation($operation);
                continue;
            }
            $unlinked[] = $operation;
        }

        foreach ($flights as $i => $flight) {
            if (isset($linked[$i])) {
                $flights[$i] = $flight->withOperation($linked[$i]);
            }
        }
        foreach ($notedFlights as $i => $flight) {
            if (isset($linked[\count($board->flights) + $i])) {
                $notedFlights[$i] = $flight->withOperation($linked[\count($board->flights) + $i]);
            }
        }

        return [$flights, $notedFlights, $this->unlinkedRows($board->direction, $unlinked)];
    }

    private static function isCandidate(FlightRow|NotedFlightRow $flight, FlightOperation $operation): bool
    {
        // A record without the other airport cannot be checked for its route.
        if (null === $operation->origin || null === $operation->destination
            || !$flight->origin->equals($operation->origin) || !$flight->destination->equals($operation->destination)) {
            return false;
        }

        return array_any($operation->flightNumbers, static fn (FlightNumber $number): bool => $number->equals($flight->flightNumber));
    }

    /**
     * In the order of the source's scheduled time (records without one last),
     * then the flight number.
     *
     * @param list<FlightOperation> $operations
     *
     * @return list<UnlinkedOperationRow>
     */
    private function unlinkedRows(Direction $direction, array $operations): array
    {
        usort($operations, static fn (FlightOperation $a, FlightOperation $b): int => [null === $a->scheduledTime, $a->scheduledTime, $a->flightNumbers[0]->value ?? '']
            <=> [null === $b->scheduledTime, $b->scheduledTime, $b->flightNumbers[0]->value ?? '']);

        return array_map(
            fn (FlightOperation $operation): UnlinkedOperationRow => new UnlinkedOperationRow(
                $operation->flightNumbers,
                $operation->origin,
                $operation->destination,
                $this->rowOperation($operation),
            ),
            $operations,
        );
    }

    private function rowOperation(FlightOperation $operation): RowOperation
    {
        $allowed = $this->freeTextPolicy->allows($operation->summaryJa, $operation->textJa);

        return new RowOperation(
            $operation->status,
            $operation->scheduledTime,
            $operation->estimatedTime,
            $allowed ? array_values(array_filter([$operation->summaryJa, $operation->textJa], static fn (?string $text): bool => null !== $text)) : [],
            !$allowed,
        );
    }
}
