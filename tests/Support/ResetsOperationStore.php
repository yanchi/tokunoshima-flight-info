<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * TEST ONLY. Removes the operation database of the test environment
 * (OPERATION_DATABASE_URL in .env).
 */
trait ResetsOperationStore
{
    private static function deleteOperationDatabase(): void
    {
        $path = \dirname(__DIR__, 2).'/var/operation/operation_test.db';
        if (is_file($path)) {
            unlink($path);
        }
    }
}
