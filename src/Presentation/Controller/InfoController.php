<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\Gate\TimetablePublication;
use App\Application\Operation\OperationSwitch;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\DailyRecordSwitch;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\OutlookVisibility;
use App\Application\Port\OutlookRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class InfoController extends AbstractController
{
    public function __construct(
        private readonly OperationSwitch $operationSwitch,
        private readonly TimetablePublication $publication,
        private readonly OutlookVisibility $outlookVisibility,
        private readonly DayWeatherCategorizer $weather,
        private readonly DailyRecordSwitch $dailyRecord,
        private readonly OutlookRepositoryInterface $outlookRepository,
        private readonly AccuracySwitch $accuracy,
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
     * @return array{operation_enabled: bool, timetable_automatic: bool, outlook_enabled: bool, weather_enabled: bool, daily_record: bool, accuracy_record: bool}
     */
    private function switches(): array
    {
        return [
            'operation_enabled' => $this->operationSwitch->isEnabled(),
            'timetable_automatic' => $this->publication->isAutomatic(),
            'outlook_enabled' => $this->outlookVisibility->isVisible(),
            'weather_enabled' => $this->outlookVisibility->isVisible() && $this->weather->isActive(),
            'daily_record' => $this->keepsDays(),
            'accuracy_record' => $this->keepsAccuracy(),
        ];
    }

    /**
     * The pages say days are kept while they are being recorded, and as long
     * as recorded days are still stored after the recording is stopped. When
     * that cannot be read, they say so too rather than deny it.
     */
    private function keepsDays(): bool
    {
        if ($this->dailyRecord->isEnabled()) {
            return true;
        }
        try {
            return $this->outlookRepository->hasDailyRecords();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The pages say the stage kept for tomorrow and the counts of how often it
     * was right while they are recorded, and as long as any of them is still
     * stored after the recording is stopped (specs/004 FR-007). When that
     * cannot be read, they say so too rather than deny it.
     */
    private function keepsAccuracy(): bool
    {
        if ($this->accuracy->isEnabled()) {
            return true;
        }
        try {
            return $this->outlookRepository->hasAccuracyRecords();
        } catch (\Throwable) {
            return true;
        }
    }
}
