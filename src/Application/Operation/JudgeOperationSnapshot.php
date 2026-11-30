<?php

declare(strict_types=1);

namespace App\Application\Operation;

use App\Application\DTO\OperationBoardState;
use App\Application\DTO\OperationSnapshot;
use App\Domain\Flight\OperationFreshnessPolicy;

/**
 * The expiry rules of one direction (FR-012), shared by the board and the
 * health check so that they never disagree.
 */
final readonly class JudgeOperationSnapshot
{
    public function __construct(private OperationFreshnessPolicy $freshnessPolicy)
    {
    }

    /**
     * @param ?OperationSnapshot $snapshot today's snapshot, null when there is none
     */
    public function judge(?OperationSnapshot $snapshot, \DateTimeImmutable $now): OperationJudgement
    {
        if (null === $snapshot || [] === $snapshot->operations || $this->freshnessPolicy->isFutureDated($snapshot->fetchedAt, $now)) {
            return new OperationJudgement(OperationBoardState::None);
        }

        // The whole direction goes by its earliest expiry.
        $generatedAt = null;
        $expiresAt = null;
        foreach ($snapshot->operations as $operation) {
            $until = $this->freshnessPolicy->expiresAt($operation->generatedAt, $operation->validUntil);
            // Null only with invalid settings: nothing is shown then.
            if (null === $until || $this->freshnessPolicy->isFutureDated($operation->generatedAt, $now)) {
                return new OperationJudgement(OperationBoardState::None);
            }
            $expiresAt = min($expiresAt ?? $until, $until);
            $generatedAt = min($generatedAt ?? $operation->generatedAt, $operation->generatedAt);
        }

        // The expiry instant itself is still within it.
        return $now > $expiresAt
            ? new OperationJudgement(OperationBoardState::Expired)
            : new OperationJudgement(OperationBoardState::Available, $generatedAt, $expiresAt);
    }
}
