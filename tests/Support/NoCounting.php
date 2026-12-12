<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Outlook\CountClosedDays;
use App\Application\Outlook\DayOutcomeCounter;
use App\Application\Outlook\OutlookSwitch;
use App\Application\Port\OperationStoreInterface;
use App\Domain\Outlook\CancellationDefinition;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * TEST ONLY. A counting step that is switched off, for the tests of the
 * operation status that do not concern the cancellation outlook.
 */
final class NoCounting
{
    public static function for(OperationStoreInterface $store, ClockInterface $clock, LoggerInterface $logger): CountClosedDays
    {
        return new CountClosedDays(new OutlookSwitch(''), new CancellationDefinition(''), $store, new InMemoryOutlookRepository(), new DayOutcomeCounter(), $clock, $logger);
    }
}
