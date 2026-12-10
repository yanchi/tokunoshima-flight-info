<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AnalyticsTagTest extends WebTestCase
{
    private mixed $previousId;

    protected function setUp(): void
    {
        $this->previousId = $_SERVER['GA_MEASUREMENT_ID'] ?? null;
    }

    protected function tearDown(): void
    {
        $this->setMeasurementId($this->previousId);
        parent::tearDown();
    }

    public function testTagAndNoticeAreOutputWhenTheIdIsSet(): void
    {
        $this->setMeasurementId('G-TEST000000');
        $crawler = self::createClient()->request('GET', '/about');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('head script[src="https://www.googletagmanager.com/gtag/js?id=G-TEST000000"]'));
        self::assertSelectorTextContains('#about-analytics', 'アクセス解析');
    }

    public function testTagIsOutputOnTheBoard(): void
    {
        $this->setMeasurementId('G-TEST000000');
        $crawler = self::createClient()->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('head script[src="https://www.googletagmanager.com/gtag/js?id=G-TEST000000"]'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableIds(): iterable
    {
        yield 'empty' => [''];
        yield 'not a measurement ID' => ["G-X');alert(1)//"];
        yield 'trailing newline' => ["G-TEST000000\n"];
    }

    #[DataProvider('unusableIds')]
    public function testNothingIsOutputWithoutAUsableId(string $id): void
    {
        $this->setMeasurementId($id);
        $client = self::createClient();
        $client->request('GET', '/about');

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('googletagmanager', (string) $client->getResponse()->getContent());
        self::assertSelectorNotExists('#about-analytics');
    }

    private function setMeasurementId(mixed $id): void
    {
        if (null === $id) {
            unset($_SERVER['GA_MEASUREMENT_ID'], $_ENV['GA_MEASUREMENT_ID']);

            return;
        }

        $_SERVER['GA_MEASUREMENT_ID'] = $_ENV['GA_MEASUREMENT_ID'] = $id;
    }
}
