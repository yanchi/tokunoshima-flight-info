<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\DTO\StageNote;
use App\Application\Outlook\AccuracySwitch;
use App\Application\Outlook\DayWeatherCategorizer;
use App\Application\Outlook\WeatherForecastStore;
use App\Application\Port\OperationLockInterface;
use App\Application\Port\OutlookRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Domain\Outlook\OutlookStage;
use App\Domain\Outlook\OutlookStageScale;
use App\Domain\Outlook\WeatherCategoryScheme;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Run by cron: asks the weather source for the coming days and keeps their
 * categories for the page. A failed or empty answer keeps what was kept
 * before (it expires on its own), so the page is not emptied by one failure.
 *
 * With the accuracy record on (specs/004-outlook-accuracy), it also notes the
 * stage shown for tomorrow, to be checked against the day's cancellations.
 * The note is the result of the last update that worked: a failed update
 * leaves it as it is, and a successful one that gives no stage deletes it.
 * Whatever goes wrong with the note, the result and the kept forecast are not
 * changed.
 */
final readonly class RefreshWeatherForecast
{
    public function __construct(
        private DayWeatherCategorizer $categorizer,
        private WeatherForecastStore $store,
        private WeatherCategoryScheme $scheme,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?AccuracySwitch $accuracy = null,
        private ?GetWeatherOutlook $outlook = null,
        private ?OutlookStageScale $scale = null,
        private ?OutlookRepositoryInterface $repository = null,
        private ?OperationLockInterface $lock = null,
    ) {
    }

    /**
     * @return ?int the number of days kept; null when the weather is off or the source gave nothing usable or it could not be kept
     */
    public function execute(): ?int
    {
        $fingerprint = $this->scheme->fingerprint();
        if (!$this->categorizer->isActive() || null === $fingerprint) {
            return null;
        }

        $categories = $this->categorizer->categories(0, GetWeatherOutlook::DAYS);
        if ([] === $categories) {
            return null;
        }

        if (!$this->store->save(array_map(static fn ($category): string => $category->key(), $categories), $this->clock->now(), $fingerprint)) {
            $this->logger->error('The weather categories could not be kept.');

            return null;
        }

        $this->noteTomorrow($fingerprint);

        return \count($categories);
    }

    /**
     * The weather was fetched above, outside the lock: only the writes of the
     * note are made inside it, so that they do not overlap the counting.
     */
    private function noteTomorrow(string $schemeFingerprint): void
    {
        if (null === $this->accuracy || null === $this->outlook || null === $this->scale || null === $this->repository || null === $this->lock || !$this->accuracy->isEnabled()) {
            return;
        }
        $repository = $this->repository;

        try {
            $scaleFingerprint = $this->scale->fingerprint();
            $view = $this->outlook->execute();
            // A forecast that cannot be read back right after it was kept is a
            // failure, not "no stage": the notes are left as they are.
            if (null === $scaleFingerprint || null === $view || !$view->available) {
                return;
            }
            $tomorrow = ServiceDate::fromInstant($this->clock->now())->addDays(1);
            $stages = [Direction::Departure->value => null, Direction::Arrival->value => null];
            foreach ($view->days as $day) {
                if ($day->day->equals($tomorrow)) {
                    $stages = [Direction::Departure->value => $day->departure, Direction::Arrival->value => $day->arrival];
                }
            }

            $this->lock->runExclusively(static function () use ($repository, $tomorrow, $stages, $schemeFingerprint, $scaleFingerprint): void {
                foreach ($stages as $direction => $stage) {
                    $direction = Direction::from($direction);
                    if ($stage instanceof OutlookStage) {
                        $repository->saveStageNote(new StageNote($tomorrow, $direction, $stage, $schemeFingerprint, $scaleFingerprint));
                    } else {
                        $repository->deleteStageNote($tomorrow, $direction);
                    }
                }
            });
        } catch (\Throwable $e) {
            // The class and the code only: a message may quote values. The
            // next update, three hours later, notes it again.
            $this->logger->error('The stage of tomorrow could not be noted ({exception}, code {code}).', ['exception' => $e::class, 'code' => $e->getCode()]);
        }
    }
}
