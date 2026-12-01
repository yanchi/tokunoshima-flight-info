<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\Health\DirectionHealth;
use App\Application\UseCase\CheckOperationHealth;
use App\Application\UseCase\CheckTimetableHealth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * For the external monitors. Public, so it carries no timetable or flight
 * data: only a status per direction and how long ago the fetch was.
 *
 * The timetable and the operation status have an address and an HTTP status
 * each, so that a fault of one never hides a fault of the other (FR-026,
 * FR-027).
 */
final class HealthController extends AbstractController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function timetable(CheckTimetableHealth $checkTimetableHealth): JsonResponse
    {
        $health = $checkTimetableHealth->execute();

        return $this->respond(
            [
                'status' => $health->status->value,
                'directions' => (object) array_map(
                    static fn (DirectionHealth $direction): array => [
                        'status' => $direction->status->value,
                        'fetchAgeSeconds' => $direction->fetchAgeSeconds,
                    ],
                    $health->directions,
                ),
            ],
            $health->status->isHealthy(),
        );
    }

    #[Route('/health/operation', name: 'health_operation', methods: ['GET'])]
    public function operation(CheckOperationHealth $checkOperationHealth): JsonResponse
    {
        $health = $checkOperationHealth->execute();
        $body = ['status' => $health->status->value];
        foreach ($health->directions as $direction => $directionHealth) {
            $body[$direction] = [
                'status' => $directionHealth->status->value,
                'fetchAgeSeconds' => $directionHealth->fetchAgeSeconds,
            ];
        }

        return $this->respond($body, $health->status->isHealthy());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body, bool $healthy): JsonResponse
    {
        return new JsonResponse(
            $body,
            $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
            ['X-Robots-Tag' => 'noindex'],
        );
    }
}
