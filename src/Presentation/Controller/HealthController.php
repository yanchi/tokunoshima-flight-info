<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\Health\DirectionHealth;
use App\Application\UseCase\CheckTimetableHealth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * For the external monitor. Public, so it carries no timetable data: only a
 * status per direction and how long ago the fetch was.
 */
final class HealthController extends AbstractController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(CheckTimetableHealth $checkTimetableHealth): JsonResponse
    {
        $health = $checkTimetableHealth->execute();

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
            ],
            $health->status->isHealthy() ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
            ['X-Robots-Tag' => 'noindex'],
        );
    }
}
