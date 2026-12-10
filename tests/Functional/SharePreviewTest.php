<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SharePreviewTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'about' => ['/about'];
        yield 'sources with a query' => ['/sources?a=1'];
    }

    #[DataProvider('pages')]
    public function testPageHasPreviewTagsWithAbsoluteUrls(string $path): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'attacker.invalid']);
        $crawler = $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSame('徳之島空港 発着案内（非公式）', $crawler->filter('meta[property="og:title"]')->attr('content'));
        self::assertStringContainsString('非公式サイト', (string) $crawler->filter('meta[property="og:description"]')->attr('content'));
        self::assertSame('https://flight.isl-mentor.com'.$path, $crawler->filter('meta[property="og:url"]')->attr('content'));
        self::assertSame('https://flight.isl-mentor.com/images/ogp.png', $crawler->filter('meta[property="og:image"]')->attr('content'));
    }

    public function testImageMatchesTheDeclaredSize(): void
    {
        $size = getimagesize(\dirname(__DIR__, 2).'/public/images/ogp.png');

        self::assertNotFalse($size);
        self::assertSame([1200, 630, \IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
    }
}
