<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Provider\Odpt;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Guards CLAUDE.md §9: the test container never hands an ODPT client a
 * key, so it refuses before sending a request.
 */
final class OdptTestKeyTest extends KernelTestCase
{
    public function testTestContainerGivesTheClientNoKey(): void
    {
        foreach (['test.odpt_timetable_client', 'test.odpt_operation_client'] as $id) {
            $client = self::getContainer()->get($id);

            self::assertSame('', new \ReflectionProperty($client, 'consumerKey')->getValue($client), $id);
        }
    }
}
