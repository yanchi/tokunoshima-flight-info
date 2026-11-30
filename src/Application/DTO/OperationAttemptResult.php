<?php

declare(strict_types=1);

namespace App\Application\DTO;

enum OperationAttemptResult: string
{
    case Ok = 'ok';
    /** The source returned no records; the stored data is left as it was. */
    case Empty = 'empty';
    /** The response did not pass validation. */
    case Invalid = 'invalid';
    /** The request or the save failed. */
    case Failed = 'failed';
}
