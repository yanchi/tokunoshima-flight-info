<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\UseCase\GetOutlook;
use App\Application\UseCase\GetWeatherOutlook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The only place the cancellation counts are shown (specs/002-cancellation-outlook
 * FR-008, FR-011). Not found while the feature is off.
 */
final class OutlookController extends AbstractController
{
    public function __construct(
        private readonly GetOutlook $getOutlook,
        private readonly GetWeatherOutlook $getWeatherOutlook,
    ) {
    }

    #[Route('/outlook', name: 'outlook', methods: ['GET'])]
    public function index(): Response
    {
        $view = $this->getOutlook->execute();
        if (null === $view) {
            throw new NotFoundHttpException();
        }

        $response = $this->render('outlook/index.html.twig', ['view' => $view, 'weather' => $this->getWeatherOutlook->execute()]);
        // Switching it off must take effect at once.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
