<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SeedsOutlook;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * With the default settings, or after switching it off, the feature is not
 * on any page (FR-009). TEST ONLY numbers.
 */
final class OutlookDisabledTest extends WebTestCase
{
    use SeedsOutlook;

    protected function tearDown(): void
    {
        self::setOutlook('', '');
        parent::tearDown();
    }

    public function testOutlookIsNotFoundAndNoPageLinksToIt(): void
    {
        self::setOutlook('');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        self::assertResponseStatusCodeSame(404);

        foreach (['/', '/about', '/sources'] as $path) {
            $client->request('GET', $path);
            self::assertStringNotContainsString('/outlook', (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('欠航のしやすさ', (string) $client->getResponse()->getContent());
            // The addition to /about and /sources has neither word above.
            self::assertStringNotContainsString('予定便数と欠航便数', (string) $client->getResponse()->getContent());
        }
    }

    public function testAnythingButExactlyOneIsOff(): void
    {
        foreach (['true', 'yes', '01', ' 1', '0'] as $value) {
            self::setOutlook($value);
            self::ensureKernelShutdown();
            $client = static::createClient();

            $client->request('GET', '/outlook');

            self::assertResponseStatusCodeSame(404, 'OUTLOOK_ENABLED="'.$value.'"');
            // Operation status is on here, so only the switch can be the reason.
            $this->assertNotMentionedOnAnyPage($client);
        }
    }

    public function testInfoPagesDescribeTheCountsOnlyWhileEnabled(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        foreach (['/about', '/sources'] as $path) {
            $client->request('GET', $path);
            $html = (string) $client->getResponse()->getContent();
            self::assertStringContainsString('欠航', $html);
            self::assertStringContainsString('便名', $html);
            self::assertStringContainsString('過去の集計にもとづく欠航のしやすさ', $html);
            self::assertStringNotContainsString('日本航空', $html);
        }
        $client->request('GET', '/about');
        self::assertStringContainsString('その日の運航を約束するものではありません', (string) $client->getResponse()->getContent());
    }

    public function testItIsHiddenWhileOperationStatusIsOffEvenIfItIsOn(): void
    {
        self::setOutlook('1');
        $_SERVER['OPERATION_STATUS_ENABLED'] = $_ENV['OPERATION_STATUS_ENABLED'] = '';
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        self::assertResponseStatusCodeSame(404);
        $this->assertNotMentionedOnAnyPage($client);
    }

    public function testItIsHiddenWhileTheStageBoundariesAreInvalid(): void
    {
        self::setOutlook('1');
        // The value from phpunit.dist.xml, put back in the end.
        $before = '0.02';
        $_SERVER['OUTLOOK_STAGE_LOW_RATE'] = $_ENV['OUTLOOK_STAGE_LOW_RATE'] = '0.9';
        try {
            $client = static::createClient();
            self::resetDatabaseSchema(static::getContainer());
            self::seedOutlook();

            $client->request('GET', '/outlook');
            self::assertResponseStatusCodeSame(404);
            $this->assertNotMentionedOnAnyPage($client);
        } finally {
            $_SERVER['OUTLOOK_STAGE_LOW_RATE'] = $_ENV['OUTLOOK_STAGE_LOW_RATE'] = $before;
        }
    }

    public function testItIsHiddenWhileNoCancellationIsDefined(): void
    {
        self::setOutlook('1', '');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        self::assertResponseStatusCodeSame(404);
        $this->assertNotMentionedOnAnyPage($client);
    }

    private function assertNotMentionedOnAnyPage(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): void
    {
        foreach (['/', '/about', '/sources'] as $path) {
            $client->request('GET', $path);
            $html = (string) $client->getResponse()->getContent();
            self::assertStringNotContainsString('/outlook', $html, $path);
            self::assertStringNotContainsString('予定便数と欠航便数', $html, $path);
            self::assertStringNotContainsString('過去の集計にもとづく欠航のしやすさ', $html, $path);
        }
    }
}
