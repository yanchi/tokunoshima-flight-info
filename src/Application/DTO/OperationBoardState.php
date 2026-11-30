<?php

declare(strict_types=1);

namespace App\Application\DTO;

/**
 * Operation status of one board (specs/001-flight-operation-status/spec.md
 * 「方向ごとの状態と表示」).
 */
enum OperationBoardState
{
    /** Switched off, or the board is not today's: nothing about it is shown. */
    case Disabled;

    /** Usable and within its expiry. */
    case Available;

    /** Nothing usable for today: never fetched, unreadable or not trusted. */
    case None;

    /** Past the expiry. */
    case Expired;
}
