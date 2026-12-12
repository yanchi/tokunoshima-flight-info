<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SeedsOutlook;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The counts never reach the pages of today's flights, which differ from
 * those of a site without the feature only by one link. TEST ONLY numbers.
 */
final class OutlookIsolatedFromBoardTest extends WebTestCase
{
    use SeedsOutlook;

    protected function tearDown(): void
    {
        self::setOutlook('', '');
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function boards(): iterable
    {
        yield 'today' => ['/'];
        yield 'flights' => ['/flights'];
    }

    #[DataProvider('boards')]
    public function testNoCountOrStageAppears(string $path): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', $path);
        $html = (string) $client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('欠航 8 便', $html);
        self::assertStringNotContainsString('ややある', $html);
        self::assertStringNotContainsString('予定 250 便', $html);
    }

    public function testOneLinkAppearsOnTheTodayPageOnlyWhileEnabled(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        $crawler = $client->request('GET', '/');

        self::assertCount(1, $crawler->filter('a[href="/outlook"]'));
        self::assertStringNotContainsString('日本航空', (string) $client->getResponse()->getContent());
    }

    public function testBoardsAreTheSameWithTheFeatureOffExceptForTheLink(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        $client->request('GET', '/');
        $on = (string) $client->getResponse()->getContent();
        self::ensureKernelShutdown();

        self::setOutlook('');
        $client = static::createClient();
        $client->request('GET', '/');
        $off = (string) $client->getResponse()->getContent();

        self::assertStringNotContainsString('/outlook', $off);
        $link = '<p class="outlook-link"><a href="/outlook">過去の集計にもとづく欠航のしやすさ</a></p>';
        self::assertSame(1, substr_count($on, $link));
        // Whitespace differs where the link was; the rest is the same.
        self::assertSame(preg_replace('/\s+/', '', $off), preg_replace('/\s+/', '', str_replace($link, '', $on)));
    }

    public function testNoRouteReturnsTheCountsAnywhereElse(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        $router = $client->getContainer()->get('router');

        $paths = [];
        foreach ($router->getRouteCollection() as $route) {
            $paths[] = $route->getPath();
        }

        self::assertSame(['/outlook'], array_values(array_filter($paths, static fn (string $path): bool => str_contains($path, 'outlook'))));
        foreach ($paths as $path) {
            self::assertDoesNotMatchRegularExpression('/\.(json|csv|xml)|\/api\b|download/', $path);
        }
    }
}
