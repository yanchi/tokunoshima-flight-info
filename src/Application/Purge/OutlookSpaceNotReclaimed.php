<?php

declare(strict_types=1);

namespace App\Application\Purge;

/**
 * The cancellation counts are deleted and committed, but the rewrite of the
 * database file that follows failed, so the file may still hold their
 * bytes. Running the purge again rewrites it.
 */
final class OutlookSpaceNotReclaimed extends \RuntimeException
{
    /**
     * @param array<string, int> $deletedRows deleted rows by table
     */
    public function __construct(public readonly array $deletedRows, \Throwable $previous)
    {
        parent::__construct('The counts are deleted, but the database file was not rewritten without them.', 0, $previous);
    }
}
