<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\Gate\TimetablePublication;
use App\Application\Operation\OperationSwitch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class InfoController extends AbstractController
{
    public function __construct(
        private readonly OperationSwitch $operationSwitch,
        private readonly TimetablePublication $publication,
    ) {
    }

    #[Route('/about', name: 'info_about', methods: ['GET'])]
    public function about(): Response
    {
        return $this->render('info/about.html.twig', $this->switches());
    }

    #[Route('/sources', name: 'info_sources', methods: ['GET'])]
    public function sources(): Response
    {
        return $this->render('info/sources.html.twig', $this->switches());
    }

    /**
     * What the pages say depends on what is switched on.
     *
     * @return array{operation_enabled: bool, timetable_automatic: bool}
     */
    private function switches(): array
    {
        return [
            'operation_enabled' => $this->operationSwitch->isEnabled(),
            'timetable_automatic' => $this->publication->isAutomatic(),
        ];
    }
}
