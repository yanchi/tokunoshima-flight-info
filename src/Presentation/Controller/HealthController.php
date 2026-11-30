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
 * For the external monitor. Public, so it carries no timetable or flight
 * data: only a status per direction and how long ago the fetch was.
 */
final class HealthController extends AbstractController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(CheckTimetableHealth $checkTimetableHealth, CheckOperationHealth $checkOperationHealth): JsonResponse
    {
        $health = $checkTimetableHealth->execute();
        // Reported apart, so a fault of one is not read as the other (FR-026).
        // `status` stays the timetable's; the HTTP status covers both.
        $operation = $checkOperationHealth->execute();
        $operationBody = ['status' => $operation->status->value];
        foreach ($operation->directions as $direction => $directionHealth) {
            $operationBody[$direction] = [
                'status' => $directionHealth->status->value,
                'fetchAgeSeconds' => $directionHealth->fetchAgeSeconds,
            ];
        }

        return new JsonResponse(
            [
                'status' => $health->status->value,
                'directions' => (object) array_map(
                    static fn (DirectionHealth $direction): array => [
                        'status' => $direction->status->value,
                        'fetchAgeSeconds' => $direction->fetchAgeSeconds,
                    ],
                    $health->directions,
                ),
                'operation' => $operationBody,
            ],
            $health->status->isHealthy() && $operation->status->isHealthy() ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
            ['X-Robots-Tag' => 'noindex'],
        );
    }
}
