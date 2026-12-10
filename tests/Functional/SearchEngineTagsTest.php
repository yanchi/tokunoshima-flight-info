<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SearchEngineTagsTest extends WebTestCase
{
    private const SITE = 'https://flight.isl-mentor.com';

    /**
     * @return iterable<string, array{string, string}> requested path and canonical path
     */
    public static function indexedPages(): iterable
    {
        yield 'departures' => ['/', '/'];
        yield 'departures named explicitly' => ['/?direction=departure', '/'];
        yield 'arrivals with an unrelated parameter' => ['/?direction=arrival&utm_source=x', '/?direction=arrival'];
        yield 'about' => ['/about', '/about'];
        yield 'sources with a query' => ['/sources?a=1', '/sources'];
    }

    #[DataProvider('indexedPages')]
    public function testPageNamesItsCanonicalAddress(string $path, string $canonical): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'attacker.invalid']);
        $crawler = $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSame(self::SITE.$canonical, $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertSelectorNotExists('meta[name="robots"]');
    }

    public function testDayWithoutATimetableStaysOutOfSearchResults(): void
    {
        $crawler = self::createClient()->request('GET', '/flights?date=2000-01-01');

        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSelectorNotExists('link[rel="canonical"]');
    }

    public function testDescriptionsDifferBetweenPages(): void
    {
        $client = self::createClient();
        $descriptions = [];
        foreach (['/', '/?direction=arrival', '/about', '/sources'] as $path) {
            $descriptions[] = $client->request('GET', $path)->filter('meta[name="description"]')->attr('content');
        }

        self::assertSame($descriptions, array_unique($descriptions));
    }

    public function testSitemapListsOnlyPagesThatNameThemselvesCanonical(): void
    {
        $public = \dirname(__DIR__, 2).'/public';
        $sitemap = simplexml_load_file($public.'/sitemap.xml');
        self::assertNotFalse($sitemap);

        $client = self::createClient();
        $listed = 0;
        foreach ($sitemap->url as $url) {
            $address = (string) $url->loc;
            self::assertStringStartsWith(self::SITE.'/', $address);
            $crawler = $client->request('GET', substr($address, \strlen(self::SITE)));
            // /contact answers 503 here, where no mail address is set.
            if ($client->getResponse()->isSuccessful()) {
                self::assertSame($address, $crawler->filter('link[rel="canonical"]')->attr('href'));
                ++$listed;
            }
        }

        self::assertGreaterThanOrEqual(4, $listed);
        self::assertStringContainsString('Sitemap: '.self::SITE.'/sitemap.xml', (string) file_get_contents($public.'/robots.txt'));
    }
}
