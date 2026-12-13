<?php

declare(strict_types=1);

namespace App\Application\Outlook;

use App\Application\Operation\OperationSwitch;
use App\Domain\Outlook\CancellationDefinition;
use App\Domain\Outlook\CountingStaleness;
use App\Domain\Outlook\OutlookStageScale;

/**
 * Whether /outlook and its link are shown. All of these must hold.
 *
 * - The feature is on.
 * - A cancellation is defined. With none, nothing is counted, and the page
 *   would keep showing old counts as if they were current.
 * - The operation status it is counted from is on. While that is stopped
 *   nothing new is counted, with the same effect.
 * - The stage boundaries are valid. Otherwise cells would say "not enough
 *   counts" for a wrong reason.
 * - The setting that tells stopped counting is valid. Otherwise old counts
 *   could be shown without saying so.
 *
 * Counting itself needs only OutlookSwitch and the definition.
 */
final readonly class OutlookVisibility
{
    public function __construct(
        private OutlookSwitch $outlook,
        private OperationSwitch $operation,
        private OutlookStageScale $scale,
        private CancellationDefinition $definition,
        private CountingStaleness $staleness,
    ) {
    }

    public function isVisible(): bool
    {
        return $this->outlook->isEnabled()
            && !$this->definition->isEmpty()
            && $this->operation->isEnabled()
            && $this->scale->isValid()
            && $this->staleness->isValid();
    }
}
