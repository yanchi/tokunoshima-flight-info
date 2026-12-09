<?php

declare(strict_types=1);

namespace App\Application\Port;

/**
 * An operation alert could not be delivered. The message never carries an
 * address, the mail settings or the alert itself.
 */
final class OperationAlertNotSent extends \RuntimeException
{
}
